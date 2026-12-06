<?php

declare(strict_types=1);

namespace Goemktg\Seat\SeatCustomPlugin\Tests\Unit\Fuel;

use Goemktg\Seat\SeatCustomPlugin\Support\Fuel\FuelAssetWalk;
use Goemktg\Seat\SeatCustomPlugin\Support\Fuel\FuelMark;
use Goemktg\Seat\SeatCustomPlugin\Support\Fuel\FuelRules;
use PHPUnit\Framework\TestCase;

final class FuelRulesTest extends TestCase
{
    private const NOW = 1_800_000_000;

    public function test_a_drill_with_nothing_left_needs_a_full_refill(): void
    {
        $d = FuelRules::drill(self::NOW - 10, self::NOW);
        self::assertSame(7500, $d['blocksToAdd']);
        self::assertSame(310000, $d['gasToAdd']);
        self::assertTrue($d['needsResupply']);
    }

    public function test_a_drill_at_the_target_needs_nothing(): void
    {
        $d = FuelRules::drill(self::NOW + 61 * 86400, self::NOW);
        self::assertSame(0, $d['blocksToAdd']);
        self::assertFalse($d['needsResupply']);
    }

    public function test_a_drill_half_full_needs_half(): void
    {
        $d = FuelRules::drill(self::NOW + (int) (30.5 * 86400), self::NOW);
        self::assertSame(3750, $d['blocksToAdd']);
        self::assertSame(155000, $d['gasToAdd']);
    }

    public function test_resupply_starts_at_seven_days(): void
    {
        self::assertTrue(FuelRules::drill(self::NOW + 7 * 86400, self::NOW)['needsResupply']);
        self::assertFalse(FuelRules::drill(self::NOW + 7 * 86400 + 5, self::NOW)['needsResupply']);
    }

    public function test_a_structure_burn_rate_is_bay_over_hours_left(): void
    {
        $s = FuelRules::structure(self::NOW + 100 * 3600, 1000, self::NOW);
        self::assertSame(10.0, $s['burnPerHour']);
        self::assertSame(14640, $s['target']);
        self::assertSame(13640, $s['blocksToAdd']);
    }

    public function test_the_hours_are_counted_at_the_time_the_bay_was_counted(): void
    {
        $s = FuelRules::structure(self::NOW + 100 * 3600, 1010, self::NOW, self::NOW - 3600);
        self::assertSame(10.0, $s['burnPerHour'], '101 hours were left an hour ago');
    }

    public function test_an_empty_or_unknown_bay_gives_no_burn_rate(): void
    {
        self::assertTrue(FuelRules::structure(self::NOW + 3600, 0, self::NOW)['burnUnknown']);
        $unknown = FuelRules::structure(self::NOW + 3600, null, self::NOW);
        self::assertTrue($unknown['burnUnknown']);
        self::assertFalse($unknown['bayKnown']);
        self::assertSame(0, $unknown['blocksToAdd']);
    }

    public function test_stock_status_and_targets(): void
    {
        self::assertSame('green', FuelRules::status(100, 100));
        self::assertSame('yellow', FuelRules::status(51, 100));
        self::assertSame('red', FuelRules::status(50, 100));
        self::assertSame('green', FuelRules::status(0, 0));
        self::assertSame(2 * (3 * 7500 + 1000), FuelRules::blockStockTarget(3, 1000));
        self::assertSame(2 * 3 * 310000, FuelRules::gasStockTarget(3));
        self::assertTrue(FuelRules::stockItem(50, 100)['needsResupply']);
        self::assertFalse(FuelRules::stockItem(51, 100)['needsResupply']);
    }

    public function test_a_mark_is_confirmed_when_the_expiry_grows_an_hour(): void
    {
        $m = self::NOW;
        self::assertSame(FuelMark::CONFIRMED, FuelMark::judge($m, 1000, 1000 + 3600, null, $m + 60));
        self::assertSame(FuelMark::PENDING, FuelMark::judge($m, 1000, 1000 + 3599, $m + 60, $m + 60));
    }

    public function test_a_mark_is_unconfirmed_only_by_data_made_well_after_the_click(): void
    {
        $m = self::NOW;
        self::assertSame(FuelMark::UNCONFIRMED, FuelMark::judge($m, 1000, 1000, $m + 1801, $m + 2000));
        self::assertSame(FuelMark::PENDING, FuelMark::judge($m, 1000, 1000, $m + 1800, $m + 2000));
        self::assertSame(FuelMark::EXPIRED, FuelMark::judge($m, 1000, null, null, $m + 48 * 3600 + 1));
    }

    public function test_a_mark_without_a_baseline_is_never_confirmed(): void
    {
        self::assertSame(FuelMark::PENDING, FuelMark::judge(self::NOW, null, 5_000_000, self::NOW, self::NOW + 60));
    }

