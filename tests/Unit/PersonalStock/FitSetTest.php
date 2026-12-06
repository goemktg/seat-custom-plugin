<?php

declare(strict_types=1);

namespace Goemktg\Seat\SeatCustomPlugin\Tests\Unit\PersonalStock;

use Goemktg\Seat\SeatCustomPlugin\Support\PersonalStock\FitSet;
use PHPUnit\Framework\TestCase;

final class FitSetTest extends TestCase
{
    private const LESHAK = 47271;

    private static function own(int $id, string $name, int $hull = self::LESHAK, int $target = 1, int $sort = 0): array
    {
        return ['id' => $id, 'corp_fit_id' => null, 'doctrine' => '', 'fit_name' => $name, 'ship_type_id' => $hull,
            'eft' => "[Leshak, $name]", 'bays' => null, 'container' => null, 'target' => $target, 'sort_order' => $sort];
    }

    private static function link(int $id, int $corpFitId, int $target = 1, int $sort = 0): array
    {
        return ['id' => $id, 'corp_fit_id' => $corpFitId, 'doctrine' => null, 'fit_name' => null, 'ship_type_id' => null,
            'eft' => null, 'bays' => null, 'container' => null, 'target' => $target, 'sort_order' => $sort];
    }

    private static function corpFit(int $corporation, string $name, int $hull = self::LESHAK, ?string $sync = null): array
    {
        return ['corporation_id' => $corporation, 'doctrine' => 'Leshak RR', 'fit_name' => $name, 'ship_type_id' => $hull,
            'eft' => "[Leshak, $name]\nDamage Control II", 'bays' => null, 'container' => null, 'sync_state' => $sync];
    }

    public function test_an_own_line_is_active_and_a_linked_line_takes_the_corporation_fit(): void
    {
        $set = FitSet::build([self::own(1, 'Mine'), self::link(2, 50, 3)], [50 => self::corpFit(7, 'Corp A')], [7 => true]);

        self::assertSame([FitSet::ACTIVE, FitSet::ACTIVE], array_column($set, 'status'));
        self::assertSame(['Mine', 'Corp A'], array_column($set, 'name'));
        self::assertSame([null, 7], array_column($set, 'corporationId'));
        self::assertSame([1, 3], array_column($set, 'target'));
        self::assertStringContainsString('Damage Control II', $set[1]['eft']);
    }

    public function test_the_target_of_a_linked_line_is_the_users_own(): void
    {
        $a = FitSet::build([self::link(1, 50, 4)], [50 => self::corpFit(7, 'Corp A')], [7 => true]);
        $b = FitSet::build([self::link(9, 50, 11)], [50 => self::corpFit(7, 'Corp A')], [7 => true]);

        self::assertSame(4, $a[0]['target']);
        self::assertSame(11, $b[0]['target']);
    }

    public function test_a_withdrawn_corporation_hides_the_fit_but_keeps_the_line_and_its_target(): void
    {
        $rows = [self::link(1, 50, 5)];
        $corp = [50 => self::corpFit(7, 'Corp A')];

        $hidden = FitSet::build($rows, $corp, []);
        self::assertSame(FitSet::HIDDEN, $hidden[0]['status']);
        self::assertSame('', $hidden[0]['name'], 'nothing of the fit is shown');
        self::assertSame('', $hidden[0]['eft']);
        self::assertSame(0, $hidden[0]['shipTypeId']);
        self::assertSame(5, $hidden[0]['target'], 'the line and its target are kept');

        $back = FitSet::build($rows, $corp, [7 => true]);
        self::assertSame(FitSet::ACTIVE, $back[0]['status'], 'access coming back restores the line');
    }

    public function test_access_to_another_corporation_does_not_open_the_fit(): void
    {
        $set = FitSet::build([self::link(1, 50)], [50 => self::corpFit(7, 'Corp A')], [8 => true]);

        self::assertSame(FitSet::HIDDEN, $set[0]['status']);
    }

