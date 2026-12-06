<?php

declare(strict_types=1);

namespace Goemktg\Seat\SeatCustomPlugin\Services\Fuel;

use Goemktg\Seat\SeatCustomPlugin\Services\Locations;
use Goemktg\Seat\SeatCustomPlugin\Support\Fuel\FuelAssetWalk;
use Goemktg\Seat\SeatCustomPlugin\Support\Fuel\FuelMark;
use Goemktg\Seat\SeatCustomPlugin\Support\Fuel\FuelRules;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Fuel page data from SeAT's synced tables: structures, fuel bays, and fuel held in hangars.
 * Nothing here touches tokens; the caller has checked the user's permissions.
 */
class FuelService
{
    public const MAX_SYSTEMS = 50;

    public function __construct(private readonly Locations $locations)
    {
    }

    /** @return array{reserveLocationId: ?int, systems: list<int>, drillDays: int, structureDays: int} */
    public function settings(int $corporationId): array
    {
        $row = DB::table('custom_plugin_fuel_settings')->where('corporation_id', $corporationId)->first();

        return [
            'reserveLocationId' => $row?->reserve_location_id === null ? null : (int) $row->reserve_location_id,
            'drillDays' => (int) ($row->drill_days ?? FuelRules::TARGET_DAYS),
            'structureDays' => (int) ($row->structure_days ?? FuelRules::TARGET_DAYS),
            'systems' => DB::table('custom_plugin_fuel_stock_systems')->where('corporation_id', $corporationId)
                ->orderBy('system_id')->pluck('system_id')->map(static fn ($id): int => (int) $id)->all(),
        ];
    }

    /**
     * Systems the settings page offers: where the corporation has structures, plus those already chosen.
     *
     * @return list<int>
     */
    public function systemChoiceIds(int $corporationId): array
    {
        $ids = DB::table('corporation_structures')->where('corporation_id', $corporationId)->distinct()->pluck('system_id')
            ->map(static fn ($id): int => (int) $id)->all();

        return array_values(array_unique([...$ids, ...$this->settings($corporationId)['systems']]));
    }

