<?php

declare(strict_types=1);

namespace Goemktg\Seat\SeatCustomPlugin\Services\DoctrineSync;

use Goemktg\Seat\SeatCustomPlugin\Conformance\FitCompiler;
use Goemktg\Seat\SeatCustomPlugin\Models\DoctrineFit;
use Goemktg\Seat\SeatCustomPlugin\Models\StockEntry;
use Goemktg\Seat\SeatCustomPlugin\Services\SdeTypes;
use Goemktg\Seat\SeatCustomPlugin\Support\DoctrineSync\ImportInput;
use Goemktg\Seat\SeatCustomPlugin\Support\DoctrineSync\SourceStatus;
use Goemktg\Seat\SeatCustomPlugin\Support\DoctrineSync\SyncAction;
use Goemktg\Seat\SeatCustomPlugin\Support\DoctrineSync\SyncPlanner;
use Goemktg\Seat\SeatCustomPlugin\Support\DoctrineSync\UpstreamDoctrine;
use Goemktg\Seat\SeatCustomPlugin\Support\DoctrineSync\UpstreamFit;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Follows doctrines of the doctrine site for a corporation: previews what a
 * sync would do and applies it. Only a fit's doctrine, name, hull and EFT come
 * from upstream; required counts, bays, container and the stock ledger are
 * never touched. Only a doctrine that left the site ends in deletions: it is no
 * longer followed, and its fits without required counts or stock are deleted.
 */
class DoctrineSync
{
    public const SOURCES = 'custom_plugin_doctrine_sources';

    public const EVENTS = 'custom_plugin_doctrine_sync_events';

    /** global setting: JSON list of corporation ids that may follow doctrines */
    public const SETTING = 'custom-plugin.doctrine_sync_corporations';

    public const KEEP_DAYS = 90;

    /** history kinds of a doctrine that left the site */
    public const UNFOLLOWED = 'unfollowed';

    public const DELETED = 'deleted';

    private const LOCK_SECONDS = 300;

    /** Why a planned write was skipped: the fit changed after the plan was made. */
    private const CHANGED_MEANWHILE = 'The fit was edited while the sync ran; it is checked again on the next sync.';

    public function __construct(private readonly DoctrineClient $client, private readonly SdeTypes $sde)
    {
    }

    /** @return list<int> */
    public static function corporations(): array
    {
        return ImportInput::corporationIds(json_decode((string) setting(self::SETTING, true), true));
    }

    public function enabledFor(int $corporationId): bool
    {
        return $this->client->configured() && in_array($corporationId, self::corporations(), true);
    }

    public function client(): DoctrineClient
    {
        return $this->client;
    }

    /**
     * What a sync would do now. Writes nothing.
     *
     * @param  list<int>  $linkIds  manual fits the user chose to hand over
     * @return array{doctrine: UpstreamDoctrine, sourceId: ?int, actions: list<SyncAction>, current: array<int, string>}
     *         current: fit id => its EFT now, for the fits the plan would change
     *
     * @throws DoctrineSyncException
     */
    public function preview(int $corporationId, string $slug, array $linkIds = []): array
    {
        $this->assertEnabled($corporationId);
        $doctrine = $this->fetch($slug);
        $sourceId = $this->sourceId($corporationId, $slug);
        $actions = $this->plan($corporationId, $doctrine, $sourceId, $linkIds);
        $ids = array_values(array_filter(array_map(static fn (SyncAction $a) => $a->writes() ? $a->fitId : null, $actions)));
        $current = $ids === [] ? [] : DoctrineFit::where('corporation_id', $corporationId)->whereIn('id', $ids)->pluck('eft', 'id')->all();

        return ['doctrine' => $doctrine, 'sourceId' => $sourceId, 'actions' => $actions, 'current' => $current];
    }