    public function test_a_line_whose_corporation_fit_is_gone_is_unavailable(): void
    {
        $set = FitSet::build([self::link(1, 50)], [], [7 => true]);

        self::assertSame(FitSet::UNAVAILABLE, $set[0]['status']);
    }

    public function test_a_fit_gone_from_the_doctrine_site_is_marked(): void
    {
        $set = FitSet::build([self::link(1, 50)], [50 => self::corpFit(7, 'Corp A', self::LESHAK, 'missing')], [7 => true]);

        self::assertTrue($set[0]['gone']);
        self::assertSame(FitSet::ACTIVE, $set[0]['status'], 'a gone fit is still counted until someone deletes it');
    }

    public function test_the_earlier_line_keeps_a_shared_name_and_the_later_one_is_a_conflict(): void
    {
        // listed later but registered first: it wins
        $set = FitSet::build(
            [self::own(5, 'Same', self::LESHAK, 1, 0), self::link(2, 50, 1, 9)],
            [50 => self::corpFit(7, 'same')],
            [7 => true],
        );
        $byId = array_column($set, null, 'id');

        self::assertSame(FitSet::ACTIVE, $byId[2]['status']);
        self::assertSame(FitSet::CONFLICT, $byId[5]['status']);
        self::assertSame(2, $byId[5]['conflictWith']);
    }

    public function test_the_same_name_on_another_hull_is_no_conflict(): void
    {
        $set = FitSet::build([self::own(1, 'Same'), self::own(2, 'Same', 11993)], [], []);

        self::assertSame([FitSet::ACTIVE, FitSet::ACTIVE], array_column($set, 'status'));
    }

    public function test_a_hidden_line_takes_no_name(): void
    {
        $set = FitSet::build([self::link(1, 50), self::own(2, 'Corp A')], [50 => self::corpFit(7, 'Corp A')], []);
        $byId = array_column($set, null, 'id');

        self::assertSame(FitSet::HIDDEN, $byId[1]['status']);
        self::assertSame(FitSet::ACTIVE, $byId[2]['status']);
    }

    public function test_names_are_compared_ignoring_case_and_surrounding_space(): void
    {
        $set = FitSet::build([self::own(1, 'Zirni II'), self::own(2, '  ZIRNI ii ')], [], []);

        self::assertSame([FitSet::ACTIVE, FitSet::CONFLICT], array_column($set, 'status'));
    }

    public function test_names_are_compared_ignoring_accents(): void
    {
        if (! class_exists(\Normalizer::class)) {
            self::markTestSkipped('The intl extension is not installed.');
        }
        $set = FitSet::build([self::own(1, 'Café'), self::own(2, 'Cafe')], [], []);

        self::assertSame([FitSet::ACTIVE, FitSet::CONFLICT], array_column($set, 'status'));
    }

    public function test_lines_are_listed_by_sort_order_then_id(): void
    {
        $set = FitSet::build([self::own(3, 'C', self::LESHAK, 1, 0), self::own(1, 'A', self::LESHAK, 1, 5), self::own(2, 'B', self::LESHAK, 1, 0)], [], []);

        self::assertSame([2, 3, 1], array_column($set, 'id'));
    }

    public function test_clash_finds_an_active_line_with_the_same_hull_and_name(): void
    {
        $set = FitSet::build([self::own(1, 'Mine'), self::link(2, 50)], [50 => self::corpFit(7, 'Corp A')], [7 => true]);

        self::assertSame(1, FitSet::clash($set, self::LESHAK, ' mine '));
        self::assertSame(2, FitSet::clash($set, self::LESHAK, 'CORP A'));
        self::assertNull(FitSet::clash($set, 11993, 'Mine'));
        self::assertNull(FitSet::clash($set, self::LESHAK, 'Mine', 1), 'the line being edited does not clash with itself');
    }
}