    public function test_the_button_is_refused_for_old_data_or_a_full_structure(): void
    {
        self::assertNotNull(FuelMark::refusal(self::NOW + 100, null, self::NOW));
        self::assertNotNull(FuelMark::refusal(self::NOW + 100, self::NOW - 7201, self::NOW));
        self::assertNotNull(FuelMark::refusal(self::NOW + 30 * 86400, self::NOW, self::NOW));
        self::assertNotNull(FuelMark::refusal(null, self::NOW, self::NOW), 'no expiry known');
        self::assertNull(FuelMark::refusal(self::NOW + 86400, self::NOW - 60, self::NOW));
    }

    public function test_fuel_is_found_through_containers_and_by_flag(): void
    {
        $items = [
            10 => ['item_id' => 10, 'type_id' => 99, 'quantity' => 1, 'location_id' => 777, 'location_flag' => 'CorpSAG1'],
            11 => ['item_id' => 11, 'type_id' => 99, 'quantity' => 1, 'location_id' => 888, 'location_flag' => 'OfficeFolder'],
        ];
        $rows = [
            ['item_id' => 1, 'type_id' => 4051, 'quantity' => 5, 'location_id' => 10, 'location_flag' => 'Unlocked'],
            ['item_id' => 2, 'type_id' => 81143, 'quantity' => 7, 'location_id' => 777, 'location_flag' => 'CorpSAG2'],
            ['item_id' => 3, 'type_id' => 4247, 'quantity' => 100, 'location_id' => 5, 'location_flag' => 'StructureFuel'],
        ];
        $resolved = FuelAssetWalk::resolve($rows, static fn (array $ids): array => array_values(array_intersect_key($items, array_flip($ids))));

        self::assertSame(777, $resolved[0]['root']);
        self::assertSame(['Unlocked', 'CorpSAG1'], $resolved[0]['flags']);
        $corp = FuelAssetWalk::tally($resolved, static fn (array $a): bool => $a['root'] === 777
            && array_filter($a['flags'], static fn (string $f): bool => str_starts_with($f, 'CorpSAG')) !== []);
        self::assertSame(['blocks' => 5, 'gas' => 7], $corp);
    }

    public function test_a_container_loop_does_not_hang(): void
    {
        $items = [1 => ['item_id' => 1, 'type_id' => 99, 'quantity' => 1, 'location_id' => 2, 'location_flag' => 'x'],
            2 => ['item_id' => 2, 'type_id' => 99, 'quantity' => 1, 'location_id' => 1, 'location_flag' => 'x']];
        $r = FuelAssetWalk::resolve([['item_id' => 3, 'type_id' => 4051, 'quantity' => 1, 'location_id' => 1, 'location_flag' => 'x']],
            static fn (array $ids): array => array_values(array_intersect_key($items, array_flip($ids))));
        self::assertCount(1, $r);
    }

    public function test_a_drill_with_fewer_days_needs_less(): void
    {
        $d = FuelRules::drill(self::NOW - 10, self::NOW, 30);
        self::assertSame((int) ceil(7500 * 30 / 61), $d['blocksToAdd']);
        self::assertSame((int) ceil(310000 * 30 / 61), $d['gasToAdd']);
        // 30 days left is already the target
        self::assertSame(0, FuelRules::drill(self::NOW + 30 * 86400, self::NOW, 30)['blocksToAdd']);
    }

    public function test_a_drill_with_more_days_needs_more_than_the_unit(): void
    {
        $d = FuelRules::drill(self::NOW - 10, self::NOW, 122);
        self::assertSame(15000, $d['blocksToAdd']);
        self::assertSame(620000, $d['gasToAdd']);
    }

    public function test_the_default_days_change_nothing(): void
    {
        self::assertSame(FuelRules::drill(self::NOW + 10 * 86400, self::NOW), FuelRules::drill(self::NOW + 10 * 86400, self::NOW, 61));
    }

    public function test_a_structure_fills_to_the_chosen_days(): void
    {
        // 240 blocks over 48 hours = 5 an hour
        $expires = self::NOW + 48 * 3600;
        $s = FuelRules::structure($expires, 240, self::NOW, null, 30);
        self::assertSame(5 * 24 * 30, $s['target']);
        self::assertSame(5 * 24 * 30 - 240, $s['blocksToAdd']);
        self::assertSame(5 * 24 * 61, FuelRules::structure($expires, 240, self::NOW)['target']);
    }

    public function test_stock_targets_follow_the_drill_days(): void
    {
        self::assertSame(2 * (2 * 7500 + 100), FuelRules::blockStockTarget(2, 100));
        self::assertSame(2 * (2 * 15000 + 100), FuelRules::blockStockTarget(2, 100, 122));
        self::assertSame(2 * 2 * 620000, FuelRules::gasStockTarget(2, 122));
        self::assertSame(0, FuelRules::gasStockTarget(0, 30));
    }

    public function test_days_must_be_between_one_and_365(): void
    {
        self::assertFalse(FuelRules::validDays(0));
        self::assertTrue(FuelRules::validDays(1));
        self::assertTrue(FuelRules::validDays(365));
        self::assertFalse(FuelRules::validDays(366));
        self::assertFalse(FuelRules::validDays(-5));
    }
}
