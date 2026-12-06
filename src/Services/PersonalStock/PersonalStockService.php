<?php

declare(strict_types=1);

namespace Goemktg\Seat\SeatCustomPlugin\Services\PersonalStock;

use Goemktg\Seat\SeatCustomPlugin\Conformance\FitMatcher;
use Goemktg\Seat\SeatCustomPlugin\Conformance\HangarReport;
use Goemktg\Seat\SeatCustomPlugin\Conformance\ShipName;
use Goemktg\Seat\SeatCustomPlugin\Models\DoctrineFit;
use Goemktg\Seat\SeatCustomPlugin\Models\PersonalFit;
use Goemktg\Seat\SeatCustomPlugin\Models\PersonalStockSettings;
use Goemktg\Seat\SeatCustomPlugin\Services\CorporationAccess;
use Goemktg\Seat\SeatCustomPlugin\Services\HangarCheckService;
use Goemktg\Seat\SeatCustomPlugin\Services\Locations;
use Goemktg\Seat\SeatCustomPlugin\Services\SdeTypes;
use Goemktg\Seat\SeatCustomPlugin\Support\PersonalStock\FitSet;
use Goemktg\Seat\SeatCustomPlugin\Support\PersonalStock\Rules;
use Goemktg\Seat\SeatCustomPlugin\Support\PersonalStock\Shortfall;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Seat\Eveapi\Models\Corporation\CorporationInfo;

/**
 * Builds the My Stock page for the signed-in user: their fit lines against the ships and stock of the
 * characters linked to their SeAT account, in the systems they chose.
 *
 * Counting is for the account's own characters only. Corporation data is read only where the user holds
 * the permission right now, each time the page is built.
 */
class PersonalStockService
{
    /** SeAT's own ability for reading a corporation's assets. */
    public const ASSET_ABILITY = 'corporation.asset';

    public function __construct(
        private readonly SdeTypes $sde,
        private readonly HangarCheckService $hangar,
        private readonly PersonalAssets $assets,
        private readonly Locations $locations,
        private readonly CorporationAccess $access,
    ) {
    }

    /**
     * Characters linked to the account: those still linked, how many were removed, and their names.
     * Only the link's id and removal time are read, never the token.
     *
     * @return array{active: list<int>, excluded: int, names: array<int, string>}
     */
    public function characters(int $userId): array
    {
        $links = DB::table('refresh_tokens')->where('user_id', $userId)->get(['character_id', 'deleted_at'])
            ->map(static fn ($r): array => ['character_id' => (int) $r->character_id, 'deleted_at' => $r->deleted_at])->all();
        $parts = Rules::partitionCharacters($links);
        $names = $parts['active'] === [] ? [] : DB::table('character_infos')->whereIn('character_id', $parts['active'])
            ->pluck('name', 'character_id')->map(static fn ($n): string => (string) $n)->all();

        return $parts + ['names' => $names];
    }

    /**
     * The user's fit lines as FitSet reads them, with the corporation fits they point at.
     *
     * @return list<array>
     */
    public function fitSet(int $userId): array
    {
        $rows = DB::table(PersonalFit::TABLE)->where('user_id', $userId)->get()->map(static fn ($r): array => [
            'id' => (int) $r->id,
            'corp_fit_id' => $r->corp_fit_id === null ? null : (int) $r->corp_fit_id,
            'doctrine' => $r->doctrine, 'fit_name' => $r->fit_name,
            'ship_type_id' => $r->ship_type_id === null ? null : (int) $r->ship_type_id,
            'eft' => $r->eft,
            'bays' => $r->bays === null ? null : json_decode((string) $r->bays, true),
            'container' => $r->container === null ? null : json_decode((string) $r->container, true),
            'target' => (int) $r->target, 'sort_order' => (int) $r->sort_order,
        ])->all();

        $linked = array_values(array_filter(array_column($rows, 'corp_fit_id')));
        $corpFits = $linked === [] ? [] : DoctrineFit::whereIn('id', $linked)->get()->mapWithKeys(static fn (DoctrineFit $f): array => [
            (int) $f->id => [
                'corporation_id' => (int) $f->corporation_id, 'doctrine' => (string) $f->doctrine, 'fit_name' => (string) $f->fit_name,
                'ship_type_id' => (int) $f->ship_type_id, 'eft' => (string) $f->eft,
                'bays' => $f->bays, 'container' => $f->container, 'sync_state' => $f->sync_state,
            ],
        ])->all();

        // asked on every build: a corporation whose access was withdrawn disappears at once
        $allowed = array_fill_keys($this->access->allowed()->pluck('corporation_id')->map(static fn ($id): int => (int) $id)->all(), true);

        return FitSet::build($rows, $corpFits, $allowed);
    }

