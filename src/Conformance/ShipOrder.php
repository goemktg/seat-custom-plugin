<?php

declare(strict_types=1);

namespace Goemktg\Seat\SeatCustomPlugin\Conformance;

/**
 * How ships of one hangar division are put in order to number them: what the corporation's players see in the
 * in-game hangar list. The game does not tell the order (assets carry no position), so it is a setting.
 */
final class ShipOrder
{
    /** hull type name, then ship name (unnamed first), then item id; the in-game "Sort by type" */
    public const TYPE = 'type';

    /** ship name (unnamed first), then item id */
    public const NAME = 'name';

    public const ITEM_ID = 'item_id';

    public const DEFAULT = self::TYPE;

    public const ALL = [self::TYPE, self::NAME, self::ITEM_ID];

    /** An unknown or missing value falls back to the default. */
    public static function normalize(mixed $order): string
    {
        return is_string($order) && in_array($order, self::ALL, true) ? $order : self::DEFAULT;
    }

    /** Short words for the page's one-line basis note. */
    public static function label(string $order): string
    {
        return match (self::normalize($order)) {
            self::NAME => 'ship name',
            self::ITEM_ID => 'item id',
            default => 'type',
        };
    }

    /**
     * @param  array<int, string>  $hullNames  type id => hull type name
     */
    public static function compare(ShipSnapshot $a, ShipSnapshot $b, string $order, array $hullNames): int
    {
        $order = self::normalize($order);
        // strcmp, not <=>: PHP compares two numeric strings as numbers, which is not a total order
        $byName = strcmp(mb_strtolower(trim((string) $a->name)), mb_strtolower(trim((string) $b->name)));
        $byId = $a->itemId <=> $b->itemId;

        return match ($order) {
            self::ITEM_ID => $byId,
            self::NAME => $byName ?: $byId,
            default => strcmp(mb_strtolower($hullNames[$a->typeId] ?? ''), mb_strtolower($hullNames[$b->typeId] ?? ''))
                ?: ($a->typeId <=> $b->typeId) ?: $byName ?: $byId,
        };
    }
}