    /**
     * Follows the doctrine (again) and brings its fits in step.
     *
     * @param  ?int  $userId  null for the hourly sync
     * @param  list<int>  $linkIds  manual fits the user chose to hand over
     * @return array{runId: string, counts: array<string, int>, actions: list<SyncAction>}
     *
     * @throws DoctrineSyncException
     */
    public function apply(int $corporationId, string $slug, ?int $userId, array $linkIds = []): array
    {
        $this->assertEnabled($corporationId);
        $lock = Cache::lock(sprintf('custom-plugin:doctrine-sync:%d:%s', $corporationId, $slug), self::LOCK_SECONDS);
        if (! $lock->get()) {
            throw new DoctrineSyncException('This doctrine is being synced right now. Try again in a minute.');
        }
        try {
            try {
                $doctrine = $this->fetch($slug);
            } catch (DoctrineSyncException $e) {
                $this->recordFailure($corporationId, $slug, $userId, $e->getMessage());
                if ($e->gone && $this->unlisted($slug)) {
                    $left = DB::transaction(fn () => $this->leave($corporationId, $slug, $userId));
                    // a doctrine not followed (any more, or ever: an import asked for it) has nothing to leave
                    throw $left === null ? $e : new DoctrineSyncException(sprintf('%s It is no longer followed. Deleted %d %s without required counts or stock, kept %d.',
                        $e->getMessage(), $left['deleted'], $left['deleted'] === 1 ? 'fit' : 'fits', $left['kept']), gone: true);
                }
                throw $e;
            }

            return DB::transaction(fn () => $this->write($corporationId, $doctrine, $userId, $linkIds));
        } finally {
            $lock->release();
        }
    }

    /** Stops updating the doctrine's fits. They stay, as they are. */
    public function unfollow(int $corporationId, int $sourceId): void
    {
        DB::table(self::SOURCES)->where('corporation_id', $corporationId)->where('id', $sourceId)
            ->update(['following' => false, 'updated_at' => now()]);
    }

    /**
     * Fits two or more followed doctrines share, for the Shared tab: each one
     * still kept by a followed doctrine and reported by another as shared.
     *
     * @return array<int, list<string>>  fit id => every doctrine that has it, the keeping one first
     */
    public static function sharedFits(int $corporationId): array
    {
        $sources = DB::table(self::SOURCES)->where('corporation_id', $corporationId)->where('following', true)
            ->get(['id', 'name', 'last_report']);
        $reported = SourceStatus::sharedFits($sources->map(static fn ($s) => [
            'name' => (string) $s->name, 'report' => $s->last_report,
        ]));
        if ($reported === []) {
            return [];
        }
        $names = $sources->pluck('name', 'id');
        $fits = DoctrineFit::where('corporation_id', $corporationId)->whereIn('id', array_keys($reported))
            ->whereIn('source_id', $sources->pluck('id'))->whereNull('sync_state')->get(['id', 'source_id']);
        $out = [];
        foreach ($fits as $fit) {
            $out[(int) $fit->id] = array_values(array_unique([(string) $names[$fit->source_id], ...$reported[(int) $fit->id]]));
        }

        return $out;
    }

    /** Deletes history older than KEEP_DAYS, a batch at a time. */
    public static function prune(): int
    {
        $before = now()->subDays(self::KEEP_DAYS);
        $deleted = 0;
        do {
            $n = DB::table(self::EVENTS)->where('created_at', '<', $before)->orderBy('id')->limit(1000)->delete();
            $deleted += $n;
        } while ($n === 1000);

        return $deleted;
    }

    private function assertEnabled(int $corporationId): void
    {
        if (! $this->enabledFor($corporationId)) {
            throw new DoctrineSyncException('Doctrine import is not turned on for this corporation.');
        }
    }

    private function fetch(string $slug): UpstreamDoctrine
    {
        try {
            $doctrine = UpstreamDoctrine::fromResponse($this->client->doctrine($slug));
        } catch (\InvalidArgumentException) {
            throw new DoctrineSyncException('The doctrine site sent an answer this plugin cannot read.');
        }
        if ($doctrine->slug !== $slug) {
            throw new DoctrineSyncException('The doctrine site sent a different doctrine than asked for.');
        }

        return $doctrine;
    }

    private function sourceId(int $corporationId, string $slug): ?int
    {
        $id = DB::table(self::SOURCES)->where('corporation_id', $corporationId)->where('slug', $slug)->value('id');

        return $id === null ? null : (int) $id;
    }