    /**
     * @return array<string, mixed>
     */
    public function view(int $userId, bool $fresh = false): array
    {
        $chars = $this->characters($userId);
        $settings = PersonalStockSettings::for($userId);
        $set = $this->fitSet($userId);
        $active = array_values(array_filter($set, static fn (array $e): bool => $e['status'] === FitSet::ACTIVE));

        $models = array_map(static fn (array $e): DoctrineFit => (new DoctrineFit())->forceFill([
            'id' => $e['id'], 'doctrine' => $e['doctrine'], 'fit_name' => $e['name'], 'ship_type_id' => $e['shipTypeId'],
            'eft' => $e['eft'], 'bays' => $e['bays'], 'container' => $e['container'],
        ]), $active);
        $compiled = $this->hangar->compileAll(collect($models), 'personal-fit:' . $userId);

        $cached = $this->assets->scan($userId, $chars['active'], $fresh);
        $scan = $cached['scan'];
        $current = $chars['active'] === [] ? [] : DB::table('character_locations')->whereIn('character_id', $chars['active'])
            ->pluck('solar_system_id', 'character_id')->map(static fn ($id): int => (int) $id)->all();
        $chosen = array_fill_keys($settings['systems'], true);

        $ships = [];
        foreach ($scan->ships as $ship) {
            $place = $scan->shipPlaces[$ship->itemId];
            if (Rules::counts($place['systemId'], $chosen, $settings['includeCurrent'], $current[$place['characterId']] ?? null)) {
                $ships[] = $ship;
            }
        }
        $stockMaps = [];
        foreach ($scan->stock as $characterId => $bySystem) {
            foreach ($bySystem as $systemId => $items) {
                if (Rules::counts($systemId === 0 ? null : $systemId, $chosen, $settings['includeCurrent'], $current[$characterId] ?? null)) {
                    $stockMaps[] = $items;
                }
            }
        }

        $corpHangar = $this->corporationHangar($settings, $fresh);
        if ($corpHangar['stock'] !== []) {
            $stockMaps[] = $corpHangar['stock'];
        }
        $stock = Shortfall::merge($stockMaps);

        $typeIds = HangarCheckService::typeIdsOf($ships, $compiled);
        foreach ($compiled as $fit) {
            $typeIds[] = $fit->shipTypeId;
        }
        $hulls = $this->sde->shipTypeIds(array_map(static fn ($s) => $s->typeId, $ships));
        $report = HangarReport::build(
            $ships, $compiled,
            array_column($active, 'target', 'id'),
            new FitMatcher($this->sde->rigTiers(HangarCheckService::rigTypeIdsOf($ships, $compiled))),
            static fn (int $typeId): bool => isset($hulls[$typeId]),
        );

        $need = Shortfall::needed($report->fits, $report->problems);
        $toGet = Shortfall::toGet($need, $stock);

        // where each fit's named ships are
        $fitByKey = [];
        foreach ($compiled as $fit) {
            $fitByKey[$fit->shipTypeId . '|' . HangarReport::nameKey($fit->name)] = $fit->id;
        }
        $fitPlaces = [];
        foreach ($ships as $ship) {
            // same reading of "<fit name> | <number>" as Hangar Check
            $fitName = ShipName::split($ship->name, static fn (string $name): bool => isset($fitByKey[$ship->typeId . '|' . $name]))['fit'];
            $fitId = $fitByKey[$ship->typeId . '|' . $fitName] ?? null;
            if ($fitId !== null) {
                $systemId = (int) $scan->shipPlaces[$ship->itemId]['systemId'];
                $fitPlaces[$fitId][$systemId] = ($fitPlaces[$fitId][$systemId] ?? 0) + 1;
            }
        }

        $capitals = $scan->capitals;
        $systemIds = array_merge(
            $settings['systems'], array_keys($scan->hangarSystems), array_values($current),
            array_filter(array_column($capitals, 'systemId')),
            ...array_map('array_keys', array_values($fitPlaces)),
        );
        $systemNames = $this->locations->systemNames(array_values(array_unique(array_map('intval', $systemIds))));
        $placeNames = $this->locations->names(array_values(array_unique(array_column($capitals, 'locationId'))));

        $names = $this->sde->names(array_values(array_unique(array_merge($typeIds, array_keys($need), array_column($capitals, 'typeId')))));
        foreach ($compiled as $fit) {
            $names = $fit->names + $names;
        }

        $corporations = CorporationInfo::whereIn('corporation_id', array_filter(array_column($set, 'corporationId')))->pluck('name', 'corporation_id')->all();
        $byRow = array_column($report->fits, null, 'fitId');
        $nameOfRow = array_column($set, 'name', 'id');
        $lines = [];
        foreach ($set as $entry) {
            $row = $byRow[$entry['id']] ?? null;
            $places = [];
            foreach ($fitPlaces[$entry['id']] ?? [] as $systemId => $count) {
                $places[$systemNames[$systemId] ?? ('System #' . $systemId)] = $count;
            }
            ksort($places);
            $lines[] = $entry + [
                'corporationName' => $entry['corporationId'] === null ? null : (string) ($corporations[$entry['corporationId']] ?? ('Corporation #' . $entry['corporationId'])),
                'hull' => $names[$entry['shipTypeId']] ?? null,
                'conflictName' => $entry['conflictWith'] === null ? null : ($nameOfRow[$entry['conflictWith']] ?? null),
                'ready' => $row['match'] ?? 0, 'needFix' => $row['needFix'] ?? 0, 'short' => $row['short'] ?? 0,
                'missing' => $row['missing'] ?? 0, 'named' => $row['named'] ?? 0, 'places' => $places,
            ];
        }

        return [
            'characters' => ['counted' => count($chars['active']), 'excluded' => $chars['excluded'], 'names' => $chars['names'],
                'withAssets' => $cached['withAssets'], 'syncedAt' => $cached['syncedAt']],
            'settings' => $settings,
            'systems' => array_map(static fn (int $id): array => ['id' => $id, 'name' => $systemNames[$id] ?? ('System #' . $id)], $settings['systems']),
            'hangarSystems' => array_map(static fn (int $id): string => $systemNames[$id] ?? ('System #' . $id), array_keys($scan->hangarSystems)),
            'currentSystems' => array_map(static fn (int $id): string => $systemNames[$id] ?? ('System #' . $id), array_values(array_unique(array_values($current)))),
            'lines' => $lines,
            'report' => $report,
            'problemGroups' => $report->problemGroups(),
            'names' => $names,
            'toGet' => $toGet,
            'copyText' => Shortfall::copyText($toGet, $names),
            'stockKinds' => count($stock),
            'corpHangar' => $corpHangar,
            'capitals' => $this->capitalRows($capitals, $names, $systemNames, $placeNames),
            'capitalList' => $this->capitalList($scan->capitalItems, $names, $systemNames, $placeNames, $chars['names']),
            'unknownPlaceItems' => $scan->unknownPlaceItems,
            'countedShips' => count($ships),
            'allShips' => count($scan->ships),
        ];
    }

