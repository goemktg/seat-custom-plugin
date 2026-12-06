<?php

declare(strict_types=1);

namespace Goemktg\Seat\SeatCustomPlugin\Support\PersonalStock;

/**
 * Loose stock in one division of a corporation hangar, containers included.
 * Assembled ships are not stock (they are counted as ships, not as parts).
 */
final class CorpHangarStock
{
    private const DEPTH = 3;

    /**
     * @param  iterable<array>  $top  the division's assets, lying directly in the corporation office
     * @param  callable(int): bool  $isShip
     * @param  callable(list<int>): iterable<array>  $childrenOf  the assets inside the given items
     * @return array<int, int> type id => quantity
     */
    public static function read(iterable $top, callable $isShip, callable $childrenOf): array
    {
        $stock = [];
        $frontier = [];
        $take = static function (array $row) use (&$stock, &$frontier, $isShip): void {
            $typeId = (int) $row['type_id'];
            if (! (bool) $row['is_singleton']) {
                $stock[$typeId] = ($stock[$typeId] ?? 0) + max(1, (int) ($row['quantity'] ?? 1));
            } elseif (! $isShip($typeId)) {
                $frontier[(int) $row['item_id']] = true;
            }
        };
        foreach ($top as $row) {
            $take($row);
        }

        for ($depth = 0; $depth < self::DEPTH && $frontier !== []; $depth++) {
            $ids = array_keys($frontier);
            $frontier = [];
            foreach (array_chunk($ids, 1000) as $chunk) {
                foreach ($childrenOf($chunk) as $row) {
                    $take($row);
                }
            }
        }
        ksort($stock);

        return $stock;
    }
}
