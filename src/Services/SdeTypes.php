<?php

declare(strict_types=1);

namespace Goemktg\Seat\SeatCustomPlugin\Services;

use Goemktg\Seat\SeatCustomPlugin\Conformance\RigTiers;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Item names and ship hulls from SeAT's SDE tables.
 */
class SdeTypes
{
    private const SHIP_CATEGORY = 6;

    /**
     * @param  list<string>  $names
     * @return array<string, array{id: int, name: string}> keyed by lower-cased name
     */
    public function lookup(array $names): array
    {
        $names = array_values(array_unique(array_filter(array_map('trim', $names), static fn ($n) => $n !== '')));
        if ($names === []) {
            return [];
        }

        $out = [];
        foreach (array_chunk($names, 500) as $chunk) {
            $rows = DB::table('invTypes')
                ->whereIn('typeName', $chunk)
                ->orderByDesc('published')
                ->orderBy('typeID')
                ->get(['typeID', 'typeName']);
            foreach ($rows as $row) {
                $key = mb_strtolower((string) $row->typeName);
                $out[$key] ??= ['id' => (int) $row->typeID, 'name' => (string) $row->typeName];
            }
        }

        return $out;
    }

    /**
     * @param  list<int>  $typeIds
     * @return array<int, string>
     */
    public function names(array $typeIds): array
    {
        $typeIds = array_values(array_unique(array_map('intval', $typeIds)));
        if ($typeIds === []) {
            return [];
        }

        return DB::table('invTypes')->whereIn('typeID', $typeIds)
            ->pluck('typeName', 'typeID')
            ->mapWithKeys(static fn ($name, $id) => [(int) $id => (string) $name])
            ->all();
    }

    /**
     * Tech level and family of the given rigs, for telling a Tech 1 rig from its Tech 2 version.
     *
     * @param  list<int>  $typeIds
     * @return array<int, array{family: string, tier: int}>
     */
    public function rigTiers(array $typeIds): array
    {
        $typeIds = array_values(array_unique(array_map('intval', $typeIds)));
        if ($typeIds === []) {
            return [];
        }

        $rows = [];
        foreach (array_chunk($typeIds, 500) as $chunk) {
            foreach (DB::table('invTypes')->whereIn('typeID', $chunk)->get(['typeID', 'typeName', 'groupID']) as $row) {
                $rows[] = ['typeId' => (int) $row->typeID, 'name' => (string) $row->typeName, 'groupId' => (int) $row->groupID];
            }
        }

        return RigTiers::fromRows($rows);
    }

    /**
     * @param  list<int>  $typeIds
     * @return array<int, true> the ids that are ship hulls
     */
    public function shipTypeIds(array $typeIds): array
    {
        $typeIds = array_values(array_unique(array_map('intval', $typeIds)));
        if ($typeIds === []) {
            return [];
        }

        return DB::table('invTypes')
            ->join('invGroups', 'invGroups.groupID', '=', 'invTypes.groupID')
            ->whereIn('invTypes.typeID', $typeIds)
            ->where('invGroups.categoryID', self::SHIP_CATEGORY)
            ->pluck('invTypes.typeID')
            ->mapWithKeys(static fn ($id) => [(int) $id => true])
            ->all();
    }

    /** Hull classes that count as capital ships for My Stock. */
    private const CAPITAL_GROUPS = ['Dreadnought', 'Lancer Dreadnought', 'Carrier', 'Supercarrier', 'Titan', 'Force Auxiliary', 'Capital Industrial Ship'];

    /**
     * Every ship hull type id, for sorting a whole account's assets without asking per item.
     *
     * @return array<int, true>
     */
    public function allShipTypeIds(): array
    {
        return Cache::remember('custom-plugin:sde:ship-type-ids:v1', now()->addDay(), static fn (): array => DB::table('invTypes')
            ->join('invGroups', 'invGroups.groupID', '=', 'invTypes.groupID')
            ->where('invGroups.categoryID', self::SHIP_CATEGORY)
            ->pluck('invTypes.typeID')
            ->mapWithKeys(static fn ($id) => [(int) $id => true])
            ->all());
    }

    /**
     * @return array<int, true>
     */
    public function capitalHullTypeIds(): array
    {
        return Cache::remember('custom-plugin:sde:capital-type-ids:v1', now()->addDay(), static fn (): array => DB::table('invTypes')
            ->join('invGroups', 'invGroups.groupID', '=', 'invTypes.groupID')
            ->where('invGroups.categoryID', self::SHIP_CATEGORY)
            ->whereIn('invGroups.groupName', self::CAPITAL_GROUPS)
            ->pluck('invTypes.typeID')
            ->mapWithKeys(static fn ($id) => [(int) $id => true])
            ->all());
    }
}