    /**
     * @param  list<int>  $characterIds  characters linked to the viewer's account
     * @return array<string, mixed>
     */
    public function view(int $corporationId, array $characterIds, bool $canAssets, ?int $now = null): array
    {
        $now ??= time();
        $settings = $this->settings($corporationId);
        $this->purgeOldMarks($corporationId, $now);

        $structures = DB::table('corporation_structures')->where('corporation_id', $corporationId)
            ->get(['structure_id', 'type_id', 'system_id', 'fuel_expires', 'updated_at'])->all();
        $structureAt = $structures === [] ? null : $this->time(max(array_map(static fn ($s) => (string) $s->updated_at, $structures)));
        $ids = array_map(static fn ($s): int => (int) $s->structure_id, $structures);
        $names = $this->structureNames($ids);

        $bays = [];
        $assetsAt = null;
        if ($canAssets && $ids !== []) {
            $bays = $this->fuelBays($corporationId, $ids);
            $assetsAt = $this->time((string) DB::table('corporation_assets')->where('corporation_id', $corporationId)->max('updated_at'));
        }
        $bayAge = $assetsAt !== null && $now - $assetsAt <= FuelRules::MAX_DATA_AGE_SECONDS * 2;

        $marks = DB::table('custom_plugin_fuel_marks')->where('corporation_id', $corporationId)->get()->keyBy('structure_id');
        $done = [];
        $systems = [];
        foreach ($structures as $s) {
            $sid = (int) $s->structure_id;
            $expires = $s->fuel_expires === null ? null : $this->time((string) $s->fuel_expires);
            $isDrill = (int) $s->type_id === FuelRules::METENOX_TYPE_ID;
            $row = ['structureId' => $sid, 'name' => $names[$sid] ?? ('Structure #' . $sid), 'typeId' => (int) $s->type_id,
                'expires' => $expires === null ? null : gmdate('Y-m-d H:i', $expires), 'isDrill' => $isDrill];
            $row += $isDrill
                ? FuelRules::drill($expires, $now, $settings['drillDays'])
                : FuelRules::structure($expires, $bayAge ? ($bays[$sid] ?? 0) : null, $now, $assetsAt, $settings['structureDays']);
            $row['mark'] = null;
            if ($marks->has($sid)) {
                $m = $marks[$sid];
                $verdict = FuelMark::judge($this->time((string) $m->marked_at), $m->baseline_expires === null ? null : $this->time((string) $m->baseline_expires),
                    $expires, $structureAt, $now);
                if ($verdict === FuelMark::PENDING) {
                    $row['mark'] = ['markedAt' => gmdate('Y-m-d H:i', $this->time((string) $m->marked_at))];
                } else {
                    $done[] = (int) $m->id;
                }
            }
            $systems[(int) $s->system_id][] = $row;
        }
        if ($done !== []) {
            DB::table('custom_plugin_fuel_marks')->whereIn('id', $done)->delete();
        }

        $systemNames = $this->locations->systemNames(array_keys($systems));
        $counts = $this->stock($corporationId, $settings, $characterIds, array_keys($systems), $canAssets);
        $rows = [];
        $totalDrills = $totalOther = 0;
        foreach ($systems as $systemId => $list) {
            usort($list, static fn (array $a, array $b): int => [$a['remainingDays'], $a['name']] <=> [$b['remainingDays'], $b['name']]);
            $drills = count(array_filter($list, static fn (array $r): bool => $r['isDrill']));
            $other = array_sum(array_map(static fn (array $r): int => $r['isDrill'] ? 0 : (int) $r['target'], $list));
            $totalDrills += $drills;
            $totalOther += $other;
            $have = $counts['systems'][$systemId] ?? null;
            $rows[] = [
                'systemId' => $systemId, 'system' => $systemNames[$systemId] ?? ('System #' . $systemId),
                'drills' => $drills, 'structures' => count($list) - $drills, 'details' => $list,
                'source' => in_array($systemId, $settings['systems'], true) ? 'corporation' : 'you',
                'blocks' => $have === null ? null : FuelRules::stockItem($have['blocks'], FuelRules::blockStockTarget($drills, $other, $settings['drillDays'])),
                'gas' => $have === null ? null : FuelRules::stockItem($have['gas'], FuelRules::gasStockTarget($drills, $settings['drillDays'])),
                'needsResupply' => count(array_filter($list, static fn (array $r): bool => $r['needsResupply'])) > 0,
            ];
        }
        usort($rows, static fn (array $a, array $b): int => strnatcasecmp($a['system'], $b['system']));

        $reserve = null;
        if ($counts['reserve'] !== null) {
            $reserve = [
                'location' => $this->locations->names([$settings['reserveLocationId']])[$settings['reserveLocationId']] ?? '',
                'blocks' => FuelRules::stockItem($counts['reserve']['blocks'], FuelRules::blockStockTarget($totalDrills, $totalOther, $settings['drillDays'])),
                'gas' => FuelRules::stockItem($counts['reserve']['gas'], FuelRules::gasStockTarget($totalDrills, $settings['drillDays'])),
            ];
        }

        return [
            'rows' => $rows, 'reserve' => $reserve, 'settings' => $settings, 'canAssets' => $canAssets,
            'structuresAt' => $structureAt === null ? null : gmdate('Y-m-d H:i', $structureAt),
            'structuresOld' => $structureAt === null || $now - $structureAt > FuelRules::MAX_DATA_AGE_SECONDS,
            'assetsOld' => $canAssets && ! $bayAge && $ids !== [],
            'noStructures' => $structures === [],
        ];
    }