    /**
     * Corporations and offices the user can pick a hangar division from: where they hold SeAT's asset permission.
     *
     * @return list<array{value: string, corporationId: int, locationId: int, label: string}>
     */
    public function hangarChoices(): array
    {
        $choices = [];
        foreach ($this->access->allowedFor(self::ASSET_ABILITY) as $corporation) {
            foreach ($this->locations->officeLocations($corporation->corporation_id) as $locationId => $name) {
                $choices[] = ['value' => $corporation->corporation_id . ':' . $locationId, 'corporationId' => (int) $corporation->corporation_id,
                    'locationId' => (int) $locationId, 'label' => $corporation->name . ' · ' . $name];
            }
        }

        return $choices;
    }

    /**
     * Whether the user may read this corporation's assets right now.
     */
    public function mayReadAssets(int $corporationId): bool
    {
        $corporation = CorporationInfo::find($corporationId);

        return $corporation !== null && Gate::allows(self::ASSET_ABILITY, $corporation);
    }

    /**
     * Corporation fits the user may add: those of corporations they can view, not yet on their list.
     *
     * @param  list<array>  $set  from fitSet()
     * @return list<array{id: int, label: string}>
     */
    public function corporationFitChoices(array $set): array
    {
        $corporations = $this->access->allowed();
        if ($corporations->isEmpty()) {
            return [];
        }
        $taken = array_filter(array_column($set, 'corpFitId'));
        $fits = DoctrineFit::whereIn('corporation_id', $corporations->pluck('corporation_id'))
            ->orderBy('corporation_id')->orderBy('doctrine')->orderBy('fit_name')->get();
        $hulls = $this->sde->names($fits->pluck('ship_type_id')->all());
        $corpNames = $corporations->pluck('name', 'corporation_id');
        $out = [];
        foreach ($fits as $fit) {
            if (in_array((int) $fit->id, $taken, true)) {
                continue;
            }
            $out[] = ['id' => (int) $fit->id, 'label' => sprintf('%s · %s · %s (%s)', $corpNames[$fit->corporation_id] ?? '', $fit->doctrine, $fit->fit_name, $hulls[$fit->ship_type_id] ?? ('Type #' . $fit->ship_type_id))];
        }

        return $out;
    }

