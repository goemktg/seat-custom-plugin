<?php

declare(strict_types=1);

namespace Goemktg\Seat\SeatCustomPlugin\Tests\Unit\PersonalStock;

use Goemktg\Seat\SeatCustomPlugin\Support\PersonalStock\Notice;
use PHPUnit\Framework\TestCase;

final class NoticeTest extends TestCase
{
    public function test_no_warning_when_no_one_registered_the_fit(): void
    {
        self::assertSame('', Notice::deleteWarning(0, 0));
    }

    public function test_the_warning_says_how_many_lines_and_users_lose_theirs(): void
    {
        self::assertSame(' 1 personal line of 1 user will be deleted with it, with its target.', Notice::deleteWarning(1, 1));
        self::assertSame(' 5 personal lines of 3 users will be deleted with it, with their target.', Notice::deleteWarning(5, 3));
    }

    public function test_the_move_summary_is_empty_when_no_personal_line_followed(): void
    {
        self::assertSame('', Notice::moveSummary(0, 0));
        self::assertSame(' Personal lines followed: 2 moved.', Notice::moveSummary(2, 0));
        self::assertStringContainsString('1 dropped', Notice::moveSummary(2, 1));
    }
}
