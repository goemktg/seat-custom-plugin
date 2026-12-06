<?php

declare(strict_types=1);

namespace Goemktg\Seat\SeatCustomPlugin\Services;

use Goemktg\Seat\SeatCustomPlugin\Conformance\CompiledFit;
use Goemktg\Seat\SeatCustomPlugin\Conformance\FitCompiler;
use Goemktg\Seat\SeatCustomPlugin\Conformance\FitMatcher;
use Goemktg\Seat\SeatCustomPlugin\Conformance\HangarReport;
use Goemktg\Seat\SeatCustomPlugin\Conformance\ShipTreeBuilder;
use Goemktg\Seat\SeatCustomPlugin\Models\DoctrineFit;
use Goemktg\Seat\SeatCustomPlugin\Models\DoctrineStaging;
use Goemktg\Seat\SeatCustomPlugin\Models\HangarSettings;
use Goemktg\Seat\SeatCustomPlugin\Services\DoctrineSync\DoctrineSync;
use Goemktg\Seat\SeatCustomPlugin\Support\PersonalStock\CorpHangarStock;
use Goemktg\Seat\SeatCustomPlugin\Support\PersonalStock\Shortfall;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Builds the Hangar Check report for one staging from SeAT's synced
 * corporation assets.
 */
class HangarCheckService
{
    /** ship -> module/bay item -> container -> container contents */
    private const ASSET_DEPTH = 4;

    /** bump when CompiledFit's shape changes */
    private const COMPILED_FORMAT = 1;

    public function __construct(private readonly SdeTypes $sde)
    {
    }

    /**
     * @return array{report: HangarReport, names: array<int, string>, syncedAt: ?string, hasOffice: bool, sharedFitIds: list<int>, order: string, toGet: array<int, int>, copyText: string}
     */
    public function report(DoctrineStaging $staging): array
    {
        $fits = DoctrineFit::where('corporation_id', $staging->corporation_id)
            ->orderBy('sort_order')->orderBy('doctrine')->orderBy('fit_name')
            ->get();
        $compiled = $this->compileAll($fits);

        $officeIds = DB::table('corporation_assets')
            ->where('corporation_id', $staging->corporation_id)
            ->where('location_id', $staging->location_id)
            ->where('location_flag', 'OfficeFolder')
            ->pluck('item_id')->map(static fn ($id) => (int) $id)->all();

        [$rows, $syncedAt] = $this->assetRows($staging->corporation_id, $officeIds);
        $ships = ShipTreeBuilder::fromOfficeAssets($officeIds, $rows);

        $typeIds = self::typeIdsOf($ships, $compiled);

        $hulls = $this->sde->shipTypeIds(array_map(static fn ($s) => $s->typeId, $ships));
        $order = HangarSettings::order((int) $staging->corporation_id);
        $report = HangarReport::build(
            $ships,
            $compiled,
            DoctrineFit::targetsAtStaging($staging->id),
            new FitMatcher($this->sde->rigTiers(self::rigTypeIdsOf($ships, $compiled))),
            static fn (int $typeId): bool => isset($hulls[$typeId]),
            $order,
            $this->sde->names(array_keys($hulls)),
        );

        // what is still to get for every fit together: whole ships for the missing count, the lacking parts of
        // assembled ships, less the loose parts lying in the office (ships count by their fitted modules)
        $need = Shortfall::needed($report->fits, $report->problems);
        $toGet = Shortfall::toGet($need, $this->looseStock($staging->corporation_id, $officeIds));

        $names = $this->sde->names(array_values(array_unique(array_merge($typeIds, array_keys($need)))));
        foreach ($compiled as $fit) {
            $names = $fit->names + $names;
        }

        return ['report' => $report, 'names' => $names, 'syncedAt' => $syncedAt, 'hasOffice' => $officeIds !== [], 'order' => $order,
            'sharedFitIds' => array_keys(DoctrineSync::sharedFits($staging->corporation_id)),
            'toGet' => $toGet, 'copyText' => Shortfall::copyText($toGet, $names)];
    }

    /**
     * Loose stock in every hangar division of the staging's office, containers included; assembled ships are not stock.
     *
     * @param  list<int>  $officeIds
     * @return array<int, int> type id => quantity
     */
    private function looseStock(int $corporationId, array $officeIds): array
    {
        if ($officeIds === []) {
            return [];
        }
        $ships = $this->sde->allShipTypeIds();
        $columns = ['item_id', 'type_id', 'quantity', 'location_id', 'is_singleton'];

        return CorpHangarStock::read(
            DB::table('corporation_assets')->where('corporation_id', $corporationId)->whereIn('location_id', $officeIds)
                ->where('location_flag', 'like', 'CorpSAG%')->get($columns)->map(static fn ($r): array => (array) $r)->all(),
            static fn (int $typeId): bool => isset($ships[$typeId]),
            static fn (array $ids): array => DB::table('corporation_assets')->where('corporation_id', $corporationId)
                ->whereIn('location_id', $ids)->get($columns)->map(static fn ($r): array => (array) $r)->all(),
        );
    }

