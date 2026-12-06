<?php

declare(strict_types=1);

namespace Goemktg\Seat\SeatCustomPlugin\Support\PersonalStock;

use Goemktg\Seat\SeatCustomPlugin\Conformance\CompiledFit;
use Goemktg\Seat\SeatCustomPlugin\Conformance\HangarReport;

/**
 * What still has to be acquired: the items the target fits call for, minus loose stock.
 */
final class Shortfall
{
    /**
     * Everything one ship of the fit needs: the hull, fitted modules, cargo, container contents and bays.
     *
     * @return array<int, int> type id => quantity
     */
    public static function itemsOf(CompiledFit $fit): array
    {
        $items = [];
        $add = static function (int $typeId, int $qty) use (&$items): void {
            $items[$typeId] = ($items[$typeId] ?? 0) + $qty;
        };
        $add($fit->shipTypeId, 1);
        foreach ($fit->slots as $types) {
            foreach ($types as $typeId => $qty) {
                $add((int) $typeId, (int) $qty);
            }
        }
        foreach ([$fit->cargo, $fit->container, ...array_values($fit->bays)] as $types) {
            foreach ($types as $typeId => $qty) {
                $add((int) $typeId, (int) $qty);
            }
        }

        return $items;
    }

    /**
     * Items needed: whole ships for the missing count, plus what the ships to fix still lack.
     * Ships of fits listed in $skip (name conflicts) never reach this.
     *
     * @param  list<array{missing: int, fit: CompiledFit}>  $fitRows  from HangarReport
     * @param  iterable<array{match: \Goemktg\Seat\SeatCustomPlugin\Conformance\MatchResult}>  $problems
     * @return array<int, int>
     */
    public static function needed(array $fitRows, iterable $problems): array
    {
        $need = HangarReport::totals($problems)['add'];
        foreach ($fitRows as $row) {
            if ($row['missing'] <= 0) {
                continue;
            }
            foreach (self::itemsOf($row['fit']) as $typeId => $qty) {
                $need[$typeId] = ($need[$typeId] ?? 0) + $qty * $row['missing'];
            }
        }

        return $need;
    }

    /**
     * What each fit needs before any stock is taken off (the stock is shared by all fits, so a fit's own
     * "short" would be a guess): the parts its assembled ships still lack plus the whole fit for each missing ship.
     *
     * @param  list<array{fitId: int, name: string, missing: int, fit: CompiledFit}>  $fitRows  from HangarReport
     * @param  iterable<array{match: \Goemktg\Seat\SeatCustomPlugin\Conformance\MatchResult}>  $problems
     * @return list<array{fitId: int, name: string, items: int, ships: int}>  fits that need something, in fit order
     */
    public static function needByFit(array $fitRows, iterable $problems): array
    {
        $lacking = [];
        foreach ($problems as $problem) {
            $id = $problem['match']->fit->id;
            $lacking[$id] = ($lacking[$id] ?? 0) + $problem['match']->itemsToAdd();
        }
        $out = [];
        foreach ($fitRows as $row) {
            $missing = max(0, $row['missing']);
            $items = ($lacking[$row['fitId']] ?? 0) + ($missing > 0 ? $missing * array_sum(self::itemsOf($row['fit'])) : 0);
            if ($items > 0) {
                $out[] = ['fitId' => $row['fitId'], 'name' => $row['name'], 'items' => $items, 'ships' => $missing];
            }
        }

        return $out;
    }

    /**
     * Needed minus what is in stock, only what is still short, most short first.
     *
     * @param  array<int, int>  $need
     * @param  array<int, int>  $stock
     * @return array<int, int>
     */
    public static function toGet(array $need, array $stock): array
    {
        $short = [];
        foreach ($need as $typeId => $qty) {
            $left = $qty - ($stock[$typeId] ?? 0);
            if ($left > 0) {
                $short[(int) $typeId] = $left;
            }
        }
        // stable for equal quantities: by type id
        uksort($short, static fn (int $a, int $b): int => ($short[$b] <=> $short[$a]) ?: $a <=> $b);

        return $short;
    }

    /**
     * One "Name quantity" line per item, the form a market multibuy window reads.
     *
     * @param  array<int, int>  $toGet
     * @param  array<int, string>  $names
     */
    public static function copyText(array $toGet, array $names): string
    {
        $lines = [];
        foreach ($toGet as $typeId => $qty) {
            $lines[] = ($names[$typeId] ?? ('Type #' . $typeId)) . ' ' . $qty;
        }

        return implode("\n", $lines);
    }

    /** Sum several stock maps into one. @param list<array<int, int>> $maps @return array<int, int> */
    public static function merge(array $maps): array
    {
        $out = [];
        foreach ($maps as $map) {
            foreach ($map as $typeId => $qty) {
                $out[(int) $typeId] = ($out[(int) $typeId] ?? 0) + $qty;
            }
        }

        return $out;
    }
}