    /**
     * @param  array{reserveLocationId: ?int, systems: list<int>, drillDays: int, structureDays: int}  $settings
     * @param  list<int>  $characterIds
     * @param  list<int>  $systemIds  systems that have structures
     * @return array{systems: array<int, array{blocks: int, gas: int}>, reserve: ?array{blocks: int, gas: int}}
     */
    private function stock(int $corporationId, array $settings, array $characterIds, array $systemIds, bool $canAssets): array
    {
        $out = ['systems' => [], 'reserve' => null];
        $corpSystems = array_values(array_intersect($settings['systems'], $systemIds));
        $mineSystems = array_values(array_diff($systemIds, $settings['systems']));

        if ($canAssets && ($corpSystems !== [] || $settings['reserveLocationId'] !== null)) {
            $resolved = $this->resolveCorporation($corporationId);
            $places = $this->locations->systemsOf(array_values(array_unique(array_column($resolved, 'root'))));
            $inHangar = static fn (array $a): bool => array_filter($a['flags'], static fn (string $f): bool => str_starts_with($f, 'CorpSAG')) !== [];
            foreach ($corpSystems as $sid) {
                $out['systems'][$sid] = FuelAssetWalk::tally($resolved, fn (array $a): bool => $inHangar($a)
                    && ($a['root'] === $sid || ($places[$a['root']] ?? null) === $sid));
            }
            if ($settings['reserveLocationId'] !== null) {
                $out['reserve'] = FuelAssetWalk::tally($resolved, fn (array $a): bool => $inHangar($a) && $a['root'] === $settings['reserveLocationId']);
            }
        }
        if ($mineSystems !== [] && $characterIds !== []) {
            $resolved = $this->resolvePersonal($characterIds);
            $places = $this->locations->systemsOf(array_values(array_unique(array_column($resolved, 'root'))));
            foreach ($mineSystems as $sid) {
                $out['systems'][$sid] = FuelAssetWalk::tally($resolved, static fn (array $a): bool => $a['root'] === $sid || ($places[$a['root']] ?? null) === $sid);
            }
        } else {
            foreach ($mineSystems as $sid) {
                $out['systems'][$sid] = ['blocks' => 0, 'gas' => 0];
            }
        }

        return $out;
    }

    /** @return list<array{typeId: int, quantity: int, root: int, flags: list<string>}> */
    private function resolveCorporation(int $corporationId): array
    {
        $rows = DB::table('corporation_assets')->where('corporation_id', $corporationId)
            ->whereIn('type_id', $this->fuelTypes())->where('location_flag', '!=', 'StructureFuel')
            ->get(['item_id', 'type_id', 'quantity', 'location_id', 'location_flag'])->map(static fn ($r): array => (array) $r)->all();

        return FuelAssetWalk::resolve($rows, static fn (array $ids): array => DB::table('corporation_assets')->where('corporation_id', $corporationId)
            ->whereIn('item_id', $ids)->get(['item_id', 'location_id', 'location_flag'])->map(static fn ($r): array => (array) $r)->all());
    }

    /**
     * @param  list<int>  $characterIds
     * @return list<array{typeId: int, quantity: int, root: int, flags: list<string>}>
     */
    private function resolvePersonal(array $characterIds): array
    {
        $rows = [];
        foreach (array_chunk($characterIds, 500) as $chunk) {
            foreach (DB::table('character_assets')->whereIn('character_id', $chunk)->whereIn('type_id', $this->fuelTypes())
                ->get(['item_id', 'type_id', 'quantity', 'location_id', 'location_flag']) as $r) {
                $rows[] = (array) $r;
            }
        }

        return FuelAssetWalk::resolve($rows, static fn (array $ids): array => DB::table('character_assets')->whereIn('character_id', $characterIds)
            ->whereIn('item_id', $ids)->get(['item_id', 'location_id', 'location_flag'])->map(static fn ($r): array => (array) $r)->all());
    }

    /**
     * @param  list<int>  $structureIds
     * @return array<int, int> structure id => fuel blocks in its fuel bay
     */
    private function fuelBays(int $corporationId, array $structureIds): array
    {
        $out = [];
        foreach (array_chunk($structureIds, 1000) as $chunk) {
            foreach (DB::table('corporation_assets')->where('corporation_id', $corporationId)->where('location_flag', 'StructureFuel')
                ->whereIn('location_id', $chunk)->whereIn('type_id', FuelRules::FUEL_BLOCK_TYPE_IDS)->get(['location_id', 'quantity']) as $r) {
                $out[(int) $r->location_id] = ($out[(int) $r->location_id] ?? 0) + max(1, (int) $r->quantity);
            }
        }

        return $out;
    }