    /**
     * @param  array{corporationId: ?int, locationId: ?int, division: ?int}  $settings
     * @return array{configured: bool, allowed: bool, label: ?string, stock: array<int, int>}
     */
    private function corporationHangar(array $settings, bool $fresh): array
    {
        if ($settings['corporationId'] === null || $settings['locationId'] === null || $settings['division'] === null) {
            return ['configured' => false, 'allowed' => false, 'label' => null, 'stock' => []];
        }
        $corporation = CorporationInfo::find($settings['corporationId']);
        // the permission is read now; the cached stock is never handed out without it, and the office name is not shown without it
        if ($corporation === null || ! Gate::allows(self::ASSET_ABILITY, $corporation)) {
            return ['configured' => true, 'allowed' => false, 'label' => $corporation?->name ?? ('Corporation #' . $settings['corporationId']), 'stock' => []];
        }
        $label = sprintf('%s · %s · division %d', $corporation->name,
            $this->locations->names([$settings['locationId']])[$settings['locationId']] ?? ('Location #' . $settings['locationId']), $settings['division']);

        return ['configured' => true, 'allowed' => true, 'label' => $label,
            'stock' => $this->assets->corporationHangar($settings['corporationId'], $settings['locationId'], $settings['division'], $fresh)];
    }

    private static function placeLabel(int $locationId, ?int $systemId, array $systemNames, array $placeNames): string
    {
        $system = $systemId === null ? null : ($systemNames[$systemId] ?? null);

        return $systemId === $locationId
            ? 'In space · ' . ($system ?? 'System #' . $locationId)
            : ($placeNames[$locationId] ?? ('Location #' . $locationId)) . ($system !== null && ! str_contains((string) ($placeNames[$locationId] ?? ''), $system) ? ' · ' . $system : '');
    }

    /**
     * Every capital hull of the account's characters, one row each, for the "View all" list.
     *
     * @param  list<array{itemId: int, typeId: int, locationId: int, systemId: ?int, characterId: int, name: ?string, assembled: bool, quantity: int}>  $items
     * @param  array<int, string>  $characterNames  only the characters still linked to the account
     * @return list<array{hull: string, name: ?string, assembled: bool, quantity: int, character: string, place: string}>
     */
    private function capitalList(array $items, array $names, array $systemNames, array $placeNames, array $characterNames): array
    {
        $rows = [];
        foreach ($items as $item) {
            $rows[] = [
                'hull' => $names[$item['typeId']] ?? ('Type #' . $item['typeId']),
                'name' => $item['name'], 'assembled' => $item['assembled'], 'quantity' => $item['quantity'],
                'character' => $characterNames[$item['characterId']] ?? ('Character #' . $item['characterId']),
                'place' => self::placeLabel($item['locationId'], $item['systemId'], $systemNames, $placeNames),
            ];
        }
        usort($rows, static fn (array $a, array $b): int => strcasecmp($a['hull'], $b['hull']) ?: strcasecmp($a['place'], $b['place'])
            ?: strcasecmp($a['character'], $b['character']) ?: strcasecmp((string) $a['name'], (string) $b['name']));

        return $rows;
    }

    /**
     * @param  list<array{typeId: int, locationId: int, systemId: ?int, assembled: int, packaged: int}>  $capitals
     * @return list<array{typeId: int, name: string, assembled: int, packaged: int, places: list<array{label: string, assembled: int, packaged: int}>}>
     */
    private function capitalRows(array $capitals, array $names, array $systemNames, array $placeNames): array
    {
        $byType = [];
        foreach ($capitals as $row) {
            $byType[$row['typeId']] ??= ['typeId' => $row['typeId'], 'name' => $names[$row['typeId']] ?? ('Type #' . $row['typeId']), 'assembled' => 0, 'packaged' => 0, 'places' => []];
            $byType[$row['typeId']]['assembled'] += $row['assembled'];
            $byType[$row['typeId']]['packaged'] += $row['packaged'];
            $label = self::placeLabel($row['locationId'], $row['systemId'], $systemNames, $placeNames);
            $byType[$row['typeId']]['places'][] = ['label' => $label, 'assembled' => $row['assembled'], 'packaged' => $row['packaged']];
        }
        usort($byType, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return $byType;
    }
}
