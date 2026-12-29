<?php

declare(strict_types=1);

namespace Goemktg\Seat\SeatCustomPlugin\Services;

use Illuminate\Support\Facades\DB;

/**
 * Stations and structures where a corporation has an office, with names.
 */
class Locations
{
    /**
     * @return array<int, string> location id => display name
     */
    public function officeLocations(int $corporationId): array
    {
        $ids = DB::table('corporation_assets')
            ->where('corporation_id', $corporationId)
            ->where('location_flag', 'OfficeFolder')
            ->distinct()
            ->pluck('location_id')
            ->map(static fn ($id) => (int) $id)
            ->all();

        return $this->names($ids);
    }

    /**
     * @param  list<int>  $locationIds
     * @return array<int, string>
     */
    public function names(array $locationIds): array
    {
        if ($locationIds === []) {
            return [];
        }
        $names = $this->known($locationIds);

        $out = [];
        foreach ($locationIds as $id) {
            $out[$id] = (string) ($names[$id] ?? ('Location #' . $id));
        }
        asort($out, SORT_NATURAL | SORT_FLAG_CASE);

        return $out;
    }

    /**
     * The names of those ids that are a station or structure SeAT knows; the others are left out.
     *
     * @param  list<int>  $locationIds
     * @return array<int, string> location id => name
     */
    public function known(array $locationIds): array
    {
        $out = [];
        foreach (array_chunk($locationIds, 1000) as $chunk) {
            $out += DB::table('universe_stations')->whereIn('station_id', $chunk)->pluck('name', 'station_id')->all()
                + DB::table('universe_structures')->whereIn('structure_id', $chunk)->pluck('name', 'structure_id')->all()
                // NPC stations are also in the SDE even before SeAT resolves them from ESI
                + DB::table('staStations')->whereIn('stationID', $chunk)->pluck('stationName', 'stationID')->all();
        }

        return $out;
    }

    /**
     * The solar system of each station or structure, where it is known. A structure SeAT could not
     * read (no docking access) has no row, so it is absent from the result.
     *
     * @param  list<int>  $locationIds
     * @return array<int, int> location id => system id
     */
    public function systemsOf(array $locationIds): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($locationIds)), 1000) as $chunk) {
            $out += DB::table('universe_stations')->whereIn('station_id', $chunk)->pluck('system_id', 'station_id')
                ->map(static fn ($id): int => (int) $id)->all();
            $out += DB::table('universe_structures')->whereIn('structure_id', $chunk)->pluck('solar_system_id', 'structure_id')
                ->map(static fn ($id): int => (int) $id)->all();
            $out += DB::table('staStations')->whereIn('stationID', $chunk)->pluck('solarSystemID', 'stationID')
                ->map(static fn ($id): int => (int) $id)->all();
        }

        return array_filter($out, static fn (int $id): bool => $id > 0);
    }

    /**
     * @param  list<int>  $systemIds
     * @return array<int, string> system id => name
     */
    public function systemNames(array $systemIds): array
    {
        if ($systemIds === []) {
            return [];
        }
        $names = DB::table('solar_systems')->whereIn('system_id', array_values(array_unique($systemIds)))
            ->pluck('name', 'system_id')->all();
        $out = [];
        foreach ($systemIds as $id) {
            $out[(int) $id] = (string) ($names[$id] ?? ('System #' . $id));
        }

        return $out;
    }

    /**
     * A system by its exact name (upper and lower case ignored), or null.
     *
     * @return array{id: int, name: string}|null
     */
    public function systemByName(string $name): ?array
    {
        $row = DB::table('solar_systems')->whereRaw('LOWER(`name`) = ?', [mb_strtolower(trim($name))])->first(['system_id', 'name']);

        return $row === null ? null : ['id' => (int) $row->system_id, 'name' => (string) $row->name];
    }
}