    /** @param list<int> $linkIds */
    private function plan(int $corporationId, UpstreamDoctrine $doctrine, ?int $sourceId, array $linkIds): array
    {
        $linked = [];
        if ($sourceId !== null) {
            $rows = DoctrineFit::where('corporation_id', $corporationId)->where('source_id', $sourceId)
                ->get(['id', 'fit_name', 'ship_type_id', 'sync_state']);
            $hulls = DB::table('invTypes')->whereIn('typeID', $rows->pluck('ship_type_id'))->pluck('typeName', 'typeID');
            foreach ($rows as $row) {
                $linked[] = [
                    'id' => (int) $row->id,
                    'label' => sprintf('%s (%s)', $row->fit_name, $hulls[$row->ship_type_id] ?? $row->ship_type_id),
                    'missing' => $row->sync_state === 'missing',
                ];
            }
        }

        $lookup = fn (array $names) => $this->sde->lookup($names);
        $resolve = function (UpstreamFit $fit) use ($lookup): array {
            $hull = $lookup([$fit->shipName])[mb_strtolower($fit->shipName)] ?? null;
            if ($hull === null || $this->sde->shipTypeIds([(int) $hull['id']]) === []) {
                return ['shipTypeId' => null, 'unresolved' => []];
            }
            $compiled = FitCompiler::compile(0, '', '', (int) $hull['id'], 0, $fit->eft, [], [], $lookup);

            return ['shipTypeId' => (int) $hull['id'], 'unresolved' => array_values($compiled->unresolved)];
        };
        // the doctrine a fit came from: whether it still holds the fit, for shared fits
        $sources = DB::table(self::SOURCES)->where('corporation_id', $corporationId)->get(['id', 'name', 'following'])->keyBy('id');
        // the database compares names, exactly as the two unique keys will
        $find = function (int $shipTypeId, string $fitName, string $doctrineName, ?int $shared) use ($corporationId, $sources, $sourceId): ?array {
            // this doctrine's copy of the same fit, whatever its name now: a rename upstream keeps the row
            $row = ($shared === null || $sourceId === null ? null
                : DoctrineFit::where('corporation_id', $corporationId)->where('source_id', $sourceId)
                    ->where('source_shared_id', $shared)->where('ship_type_id', $shipTypeId)->orderBy('id')->first())
                ?? DoctrineFit::where('corporation_id', $corporationId)->where('ship_type_id', $shipTypeId)->where('fit_name', $fitName)->first()
                ?? DoctrineFit::where('corporation_id', $corporationId)->where('doctrine', $doctrineName)->where('fit_name', $fitName)->first();
            if ($row === null) {
                return null;
            }
            $owner = $row->source_id === null ? null : $sources->get($row->source_id);

            return [
                'id' => (int) $row->id,
                'sourceId' => $row->source_id === null ? null : (int) $row->source_id,
                'eft' => (string) $row->eft,
                'eftHash' => $row->source_eft_hash,
                'missing' => $row->sync_state === 'missing',
                'sameHull' => (int) $row->ship_type_id === $shipTypeId,
                // a hand-made fit keeps no shared id, whatever an old link left behind
                'sharedId' => $row->source_id === null || $row->source_shared_id === null ? null : (int) $row->source_shared_id,
                'ownerFollowing' => $owner !== null && (bool) $owner->following,
                'ownerName' => $owner === null ? (string) $row->doctrine : (string) $owner->name,
                'fitName' => (string) $row->fit_name,
            ];
        };

        return SyncPlanner::plan($doctrine, $sourceId, $linked, $resolve, $find, array_map('intval', $linkIds));
    }

