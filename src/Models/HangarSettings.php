<?php

namespace Goemktg\Seat\SeatCustomPlugin\Models;

use Goemktg\Seat\SeatCustomPlugin\Conformance\ShipOrder;
use Illuminate\Support\Facades\DB;

/**
 * Hangar Check's per-corporation choice of how ships in a hangar division are numbered.
 * No row means the default order.
 */
final class HangarSettings
{
    public const TABLE = 'custom_plugin_hangar_settings';

    public static function order(int $corporationId): string
    {
        return ShipOrder::normalize(DB::table(self::TABLE)->where('corporation_id', $corporationId)->value('ship_order'));
    }

    public static function saveOrder(int $corporationId, string $order, ?int $userId): void
    {
        $now = now();
        DB::table(self::TABLE)->upsert([[
            'corporation_id' => $corporationId, 'ship_order' => ShipOrder::normalize($order),
            'updated_by' => $userId, 'created_at' => $now, 'updated_at' => $now,
        ]], ['corporation_id'], ['ship_order', 'updated_by', 'updated_at']);
    }
}
