<?php

namespace Goemktg\Seat\SeatCustomPlugin\Tests\Unit;

use Goemktg\Seat\SeatCustomPlugin\Support\PageNumber;
use PHPUnit\Framework\TestCase;

final class PageNumberTest extends TestCase
{
    public function testAbsentIsTheFirstPage(): void
    {
        $this->assertSame(1, PageNumber::parse(null));
        $this->assertSame(1, PageNumber::parse('1'));
        $this->assertSame(128, PageNumber::parse('128'));
    }

    public function testRejectsAnythingElse(): void
    {
        foreach (['', '0', '01', '-1', '1.5', 'a', "1\n", '1234567', ['1'], 1] as $value) {
            $this->assertNull(PageNumber::parse($value), var_export($value, true));
        }
    }
}