    /** @param list<int> $linkIds */
    private function write(int $corporationId, UpstreamDoctrine $doctrine, ?int $userId, array $linkIds): array
    {
        $now = now();
        $source = DB::table(self::SOURCES)->where('corporation_id', $corporationId)->where('slug', $doctrine->slug)
            ->lockForUpdate()->first();
        if ($source === null) {
            $sourceId = (int) DB::table(self::SOURCES)->insertGetId([
                'corporation_id' => $corporationId, 'slug' => $doctrine->slug, 'name' => $doctrine->name,
                'following' => true, 'created_by' => $userId, 'created_at' => $now, 'updated_at' => $now,
            ]);
        } else {
            $sourceId = (int) $source->id;
        }

        $actions = $this->plan($corporationId, $doctrine, $sourceId, $linkIds);
        $done = [];
        foreach ($actions as $action) {
            $done[] = $this->writeOne($action, $corporationId, $sourceId, $doctrine, $userId, $now);
        }

        $runId = (string) Str::ulid();
        $userName = $userId === null ? null : DB::table('users')->where('id', $userId)->value('name');
        $events = [];
        $report = ['held' => [], 'failed' => [], 'shared' => []];
        $counts = [];
        foreach ($done as $action) {
            $counts[$action->kind] = ($counts[$action->kind] ?? 0) + 1;
            if ($action->kind === SyncAction::HELD || $action->kind === SyncAction::FAILED) {
                $report[$action->kind][] = ['fit' => $action->label, 'detail' => (string) $action->detail];
            }
            if ($action->kind === SyncAction::SHARED) {
                // read back for the Shared tab: which fits this doctrine shares with the one that keeps them
                $report['shared'][] = ['fit' => $action->label, 'fitId' => $action->fitId, 'detail' => (string) $action->detail];
            }
            // a shared fit stays shared every hour: that is not news either
            if ($action->kind === SyncAction::UNCHANGED || $action->kind === SyncAction::SHARED) {
                continue;
            }
            // a fit still held or unreadable for the same reason is not news every hour
            if (($action->kind === SyncAction::HELD || $action->kind === SyncAction::FAILED)
                && SourceStatus::alreadyReported($source?->last_report, $action->kind, $action->label, $action->detail)) {
                continue;
            }
            $events[] = [
                'run_id' => $runId, 'corporation_id' => $corporationId, 'source_id' => $sourceId,
                'fit_id' => $action->fitId, 'kind' => $action->kind,
                'doctrine_label' => mb_substr($doctrine->name, 0, 100), 'fit_label' => mb_substr($action->label, 0, 255),
                'detail' => $action->detail === null ? null : mb_substr($action->detail, 0, 500),
                'created_by' => $userId, 'created_by_name' => $userName, 'created_at' => $now,
            ];
        }
        foreach (array_chunk($events, 200) as $chunk) {
            DB::table(self::EVENTS)->insert($chunk);
        }

        $changed = array_filter($done, static fn (SyncAction $a) => $a->writes() || $a->kind === SyncAction::MISSING) !== [];
        DB::table(self::SOURCES)->where('id', $sourceId)->update(array_filter([
            'name' => $doctrine->name,
            'following' => true,
            'upstream_status' => $doctrine->status,
            'upstream_version' => $doctrine->version,
            'last_checked_at' => $now,
            'last_changed_at' => $changed ? $now : null,
            'last_report' => json_encode($report, JSON_UNESCAPED_UNICODE),
            'updated_at' => $now,
        ], static fn ($v) => $v !== null) + ['last_error' => null]);

        return ['runId' => $runId, 'counts' => $counts, 'actions' => $done];
    }

    /** Applies one planned action; a unique-key race turns it into a held fit. */
    private function writeOne(SyncAction $action, int $corporationId, int $sourceId, UpstreamDoctrine $doctrine, ?int $userId, $now): SyncAction
    {
        $fit = $action->fit;
        try {
            DB::transaction(function () use ($action, $fit, $corporationId, $sourceId, $doctrine, $userId, $now): void {
                $linkedValues = fn () => [
                    'doctrine' => $doctrine->name,
                    'eft' => $fit->eft,
                    'source_id' => $sourceId,
                    'sync_state' => null,
                    'source_missing_at' => null,
                    'source_eft_hash' => UpstreamFit::hash($fit->eft),
                    'source_synced_at' => $now,
                    'source_shared_id' => $fit->shared,
                ];
                if (in_array($action->kind, [SyncAction::UPDATE, SyncAction::RETURNED, SyncAction::LINK, SyncAction::TAKE_OVER, SyncAction::MISSING, SyncAction::UNCHANGED], true)) {
                    // the plan came from a plain read; a user may have edited the fit since
                    $row = DoctrineFit::where('corporation_id', $corporationId)->whereKey($action->fitId)->lockForUpdate()
                        ->first(['id', 'source_id', 'sync_state', 'eft', 'source_eft_hash', 'source_shared_id', 'ship_type_id', 'fit_name', 'doctrine']);
                    // Whether the doctrine keeping a shared fit is still followed. A plain read, so inside
                    // this run's transaction it sees what the plan saw, not a newer value; not a lock, as
                    // that doctrine's own sync locks its source row before its fits and locking it here,
                    // after the fit, could deadlock. A doctrine followed again meanwhile simply finds the
                    // fit kept by this one and reports it as shared, so either way one doctrine keeps it.
                    $ownerFollowing = $action->kind !== SyncAction::TAKE_OVER || $row?->source_id === null ? null
                        : (bool) DB::table(self::SOURCES)->where('id', $row->source_id)->value('following');
                    if ($row === null || ! SyncPlanner::stillValid($action, [
                        'source_id' => $row->source_id, 'sync_state' => $row->sync_state, 'eft' => (string) $row->eft,
                        'source_eft_hash' => $row->source_eft_hash, 'ship_type_id' => (int) $row->ship_type_id,
                        'source_shared_id' => $row->source_shared_id, 'owner_following' => $ownerFollowing,
                    ], $sourceId)) {
                        throw new \UnexpectedValueException(self::CHANGED_MEANWHILE);
                    }
                }
                switch ($action->kind) {
                    case SyncAction::ADD:
                        DoctrineFit::create($linkedValues() + [
                            'corporation_id' => $corporationId, 'fit_name' => $fit->fitName,
                            'ship_type_id' => $action->shipTypeId, 'sort_order' => 0,
                            'created_by' => $userId, 'updated_by' => $userId,
                        ]);
                        break;
                    case SyncAction::UPDATE:
                    case SyncAction::RETURNED:
                    case SyncAction::LINK:
                    case SyncAction::TAKE_OVER:
                        // the last edit is this sync's: its user, or nobody for the hourly sync
                        DoctrineFit::whereKey($row->id)->firstOrFail()
                            ->fill($linkedValues() + self::renamesOf($row, $fit, $doctrine) + ['updated_by' => $userId])->save();
                        break;
                    case SyncAction::MISSING:
                        DoctrineFit::where('corporation_id', $corporationId)->whereKey($action->fitId)
                            ->update(['sync_state' => 'missing', 'source_missing_at' => $now, 'updated_by' => $userId]);
                        break;
                    case SyncAction::UNCHANGED:
                        // follows a doctrine or fit renamed upstream, a change of case or spacing included,
                        // and a fit that became (or stopped being) a shared fit; the EFT hash and the last
                        // editor stay, so an edit made here is still noticed
                        $changes = self::renamesOf($row, $fit, $doctrine)
                            + SyncPlanner::sharedChange(['source_shared_id' => $row->source_shared_id], $fit);
                        if ($changes !== []) {
                            DoctrineFit::where('corporation_id', $corporationId)->whereKey($action->fitId)->update($changes);
                        }
                        break;
                }
            });
        } catch (QueryException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) !== 1062) {
                throw $e;
            }

