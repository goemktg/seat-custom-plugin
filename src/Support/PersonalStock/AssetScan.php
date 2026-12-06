<?php

declare(strict_types=1);

namespace Goemktg\Seat\SeatCustomPlugin\Support\PersonalStock;

use Goemktg\Seat\SeatCustomPlugin\Conformance\ShipTreeBuilder;

/**
 * Reads the personal hangars of an account's characters.
 *
 * What counts (one place for the rule, shared with Hangar Check through ShipTreeBuilder):
 *  - ships: assembled ships lying in a personal hangar (flag Hangar), counted by what they carry;
 *  - loose stock: items in a personal hangar and in the containers there, ship cargo not included;
 *    a packaged ship is an item like any other;
 *  - capital hulls: every capital hull lying directly at a place (a station, a structure or in space),
 *    assembled or packaged, whatever its flag.
 *
 * Asset rows are arrays: item_id, type_id, quantity, location_id, location_type, location_flag,
 * is_singleton, name, character_id.
 */
final class AssetScan
{
    /** Item id the scanned ships hang under for ShipTreeBuilder. */
    public const VIRTUAL_OFFICE = -1;

    /** ship -> module or bay item -> container -> contents */
    private const SHIP_DEPTH = 3;

    /** hangar container -> contents -> container in it -> contents */
    private const CONTAINER_DEPTH = 3;

    /**
     * @param  iterable<array>  $roots  assets lying at a place, not inside another item
     * @param  array<int, int>  $locationSystem  station or structure id => system id
     * @param  callable(int): bool  $isShip  whether a type id is a ship hull
     * @param  callable(int): bool  $isCapital  whether a type id is a capital hull
     * @param  callable(list<int>): iterable<array>  $childrenOf  the assets inside the given items
     * @param  (callable(list<int>): array<int, true>)|null  $chargesOf  which of the type ids are charges (see ShipTreeBuilder)
     */
    public static function scan(iterable $roots, array $locationSystem, callable $isShip, callable $isCapital, callable $childrenOf, ?callable $chargesOf = null): AssetScanResult
    {
        $ships = [];
        $containers = [];
        $stock = [];
        $capitals = [];
        $capitalItems = [];
        $hangarSystems = [];
        $unknown = 0;

        foreach ($roots as $row) {
            $typeId = (int) $row['type_id'];
            $locationId = (int) $row['location_id'];
            $systemId = self::systemOf($row, $locationSystem);
            $qty = max(1, (int) ($row['quantity'] ?? 1));
            $singleton = (bool) $row['is_singleton'];

            if ($isCapital($typeId)) {
                $key = $typeId . ':' . $locationId;
                $capitals[$key] ??= ['typeId' => $typeId, 'locationId' => $locationId, 'systemId' => $systemId, 'assembled' => 0, 'packaged' => 0];
                $capitals[$key][$singleton ? 'assembled' : 'packaged'] += $singleton ? 1 : $qty;
                // a packaged hull has no name in the asset data; a stack of packaged ones is one row with its quantity
                $capitalItems[] = [
                    'itemId' => (int) $row['item_id'], 'typeId' => $typeId, 'locationId' => $locationId, 'systemId' => $systemId,
                    'characterId' => (int) $row['character_id'], 'name' => $singleton && (string) ($row['name'] ?? '') !== '' ? (string) $row['name'] : null,
                    'assembled' => $singleton, 'quantity' => $singleton ? 1 : $qty,
                ];
            }
            if ((string) $row['location_flag'] !== 'Hangar') {
                continue;
            }

            if ($systemId === null) {
                $unknown++;
            } else {
                $hangarSystems[$systemId] = ($hangarSystems[$systemId] ?? 0) + 1;
            }
            $place = ['characterId' => (int) $row['character_id'], 'systemId' => $systemId, 'locationId' => $locationId];
            if (! $singleton) {
                self::addStock($stock, $place, $typeId, $qty);
            } elseif ($isShip($typeId)) {
                $ships[(int) $row['item_id']] = $row + ['place' => $place];
            } else {
                $containers[(int) $row['item_id']] = $place;
            }
        }

        self::scanContainers($containers, $stock, $isShip, $childrenOf);
        [$snapshots, $places] = self::scanShips($ships, $childrenOf, $chargesOf);

        $capitals = array_values($capitals);
        usort($capitals, static fn (array $a, array $b): int => ($a['typeId'] <=> $b['typeId']) ?: $a['locationId'] <=> $b['locationId']);

        return new AssetScanResult($snapshots, $places, $stock, $capitals, $hangarSystems, $unknown, $capitalItems);
    }

