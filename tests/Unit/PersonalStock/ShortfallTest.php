<?php

declare(strict_types=1);

namespace Goemktg\Seat\SeatCustomPlugin\Tests\Unit\PersonalStock;

use Goemktg\Seat\SeatCustomPlugin\Conformance\CompiledFit;
use Goemktg\Seat\SeatCustomPlugin\Conformance\FitMatcher;
use Goemktg\Seat\SeatCustomPlugin\Conformance\HangarReport;
use Goemktg\Seat\SeatCustomPlugin\Conformance\ShipSnapshot;
use Goemktg\Seat\SeatCustomPlugin\Support\PersonalStock\Shortfall;
use PHPUnit\Framework\TestCase;

final class ShortfallTest extends TestCase
{
    private const HULL = 100;
    private const DCU = 300;
    private const RIG = 301;
    private const AMMO = 302;

    private static function fit(): CompiledFit
    {
        return new CompiledFit(1, '', 'Mine', self::HULL, 0,
            ['low' => [self::DCU => 1], 'mid' => [], 'high' => [], 'rig' => [self::RIG => 2]],
            [self::AMMO => 100], [], [], [], []);
    }

    private static function ship(int $item, array $low = []): ShipSnapshot
    {
        return new ShipSnapshot($item, self::HULL, 'Mine', 1, ['low' => $low, 'mid' => [], 'high' => [], 'rig' => [self::RIG => 2]], [self::AMMO => 100], [], []);
    }

    public function test_one_ship_needs_its_hull_modules_and_cargo(): void
    {
        self::assertSame([self::HULL => 1, self::DCU => 1, self::RIG => 2, self::AMMO => 100], Shortfall::itemsOf(self::fit()));
    }

    public function test_missing_ships_need_whole_sets_and_ships_to_fix_need_only_what_they_lack(): void
    {
        // target 4: one ready, one lacking its DCU, two still to get
        $report = HangarReport::build([self::ship(1, [self::DCU => 1]), self::ship(2)], [self::fit()], [1 => 4], new FitMatcher(), static fn (): bool => true);

        $need = Shortfall::needed($report->fits, $report->problems);

        self::assertSame(2, $report->fits[0]['missing']);
        self::assertSame(2 + 0, $need[self::HULL]);
        self::assertSame(2 + 1, $need[self::DCU], 'two ships to get plus the one to fix');
        self::assertSame(4, $need[self::RIG]);
        self::assertSame(200, $need[self::AMMO]);
    }

    public function test_each_fit_needs_what_its_ships_lack_plus_whole_sets_for_the_missing(): void
    {
        $report = HangarReport::build([self::ship(1, [self::DCU => 1]), self::ship(2)], [self::fit()], [1 => 4], new FitMatcher(), static fn (): bool => true);

        $rows = Shortfall::needByFit($report->fits, $report->problems);

        $lacking = array_sum(array_map(static fn (array $p): int => $p['match']->itemsToAdd(), $report->problems));
        self::assertCount(1, $rows);
        self::assertSame(2, $rows[0]['ships']);
        self::assertSame($lacking + 2 * array_sum(Shortfall::itemsOf(self::fit())), $rows[0]['items']);
        self::assertSame([], Shortfall::needByFit(
            HangarReport::build([self::ship(1, [self::DCU => 1])], [self::fit()], [1 => 1], new FitMatcher(), static fn (): bool => true)->fits, []));
    }

    public function test_nothing_missing_and_nothing_to_fix_needs_nothing(): void
    {
        $report = HangarReport::build([self::ship(1, [self::DCU => 1])], [self::fit()], [1 => 1], new FitMatcher(), static fn (): bool => true);

        self::assertSame([], Shortfall::needed($report->fits, $report->problems));
    }

    public function test_stock_is_taken_off_and_only_what_is_short_stays(): void
    {
        $short = Shortfall::toGet([10 => 5, 11 => 3, 12 => 8], [10 => 2, 11 => 3, 12 => 20]);

        self::assertSame([10 => 3], $short);
    }

    public function test_the_most_short_comes_first_then_by_type_id(): void
    {
        $short = Shortfall::toGet([3 => 4, 1 => 9, 2 => 4], []);

        self::assertSame([1, 2, 3], array_keys($short));
    }

    public function test_copy_text_has_one_name_and_quantity_per_line(): void
    {
        $text = Shortfall::copyText([10 => 3, 11 => 120], [10 => 'Damage Control II']);

        self::assertSame("Damage Control II 3\nType #11 120", $text);
    }

    public function test_stock_maps_add_up(): void
    {
        self::assertSame([1 => 5, 2 => 1], Shortfall::merge([[1 => 2], [1 => 3, 2 => 1], []]));
    }

    public function test_loaded_charges_and_rig_tech_differences_are_not_counted_as_lacking(): void
    {
        // the fit carries the ammo in cargo and wants rig 301; the ship has it loaded and rig 303, the other tech level
        $ship = new ShipSnapshot(1, self::HULL, 'Mine', 1, ['low' => [self::DCU => 1], 'mid' => [], 'high' => [], 'rig' => [303 => 2]], [], [], [], [], [self::AMMO => 100]);
        $matcher = new FitMatcher([self::RIG => ['family' => 'g|rig', 'tier' => 1], 303 => ['family' => 'g|rig', 'tier' => 2]]);

        $report = HangarReport::build([$ship], [self::fit()], [1 => 1], $matcher, static fn (): bool => true);

        self::assertSame([], $report->problems);
        self::assertSame([], Shortfall::needed($report->fits, $report->problems));

        $without = HangarReport::build([$ship], [self::fit()], [1 => 1], new FitMatcher(), static fn (): bool => true);
        // with no tech table the rigs still count as lacking (the loaded ammo needs no table)
        self::assertSame([self::RIG => 2], HangarReport::totals($without->problems)['add']);
    }
}
