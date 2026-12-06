<?php

declare(strict_types=1);

namespace Goemktg\Seat\SeatCustomPlugin\Support\PersonalStock;

use Goemktg\Seat\SeatCustomPlugin\Conformance\ShipSnapshot;

/**
 * What the characters of one account hold in their hangars, before any system is chosen.
 */
final class AssetScanResult
{
    /**
     * @param  list<ShipSnapshot>  $ships  assembled ships in personal hangars, counted with the shared rule
     * @param  array<int, array{characterId: int, systemId: ?int, locationId: int}>  $shipPlaces  by ship item id
     * @param  array<int, array<int, array<int, int>>>  $stock  character id => system id (0 = unknown) => type id => quantity
     * @param  array<int, array{typeId: int, locationId: int, systemId: ?int, assembled: int, packaged: int}>  $capitals  one row per hull type and place
     * @param  array<int, int>  $hangarSystems  system id => hangar items there
     * @param  list<array{itemId: int, typeId: int, locationId: int, systemId: ?int, characterId: int, name: ?string, assembled: bool, quantity: int}>  $capitalItems  one row per capital hull (or stack of packaged ones)
     */
    public function __construct(
        public readonly array $ships,
        public readonly array $shipPlaces,
        public readonly array $stock,
        public readonly array $capitals,
        public readonly array $hangarSystems,
        public readonly int $unknownPlaceItems,
        public readonly array $capitalItems = [],
    ) {
    }
}
