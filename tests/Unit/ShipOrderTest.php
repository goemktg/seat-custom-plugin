<?php

declare(strict_types=1);

namespace Goemktg\Seat\SeatCustomPlugin\Tests\Unit;

use Goemktg\Seat\SeatCustomPlugin\Conformance\ShipOrder;
use Goemktg\Seat\SeatCustomPlugin\Conformance\ShipSnapshot;
use PHPUnit\Framework\TestCase;

final class ShipOrderTest extends TestCase
{
    private const HULLS = [1 => 'Tengu', 2 => 'Legion'];

    private static function ship(int $id, int $type, ?string $name): ShipSnapshot
    {
        return new ShipSnapshot($id, $type, $name, 4, [], [], [], []);
    }

    /** @return list<int> item ids in order */
    private static function sorted(string $order, array $ships): array
    {
        usort($ships, static fn ($a, $b) => ShipOrder::compare($a, $b, $order, self::HULLS));

        return array_map(static fn (ShipSnapshot $s) => $s->itemId, $ships);
    }

    public function testTypeOrderGroupsByHullThenName(): void
    {
        $ships = [self::ship(1, 1, 'B'), self::ship(2, 2, 'Z'), self::ship(3, 2, null), self::ship(4, 2, 'A'), self::ship(5, 1, 'A')];
        // Legion: unnamed, A, Z; Tengu: A, B
        $this->assertSame([3, 4, 2, 5, 1], self::sorted(ShipOrder::TYPE, $ships));
    }

    public function testNameOrderIgnoresHull(): void
    {
        $ships = [self::ship(1, 1, 'B'), self::ship(2, 2, 'A'), self::ship(3, 1, 'A')];
        $this->assertSame([2, 3, 1], self::sorted(ShipOrder::NAME, $ships));
    }

    public function testItemIdOrderAndNumericNames(): void
    {
        $ships = [self::ship(9, 1, '10'), self::ship(3, 1, '9'), self::ship(5, 1, '9.0')];
        $this->assertSame([3, 5, 9], self::sorted(ShipOrder::ITEM_ID, $ships));
        // names compare as text, not numbers: "10" < "9" < "9.0"
        $this->assertSame([9, 3, 5], self::sorted(ShipOrder::NAME, $ships));
    }

    public function testUnknownValueFallsBackToType(): void
    {
        $this->assertSame(ShipOrder::TYPE, ShipOrder::normalize('whatever'));
        $this->assertSame(ShipOrder::TYPE, ShipOrder::normalize(null));
        $this->assertSame(ShipOrder::ITEM_ID, ShipOrder::normalize('item_id'));
    }
}