    /**
     * @param  array<int, array{characterId: int, systemId: ?int, locationId: int}>  $containers
     */
    private static function scanContainers(array $containers, array &$stock, callable $isShip, callable $childrenOf): void
    {
        $frontier = $containers;
        for ($depth = 0; $depth < self::CONTAINER_DEPTH && $frontier !== []; $depth++) {
            $next = [];
            foreach (self::chunked($childrenOf, array_keys($frontier)) as $child) {
                $place = $frontier[(int) $child['location_id']] ?? null;
                if ($place === null) {
                    continue;
                }
                $typeId = (int) $child['type_id'];
                if (! (bool) $child['is_singleton']) {
                    self::addStock($stock, $place, $typeId, max(1, (int) ($child['quantity'] ?? 1)));
                } elseif (! $isShip($typeId)) {
                    $next[(int) $child['item_id']] = $place;
                }
            }
            $frontier = $next;
        }
    }

    /**
     * @param  array<int, array> $ships  by item id, each with its 'place'
     * @return array{0: list<\Goemktg\Seat\SeatCustomPlugin\Conformance\ShipSnapshot>, 1: array<int, array{characterId: int, systemId: ?int, locationId: int}>}
     */
    private static function scanShips(array $ships, callable $childrenOf, ?callable $chargesOf = null): array
    {
        if ($ships === []) {
            return [[], []];
        }
        $rows = [];
        $places = [];
        foreach ($ships as $itemId => $ship) {
            $places[$itemId] = $ship['place'];
            // hung under one virtual office so the corporation hangar rule reads it unchanged
            $rows[] = [
                'item_id' => $itemId, 'type_id' => (int) $ship['type_id'], 'quantity' => 1,
                'location_id' => self::VIRTUAL_OFFICE, 'location_flag' => 'CorpSAG1', 'is_singleton' => true,
                'name' => $ship['name'] ?? null,
            ];
        }

        $frontier = array_keys($ships);
        for ($depth = 0; $depth < self::SHIP_DEPTH && $frontier !== []; $depth++) {
            $next = [];
            foreach (self::chunked($childrenOf, $frontier) as $child) {
                $rows[] = [
                    'item_id' => (int) $child['item_id'], 'type_id' => (int) $child['type_id'],
                    'quantity' => (int) ($child['quantity'] ?? 1), 'location_id' => (int) $child['location_id'],
                    'location_flag' => (string) $child['location_flag'], 'is_singleton' => (bool) $child['is_singleton'],
                    'name' => $child['name'] ?? null,
                ];
                // stacks (ore, ammo) cannot hold anything; only assembled items can
                if ((bool) $child['is_singleton']) {
                    $next[] = (int) $child['item_id'];
                }
            }
            $frontier = $next;
        }

        return [ShipTreeBuilder::fromOfficeAssets(self::VIRTUAL_OFFICE, $rows, $chargesOf), $places];
    }

    /**
     * @param  list<int>  $ids
     * @return \Generator<array>
     */
    private static function chunked(callable $childrenOf, array $ids): \Generator
    {
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach ($childrenOf($chunk) as $row) {
                yield $row;
            }
        }
    }

    /**
     * @param  array<int, array<int, array<int, int>>>  $stock
     * @param  array{characterId: int, systemId: ?int, locationId: int}  $place
     */
    private static function addStock(array &$stock, array $place, int $typeId, int $qty): void
    {
        if ($typeId > 0) {
            $stock[$place['characterId']][$place['systemId'] ?? 0][$typeId] = ($stock[$place['characterId']][$place['systemId'] ?? 0][$typeId] ?? 0) + $qty;
        }
    }

    /**
     * @param  array<int, int>  $locationSystem
     */
    private static function systemOf(array $row, array $locationSystem): ?int
    {
        $locationId = (int) $row['location_id'];
        if ((string) ($row['location_type'] ?? '') === 'solar_system') {
            return $locationId;
        }

        return isset($locationSystem[$locationId]) ? (int) $locationSystem[$locationId] : null;
    }
}