    /** @return list<int> */
    private function fuelTypes(): array
    {
        return [...FuelRules::FUEL_BLOCK_TYPE_IDS, FuelRules::MAGMATIC_GAS_TYPE_ID];
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    private function structureNames(array $ids): array
    {
        $out = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $out += DB::table('universe_structures')->whereIn('structure_id', $chunk)->pluck('name', 'structure_id')->map(static fn ($n): string => (string) $n)->all();
        }

        return $out;
    }

    private function time(string $value): int
    {
        return $value === '' ? 0 : Carbon::parse($value, 'UTC')->getTimestamp();
    }

    /** Marks nobody settled in two days: nothing else removes them when a structure is gone. */
    private function purgeOldMarks(int $corporationId, int $now): void
    {
        DB::table('custom_plugin_fuel_marks')->where('corporation_id', $corporationId)
            ->where('marked_at', '<', gmdate('Y-m-d H:i:s', $now - FuelMark::PENDING_MAX_SECONDS))->delete();
    }

    /** Records "added". An existing mark keeps its baseline, so a second click changes nothing. */
    public function mark(int $corporationId, int $structureId, int $userId, ?int $now = null): ?string
    {
        $now ??= time();
        $s = DB::table('corporation_structures')->where('corporation_id', $corporationId)->where('structure_id', $structureId)->first(['fuel_expires', 'updated_at']);
        if ($s === null) {
            return 'This structure is not in the current data.';
        }
        $expires = $s->fuel_expires === null ? null : $this->time((string) $s->fuel_expires);
        $refusal = FuelMark::refusal($expires, $this->time((string) $s->updated_at), $now);
        if ($refusal !== null) {
            return $refusal;
        }
        DB::table('custom_plugin_fuel_marks')->insertOrIgnore([
            'corporation_id' => $corporationId, 'structure_id' => $structureId, 'marked_by' => $userId,
            'marked_at' => gmdate('Y-m-d H:i:s', $now),
            'baseline_expires' => $expires === null ? null : gmdate('Y-m-d H:i:s', $expires),
            'created_at' => gmdate('Y-m-d H:i:s', $now), 'updated_at' => gmdate('Y-m-d H:i:s', $now),
        ]);

        return null;
    }

    public function unmark(int $corporationId, int $structureId): void
    {
        DB::table('custom_plugin_fuel_marks')->where('corporation_id', $corporationId)->where('structure_id', $structureId)->delete();
    }

    /**
     * Saves the choices of one corporation. The settings row is locked first, so two saves of the list
     * cannot together go over the limit.
     *
     * @param  list<int>  $systemIds
     */
    public function saveSettings(int $corporationId, ?int $reserveLocationId, array $systemIds, int $userId, int $drillDays = FuelRules::TARGET_DAYS, int $structureDays = FuelRules::TARGET_DAYS): void
    {
        if (! FuelRules::validDays($drillDays) || ! FuelRules::validDays($structureDays)) {
            throw new \InvalidArgumentException('Days of fuel must be between ' . FuelRules::MIN_DAYS . ' and ' . FuelRules::MAX_DAYS . '.');
        }
        $systemIds = array_values(array_unique(array_filter($systemIds, static fn (int $id): bool => $id > 0)));
        DB::transaction(function () use ($corporationId, $reserveLocationId, $systemIds, $userId, $drillDays, $structureDays): void {
            DB::table('custom_plugin_fuel_settings')->insertOrIgnore(['corporation_id' => $corporationId, 'created_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s')]);
            DB::table('custom_plugin_fuel_settings')->where('corporation_id', $corporationId)->lockForUpdate()->first();
            DB::table('custom_plugin_fuel_settings')->where('corporation_id', $corporationId)
                ->update(['reserve_location_id' => $reserveLocationId, 'drill_days' => $drillDays, 'structure_days' => $structureDays, 'updated_by' => $userId, 'updated_at' => gmdate('Y-m-d H:i:s')]);
            DB::table('custom_plugin_fuel_stock_systems')->where('corporation_id', $corporationId)->delete();
            foreach ($systemIds as $id) {
                DB::table('custom_plugin_fuel_stock_systems')->insert(['corporation_id' => $corporationId, 'system_id' => $id]);
            }
        });
    }
}
