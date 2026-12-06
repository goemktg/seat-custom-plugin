<?php

declare(strict_types=1);

namespace Goemktg\Seat\SeatCustomPlugin\Support\Fuel;

/**
 * Finds where an asset really lies: follows its container chain up to the place (station, structure,
 * system) and keeps the location flags passed on the way.
 */
final class FuelAssetWalk
{
    private const MAX_HOPS = 12;

    /**
     * @param  list<array>  $rows  assets: item_id, type_id, quantity, location_id, location_flag
     * @param  callable(list<int>): iterable<array>  $itemsById  the assets with the given item ids
     * @return list<array{typeId: int, quantity: int, root: int, flags: list<string>}>
     */
    public static function resolve(array $rows, callable $itemsById): array
    {
        $known = [];
        $cursor = [];
        foreach ($rows as $i => $row) {
            $cursor[$i] = ['loc' => (int) $row['location_id'], 'flags' => [(string) $row['location_flag']], 'done' => false];
        }
        for ($hop = 0; $hop < self::MAX_HOPS; $hop++) {
            $want = [];
            foreach ($cursor as $c) {
                if (! $c['done'] && ! array_key_exists($c['loc'], $known)) {
                    $want[$c['loc']] = true;
                }
            }
            $any = false;
            foreach ($cursor as $c) {
                $any = $any || ! $c['done'];
            }
            if (! $any) {
                break;
            }
            foreach (array_chunk(array_keys($want), 1000) as $chunk) {
                foreach ($chunk as $id) {
                    $known[$id] = null;   // asked once; an id nobody answers is a place, not an item
                }
                foreach ($itemsById($chunk) as $p) {
                    $known[(int) $p['item_id']] = $p;
                }
            }
            $parents = $known;
            foreach ($cursor as $i => $c) {
                if ($c['done']) {
                    continue;
                }
                $parent = $parents[$c['loc']] ?? null;
                if ($parent === null) {
                    $cursor[$i]['done'] = true;
                } else {
                    $cursor[$i]['loc'] = (int) $parent['location_id'];
                    $cursor[$i]['flags'][] = (string) $parent['location_flag'];
                }
            }
        }
        $out = [];
        foreach ($rows as $i => $row) {
            $out[] = ['typeId' => (int) $row['type_id'], 'quantity' => max(1, (int) ($row['quantity'] ?? 1)),
                'root' => $cursor[$i]['loc'], 'flags' => $cursor[$i]['flags']];
        }

        return $out;
    }

    /**
     * Sums fuel blocks and magmatic gas of resolved assets that pass the filter.
     *
     * @param  list<array{typeId: int, quantity: int, root: int, flags: list<string>}>  $resolved
     * @param  callable(array): bool  $keep
     * @return array{blocks: int, gas: int}
     */
    public static function tally(array $resolved, callable $keep): array
    {
        $out = ['blocks' => 0, 'gas' => 0];
        foreach ($resolved as $a) {
            if (! $keep($a)) {
                continue;
            }
            if (in_array($a['typeId'], FuelRules::FUEL_BLOCK_TYPE_IDS, true)) {
                $out['blocks'] += $a['quantity'];
            } elseif ($a['typeId'] === FuelRules::MAGMATIC_GAS_TYPE_ID) {
                $out['gas'] += $a['quantity'];
            }
        }

        return $out;
    }
}
