<?php

declare(strict_types=1);

namespace Goemktg\Seat\SeatCustomPlugin\Tests\Unit\PersonalStock;

use Goemktg\Seat\SeatCustomPlugin\Support\PersonalStock\Rules;
use PHPUnit\Framework\TestCase;

final class RulesTest extends TestCase
{
    public function test_a_chosen_system_counts(): void
    {
        self::assertTrue(Rules::counts(30000142, [30000142 => true], false, null));
        self::assertFalse(Rules::counts(30000144, [30000142 => true], false, null));
    }

    public function test_the_owners_current_system_counts_only_when_asked_for(): void
    {
        self::assertTrue(Rules::counts(30000144, [], true, 30000144));
        self::assertFalse(Rules::counts(30000144, [], false, 30000144));
        self::assertFalse(Rules::counts(30000144, [], true, 30000142), 'another system than the owner is in');
        self::assertFalse(Rules::counts(30000144, [], true, null), 'owner location unknown');
    }

    public function test_an_unknown_system_is_never_counted(): void
    {
        self::assertFalse(Rules::counts(null, [], true, null));
        self::assertFalse(Rules::counts(0, [0 => true], true, 0));
    }

    public function test_the_hangar_settings_are_complete_or_all_empty(): void
    {
        self::assertTrue(Rules::hangarComplete(null, null, null));
        self::assertTrue(Rules::hangarComplete(98000001, 60003760, 1));
        self::assertTrue(Rules::hangarComplete(98000001, 60003760, 7));
        self::assertFalse(Rules::hangarComplete(98000001, null, null));
        self::assertFalse(Rules::hangarComplete(null, null, 3));
        self::assertFalse(Rules::hangarComplete(98000001, 60003760, 8));
        self::assertFalse(Rules::hangarComplete(98000001, 60003760, 0));
    }

    public function test_a_character_removed_from_the_account_is_excluded_and_counted(): void
    {
        $parts = Rules::partitionCharacters([
            ['character_id' => 3, 'deleted_at' => null],
            ['character_id' => 1, 'deleted_at' => null],
            ['character_id' => 2, 'deleted_at' => '2026-12-01 00:00:00'],
            ['character_id' => 4, 'deleted_at' => '2026-12-02 00:00:00'],
        ]);

        self::assertSame([1, 3], $parts['active']);
        self::assertSame(2, $parts['excluded']);
    }

    public function test_a_character_linked_again_after_removal_counts_once(): void
    {
        $parts = Rules::partitionCharacters([
            ['character_id' => 2, 'deleted_at' => '2026-12-01 00:00:00'],
            ['character_id' => 2, 'deleted_at' => null],
        ]);

        self::assertSame([2], $parts['active']);
        self::assertSame(0, $parts['excluded']);
    }
}
