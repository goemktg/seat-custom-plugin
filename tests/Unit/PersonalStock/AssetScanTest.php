<?php

declare(strict_types=1);

namespace Goemktg\Seat\SeatCustomPlugin\Tests\Unit\PersonalStock;

use Goemktg\Seat\SeatCustomPlugin\Support\PersonalStock\AssetScan;
use Goemktg\Seat\SeatCustomPlugin\Support\PersonalStock\AssetScanResult;
use PHPUnit\Framework\TestCase;

/** Which assets of an account's characters count, and where. */
final class AssetScanTest extends TestCase
{
    private const SHIP = 100;
    private const CAPITAL = 200;
    private const MODULE = 300;
    private const AMMO = 301;
    private const CONTAINER = 400;
    private const SUBSYSTEM = 500;

    private const STATION = 60003760;
    private const STRUCTURE = 1000000000001;
    private const JITA = 30000142;
    private const NISUWA = 30000144;

    /** @var list<array> */
    private array $assets = [];

    private function put(int $item, int $type, int $location, string $flag, bool $singleton = false, int $qty = 1, int $char = 1, string $locType = 'station', ?string $name = null): void
    {
        $this->assets[] = ['item_id' => $item, 'type_id' => $type, 'quantity' => $qty, 'location_id' => $location, 'location_type' => $locType,
            'location_flag' => $flag, 'is_singleton' => $singleton, 'name' => $name, 'character_id' => $char];
    }

    private function scan(): AssetScanResult
    {
        $roots = array_filter($this->assets, static fn (array $r): bool => $r['location_type'] !== 'item');
        $children = function (array $ids): array {
            return array_values(array_filter($this->assets, static fn (array $r): bool => $r['location_type'] === 'item' && in_array($r['location_id'], $ids, true)));
        };

        return AssetScan::scan(
            $roots,
            [self::STATION => self::JITA, self::STRUCTURE => self::NISUWA],
            static fn (int $t): bool => in_array($t, [self::SHIP, self::CAPITAL], true),
            static fn (int $t): bool => $t === self::CAPITAL,
            $children,
        );
    }

    public function test_an_assembled_ship_in_a_hangar_is_counted_with_what_it_carries(): void
    {
        $this->put(1, self::SHIP, self::STATION, 'Hangar', true, 1, 7, 'station', 'Leshak A');
        $this->put(2, self::MODULE, 1, 'HiSlot0', true, 1, 7, 'item');
        $this->put(3, self::AMMO, 1, 'Cargo', false, 500, 7, 'item');

        $result = $this->scan();

        self::assertCount(1, $result->ships);
        $ship = $result->ships[0];
        self::assertSame(1, $ship->itemId);
        self::assertSame('Leshak A', $ship->name);
        self::assertSame([self::MODULE => 1], $ship->slots['high']);
        self::assertSame([self::AMMO => 500], $ship->cargo);
        self::assertSame(['characterId' => 7, 'systemId' => self::JITA, 'locationId' => self::STATION], $result->shipPlaces[1]);
    }

    public function test_the_shared_rule_counts_the_subsystem_bay_and_launch_tubes(): void
    {
        $this->put(1, self::SHIP, self::STATION, 'Hangar', true);
        $this->put(2, self::SUBSYSTEM, 1, 'SubSystemBay', false, 3, 1, 'item');
        $this->put(3, 600, 1, 'FighterTube0', true, 1, 1, 'item');

        $ship = $this->scan()->ships[0];

        self::assertSame(3, $ship->cargo[self::SUBSYSTEM]);
        self::assertSame(1, $ship->bays['FighterBay'][600]);
    }

    public function test_a_ship_that_is_not_in_a_personal_hangar_is_not_counted(): void
    {
        $this->put(1, self::SHIP, self::STATION, 'ActiveShip', true);
        $this->put(2, self::SHIP, self::JITA, 'Unlocked', true, 1, 1, 'solar_system');
        $this->put(3, self::SHIP, self::STATION, 'Deliveries', true);

        self::assertSame([], $this->scan()->ships);
    }

    public function test_a_packaged_ship_is_loose_stock_not_a_ship(): void
    {
        $this->put(1, self::SHIP, self::STATION, 'Hangar', false, 4, 7);

        $result = $this->scan();

        self::assertSame([], $result->ships);
        self::assertSame([7 => [self::JITA => [self::SHIP => 4]]], $result->stock);
    }

    public function test_loose_items_and_container_contents_are_stock_but_ship_cargo_is_not(): void
    {
        $this->put(1, self::MODULE, self::STATION, 'Hangar', false, 10);
        $this->put(2, self::CONTAINER, self::STATION, 'Hangar', true);
        $this->put(3, self::MODULE, 2, 'Unlocked', false, 5, 1, 'item');
        $this->put(4, self::CONTAINER, 2, 'Unlocked', true, 1, 1, 'item');
        $this->put(5, self::AMMO, 4, 'Unlocked', false, 7, 1, 'item');
        $this->put(6, self::SHIP, self::STATION, 'Hangar', true);
        $this->put(7, self::MODULE, 6, 'Cargo', false, 99, 1, 'item');
        $this->put(8, self::CONTAINER, 6, 'Cargo', true, 1, 1, 'item');
        $this->put(9, self::AMMO, 8, 'Unlocked', false, 50, 1, 'item');

        $stock = $this->scan()->stock[1][self::JITA];

        self::assertSame(15, $stock[self::MODULE], 'loose 10 plus 5 in the container, not the 99 in the ship cargo');
        self::assertSame(7, $stock[self::AMMO], 'a container inside a container is read, a container in a ship is not');
        self::assertArrayNotHasKey(self::CONTAINER, $stock, 'the container itself is not stock');
    }

