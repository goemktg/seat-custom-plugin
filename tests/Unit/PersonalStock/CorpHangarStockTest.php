<?php

declare(strict_types=1);

namespace Goemktg\Seat\SeatCustomPlugin\Tests\Unit\PersonalStock;

use Goemktg\Seat\SeatCustomPlugin\Support\PersonalStock\CorpHangarStock;
use PHPUnit\Framework\TestCase;

final class CorpHangarStockTest extends TestCase
{
    private function row(int $item, int $type, int $loc, bool $singleton = false, int $qty = 1): array
    {
        return ['item_id' => $item, 'type_id' => $type, 'quantity' => $qty, 'location_id' => $loc, 'is_singleton' => $singleton];
    }

    private function read(array $rows, int $office = 1): array
    {
        $top = array_values(array_filter($rows, static fn (array $r): bool => $r['location_id'] === $office));

        return CorpHangarStock::read(
            $top,
            static fn (int $t): bool => $t === 100,
            static fn (array $ids): array => array_values(array_filter($rows, static fn (array $r): bool => in_array($r['location_id'], $ids, true))),
        );
    }

    public function test_stacks_are_summed_and_containers_are_read_to_the_inside(): void
    {
        $stock = $this->read([
            $this->row(10, 300, 1, false, 5),
            $this->row(11, 300, 1, false, 2),
            $this->row(12, 400, 1, true),
            $this->row(13, 300, 12, false, 4),
            $this->row(14, 400, 12, true),
            $this->row(15, 301, 14, false, 9),
        ]);

        self::assertSame([300 => 11, 301 => 9], $stock);
    }

    public function test_an_assembled_ship_is_not_stock_and_its_cargo_is_not_read(): void
    {
        $stock = $this->read([$this->row(10, 100, 1, true), $this->row(11, 300, 10, false, 50)]);

        self::assertSame([], $stock);
    }

    public function test_a_packaged_ship_is_stock(): void
    {
        self::assertSame([100 => 3], $this->read([$this->row(10, 100, 1, false, 3)]));
    }

    public function test_nesting_stops_after_three_levels(): void
    {
        $rows = [$this->row(10, 400, 1, true), $this->row(11, 400, 10, true), $this->row(12, 400, 11, true), $this->row(13, 400, 12, true), $this->row(14, 300, 13, false, 1)];

        self::assertSame([], $this->read($rows), 'an item four containers deep is out of reach');
    }
}