    /**
     * The type ids a comparison may meet: only what sits in or on the ships, plus the fits,
     * needs names.
     *
     * @param  list<\Goemktg\Seat\SeatCustomPlugin\Conformance\ShipSnapshot>  $ships
     * @param  list<CompiledFit>  $compiled
     * @return list<int>
     */
    public static function typeIdsOf(array $ships, array $compiled): array
    {
        $typeIds = [];
        foreach ($ships as $ship) {
            $typeIds[] = $ship->typeId;
            foreach ($ship->slots as $types) {
                array_push($typeIds, ...array_keys($types));
            }
            array_push($typeIds, ...array_keys($ship->cargo), ...array_keys($ship->container), ...array_keys($ship->loaded));
            foreach ($ship->bays as $types) {
                array_push($typeIds, ...array_keys($types));
            }
        }
        foreach ($compiled as $fit) {
            foreach ($fit->slots as $types) {
                array_push($typeIds, ...array_keys($types));
            }
            array_push($typeIds, ...array_keys($fit->cargo), ...array_keys($fit->container));
        }

        return array_values(array_unique(array_map('intval', $typeIds)));
    }

    /**
     * Type ids fitted as rigs on the ships or required as rigs by the fits.
     *
     * @param  list<\Goemktg\Seat\SeatCustomPlugin\Conformance\ShipSnapshot>  $ships
     * @param  list<CompiledFit>  $compiled
     * @return list<int>
     */
    public static function rigTypeIdsOf(array $ships, array $compiled): array
    {
        $typeIds = [];
        foreach ($ships as $ship) {
            array_push($typeIds, ...array_keys($ship->slots['rig'] ?? []));
        }
        foreach ($compiled as $fit) {
            array_push($typeIds, ...array_keys($fit->slots['rig'] ?? []));
        }

        return array_values(array_unique(array_map('intval', $typeIds)));
    }

    /**
     * Compiled fits are cached per fit version: editing a fit changes
     * updated_at and so the key.
     *
     * $scope keeps another kind of fit line (a user's own, with ids from another table) out of the
     * corporation fits' cache keys.
     *
     * @param  Collection<int, DoctrineFit>  $fits
     * @return list<CompiledFit>
     */
    public function compileAll(Collection $fits, string $scope = 'doctrine-fit'): array
    {
        $out = [];
        foreach ($fits->values() as $order => $fit) {
            // content hash, not updated_at: two saves in one second must not share a key;
            // the format version retires entries cached by older plugin releases
            $key = sprintf(
                'custom-plugin:%s:v%d:%d:%d:%s',
                $scope, self::COMPILED_FORMAT, $fit->id, $order,
                sha1(json_encode([$fit->doctrine, $fit->fit_name, $fit->ship_type_id, $fit->eft, $fit->bays, $fit->container], JSON_THROW_ON_ERROR)),
            );
            $out[] = Cache::remember($key, now()->addDay(), fn () => FitCompiler::compile(
                id: $fit->id,
                doctrine: $fit->doctrine,
                name: $fit->fit_name,
                shipTypeId: $fit->ship_type_id,
                order: $order,
                eft: $fit->eft,
                bays: $fit->bays ?? [],
                container: $fit->container ?? [],
                lookup: fn (array $names) => $this->sde->lookup($names),
            ));
        }

        return $out;
    }

    /**
     * @param  list<int>  $officeIds
     * @return array{0: list<array>, 1: ?string} rows and the newest asset update time
     */
    private function assetRows(int $corporationId, array $officeIds): array
    {
        $rows = [];
        $syncedAt = null;
        $parents = $officeIds;
        for ($depth = 0; $depth < self::ASSET_DEPTH && $parents !== []; $depth++) {
            $level = [];
            foreach (array_chunk($parents, 1000) as $chunk) {
                $found = DB::table('corporation_assets')
                    ->where('corporation_id', $corporationId)
                    ->whereIn('location_id', $chunk)
                    ->get(['item_id', 'type_id', 'quantity', 'location_id', 'location_flag', 'is_singleton', 'name', 'updated_at']);
                foreach ($found as $row) {
                    $level[] = [
                        'item_id' => (int) $row->item_id,
                        'type_id' => (int) $row->type_id,
                        'quantity' => (int) $row->quantity,
                        'location_id' => (int) $row->location_id,
                        'location_flag' => (string) $row->location_flag,
                        'is_singleton' => (bool) $row->is_singleton,
                        'name' => $row->name,
                    ];
                    if ($row->updated_at !== null && ($syncedAt === null || $row->updated_at > $syncedAt)) {
                        $syncedAt = (string) $row->updated_at;
                    }
                }
            }
            // only descend into hangar items at the office level
            if ($depth === 0) {
                $level = array_values(array_filter($level, static fn (array $r) => str_starts_with($r['location_flag'], 'CorpSAG')));
            }
            foreach ($level as $row) {
                $rows[] = $row;
            }
            // stacks (ore, ammo) cannot hold anything; only assembled ships and containers can
            $parents = array_column(array_filter($level, static fn (array $r) => $r['is_singleton']), 'item_id');
        }

        return [$rows, $syncedAt];
    }
}