    public function test_stock_is_kept_per_character_and_system(): void
    {
        $this->put(1, self::MODULE, self::STATION, 'Hangar', false, 3, 1);
        $this->put(2, self::MODULE, self::STATION, 'Hangar', false, 4, 2);
        $this->put(3, self::MODULE, self::STRUCTURE, 'Hangar', false, 5, 2, 'other');

        $stock = $this->scan()->stock;

        self::assertSame([1 => [self::JITA => [self::MODULE => 3]], 2 => [self::JITA => [self::MODULE => 4], self::NISUWA => [self::MODULE => 5]]], $stock);
    }

    public function test_a_place_with_no_known_system_is_kept_apart_and_counted(): void
    {
        $this->put(1, self::MODULE, 60000999, 'Hangar', false, 3);
        $this->put(2, self::SHIP, 60000999, 'Hangar', true);

        $result = $this->scan();

        self::assertSame([1 => [0 => [self::MODULE => 3]]], $result->stock);
        self::assertNull($result->shipPlaces[2]['systemId']);
        self::assertSame(2, $result->unknownPlaceItems);
        self::assertSame([], $result->hangarSystems);
    }

    public function test_hangar_systems_list_where_the_hangars_are(): void
    {
        $this->put(1, self::MODULE, self::STATION, 'Hangar');
        $this->put(2, self::MODULE, self::STATION, 'Hangar');
        $this->put(3, self::MODULE, self::STRUCTURE, 'Hangar', false, 1, 1, 'other');

        self::assertSame([self::JITA => 2, self::NISUWA => 1], $this->scan()->hangarSystems);
    }

    public function test_each_capital_hull_is_listed_with_its_character_and_ship_name(): void
    {
        $this->put(1, self::CAPITAL, self::STATION, 'Hangar', true, 1, 7, 'station', 'Doom 1');
        $this->put(2, self::CAPITAL, self::STATION, 'Hangar', false, 2, 8);
        $this->put(3, self::CAPITAL, self::STRUCTURE, 'Hangar', true, 1, 8, 'other', '');

        $items = $this->scan()->capitalItems;

        self::assertCount(3, $items);
        self::assertSame([1, self::CAPITAL, 7, 'Doom 1', true, 1], [$items[0]['itemId'], $items[0]['typeId'], $items[0]['characterId'], $items[0]['name'], $items[0]['assembled'], $items[0]['quantity']]);
        self::assertSame([8, null, false, 2], [$items[1]['characterId'], $items[1]['name'], $items[1]['assembled'], $items[1]['quantity']], 'a packaged stack is one row, nameless');
        self::assertNull($items[2]['name'], 'an empty name is no name');
    }

    public function test_capital_hulls_are_counted_per_place_assembled_and_packaged(): void
    {
        $this->put(1, self::CAPITAL, self::STATION, 'Hangar', true);
        $this->put(2, self::CAPITAL, self::STATION, 'Hangar', false, 2);
        $this->put(3, self::CAPITAL, self::STRUCTURE, 'Hangar', true, 1, 1, 'other');
        // a hull in space, not in a hangar: still a hull the account has
        $this->put(4, self::CAPITAL, self::NISUWA, 'Unlocked', true, 1, 1, 'solar_system');

        $capitals = $this->scan()->capitals;

        self::assertSame([
            ['typeId' => self::CAPITAL, 'locationId' => self::NISUWA, 'systemId' => self::NISUWA, 'assembled' => 1, 'packaged' => 0],
            ['typeId' => self::CAPITAL, 'locationId' => self::STATION, 'systemId' => self::JITA, 'assembled' => 1, 'packaged' => 2],
            ['typeId' => self::CAPITAL, 'locationId' => self::STRUCTURE, 'systemId' => self::NISUWA, 'assembled' => 1, 'packaged' => 0],
        ], $capitals);
    }

    public function test_a_hull_inside_another_ship_is_not_a_capital_row(): void
    {
        $this->put(1, self::CAPITAL, self::STATION, 'Hangar', true);
        $this->put(2, self::CAPITAL, 1, 'ShipHangar', true, 1, 1, 'item');

        $result = $this->scan();

        self::assertSame(1, $result->capitals[0]['assembled']);
    }

    public function test_a_ship_in_space_at_a_system_has_that_system(): void
    {
        $this->put(1, self::SHIP, self::NISUWA, 'Hangar', true, 1, 1, 'solar_system');

        self::assertSame(self::NISUWA, $this->scan()->shipPlaces[1]['systemId']);
    }

    public function test_nothing_in_nothing_out(): void
    {
        $result = $this->scan();

        self::assertSame([], $result->ships);
        self::assertSame([], $result->stock);
        self::assertSame([], $result->capitals);
    }
}
