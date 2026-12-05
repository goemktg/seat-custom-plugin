<?php

namespace Goemktg\Seat\SeatCustomPlugin\Models;

use Illuminate\Support\Facades\DB;

/**
 * A user's My Stock settings: the systems counted, the current-system option and one corporation hangar division.
 * Plain reads and writes on two small tables, kept here so the controller stays short.
 */
final class PersonalStockSettings
{
    public const SETTINGS = 'custom_plugin_personal_stock_settings';

    public const SYSTEMS = 'custom_plugin_personal_stock_systems';

    /**
     * @return array{includeCurrent: bool, corporationId: ?int, locationId: ?int, division: ?int, systems: list<int>}
     */
    public static function for(int $userId): array
    {
        $row = DB::table(self::SETTINGS)->where('user_id', $userId)->first();

        return [
            'includeCurrent' => $row === null ? true : (bool) $row->include_current_system,
            'corporationId' => $row?->corp_hangar_corporation_id === null ? null : (int) $row->corp_hangar_corporation_id,
            'locationId' => $row?->corp_hangar_location_id === null ? null : (int) $row->corp_hangar_location_id,
            'division' => $row?->corp_hangar_division === null ? null : (int) $row->corp_hangar_division,
            'systems' => DB::table(self::SYSTEMS)->where('user_id', $userId)->orderBy('system_id')->pluck('system_id')
                ->map(static fn ($id): int => (int) $id)->all(),
        ];
    }

    public static function save(int $userId, bool $includeCurrent, ?int $corporationId, ?int $locationId, ?int $division): void
    {
        $now = now();
        DB::table(self::SETTINGS)->upsert([[
            'user_id' => $userId, 'include_current_system' => $includeCurrent,
            'corp_hangar_corporation_id' => $corporationId, 'corp_hangar_location_id' => $locationId, 'corp_hangar_division' => $division,
            'created_at' => $now, 'updated_at' => $now,
        ]], ['user_id'], ['include_current_system', 'corp_hangar_corporation_id', 'corp_hangar_location_id', 'corp_hangar_division', 'updated_at']);
    }

    public static function addSystem(int $userId, int $systemId): void
    {
        DB::table(self::SYSTEMS)->insertOrIgnore(['user_id' => $userId, 'system_id' => $systemId]);
    }

    public static function removeSystem(int $userId, int $systemId): void
    {
        DB::table(self::SYSTEMS)->where('user_id', $userId)->where('system_id', $systemId)->delete();
    }
}