            return new SyncAction(SyncAction::HELD, $action->label, $fit, $action->shipTypeId, $action->fitId,
                match (true) {
                    $action->kind === SyncAction::TAKE_OVER => 'This doctrine already has another fit with this name, so the shared fit cannot move to it.',
                    str_starts_with((string) $action->detail, 'Renamed from') => 'Renamed on the doctrine site to a name another fit already has here; rename or delete that fit.',
                    default => 'Another fit already has this name in this doctrine or on this hull.',
                });
        } catch (\UnexpectedValueException $e) {
            if ($e->getMessage() !== self::CHANGED_MEANWHILE) {
                throw $e;
            }

            return new SyncAction(SyncAction::HELD, $action->label, $fit, $action->shipTypeId, $action->fitId, self::CHANGED_MEANWHILE);
        }
        if ($action->kind === SyncAction::ADD) {
            $id = DoctrineFit::where('corporation_id', $corporationId)->where('source_id', $sourceId)
                ->where('ship_type_id', $action->shipTypeId)->where('fit_name', $fit->fitName)->value('id');

            return new SyncAction($action->kind, $action->label, $fit, $action->shipTypeId, $id === null ? null : (int) $id);
        }

        return $action;
    }

    /** @return array<'fit_name'|'doctrine', string> */
    private static function renamesOf(DoctrineFit $row, ?UpstreamFit $fit, UpstreamDoctrine $doctrine): array
    {
        return $fit === null ? [] : SyncPlanner::renames(
            ['fit_name' => (string) $row->fit_name, 'doctrine' => (string) $row->doctrine], $fit, $doctrine->name);
    }

    /**
     * Backs up a 404 before anything is deleted: the doctrine list loads, is not empty
     * and lacks the doctrine. A wrong site address answering 404 to everything fails here.
     */
    private function unlisted(string $slug): bool
    {
        try {
            $slugs = array_column($this->client->doctrines(), 'slug');
        } catch (DoctrineSyncException) {
            return false;
        }

        return $slugs !== [] && ! in_array($slug, $slugs, true);
    }

    /**
     * A doctrine that left the site is no longer followed. Of its fits, those with a
     * required count or stock entries stay, marked gone so they can be edited; the rest
     * are deleted.
     *
     * Done once, when the 404 first comes: a doctrine no longer followed is left alone,
     * so a gone fit emptied by a move afterwards waits for its user to delete it.
     *
     * @return ?array{kept: int, deleted: int}  null when the doctrine is not followed (or never was)
     */
    private function leave(int $corporationId, string $slug, ?int $userId): ?array
    {
        $source = DB::table(self::SOURCES)->where('corporation_id', $corporationId)->where('slug', $slug)->lockForUpdate()->first();
        if ($source === null || ! (bool) $source->following) {
            return null;
        }
        $now = now();
        DB::table(self::SOURCES)->where('id', $source->id)->update(['following' => false, 'updated_at' => $now]);

        // locked first, so a count or stock entry saved meanwhile is seen before the fit is judged
        $fits = DoctrineFit::where('corporation_id', $corporationId)->where('source_id', $source->id)
            ->orderBy('id')->lockForUpdate()->get(['id', 'fit_name', 'ship_type_id', 'sync_state']);
        $ids = $fits->pluck('id');
        $used = DB::table(DoctrineFit::TARGETS_TABLE)->whereIn('fit_id', $ids)->where('target', '>', 0)->pluck('fit_id')
            ->merge(DB::table((new StockEntry())->getTable())->whereIn('fit_id', $ids)->pluck('fit_id'))
            ->map(static fn ($id): int => (int) $id)->flip();
        [$keep, $drop] = $fits->partition(static fn ($fit): bool => $used->has((int) $fit->id));
        $newlyGone = $keep->whereNull('sync_state');

        if ($newlyGone->isNotEmpty()) {
            DoctrineFit::whereIn('id', $newlyGone->pluck('id'))
                ->update(['sync_state' => 'missing', 'source_missing_at' => $now, 'updated_by' => $userId]);
        }
        if ($drop->isNotEmpty()) {
            // their required-count rows (all 0) go with them; history keeps its labels
            DoctrineFit::whereIn('id', $drop->pluck('id'))->delete();
        }

        $hulls = DB::table('invTypes')->whereIn('typeID', $fits->pluck('ship_type_id'))->pluck('typeName', 'typeID');
        $row = [
            'run_id' => (string) Str::ulid(), 'corporation_id' => $corporationId, 'source_id' => $source->id,
            'doctrine_label' => mb_substr((string) $source->name, 0, 100),
            'created_by' => $userId, 'created_by_name' => $userId === null ? null : DB::table('users')->where('id', $userId)->value('name'),
            'created_at' => $now,
        ];
        $label = static fn ($fit): string => mb_substr(sprintf('%s (%s)', $fit->fit_name, $hulls[$fit->ship_type_id] ?? $fit->ship_type_id), 0, 255);
        DB::table(self::EVENTS)->insert([
            $row + ['fit_id' => null, 'kind' => self::UNFOLLOWED, 'fit_label' => null,
                'detail' => 'The doctrine is no longer on the doctrine site, so it is no longer followed.'],
            ...$newlyGone->map(static fn ($fit) => $row + ['fit_id' => $fit->id, 'kind' => SyncAction::MISSING, 'fit_label' => $label($fit),
                'detail' => 'The doctrine is no longer on the doctrine site. Kept: it has required counts or stock.'])->all(),
            ...$drop->map(static fn ($fit) => $row + ['fit_id' => null, 'kind' => self::DELETED, 'fit_label' => $label($fit),
                'detail' => 'The doctrine is no longer on the doctrine site, and the fit had no required counts or stock.'])->all(),
        ]);

        return ['kept' => $keep->count(), 'deleted' => $drop->count()];
    }

    private function recordFailure(int $corporationId, string $slug, ?int $userId, string $message): void
    {
        $source = DB::table(self::SOURCES)->where('corporation_id', $corporationId)->where('slug', $slug)->first();
        if ($source === null) {
            return;
        }
        $now = now();
        DB::table(self::SOURCES)->where('id', $source->id)->update([
            'last_checked_at' => $now, 'last_error' => mb_substr($message, 0, 255), 'updated_at' => $now,
        ]);
        // once per new error, not every hour
        if ($source->last_error !== $message) {
            DB::table(self::EVENTS)->insert([
                'run_id' => (string) Str::ulid(), 'corporation_id' => $corporationId, 'source_id' => $source->id,
                'fit_id' => null, 'kind' => SyncAction::FAILED, 'doctrine_label' => mb_substr((string) $source->name, 0, 100),
                'fit_label' => null, 'detail' => mb_substr($message, 0, 500), 'created_by' => $userId,
                'created_by_name' => $userId === null ? null : DB::table('users')->where('id', $userId)->value('name'),
                'created_at' => $now,
            ]);
        }
    }
}
