<?php

namespace Goemktg\Seat\SeatCustomPlugin\Tests\Unit;

use Goemktg\Seat\SeatCustomPlugin\Support\IndustryRoles;
use PHPUnit\Framework\TestCase;

final class IndustryRolesTest extends TestCase
{
    public function testCeoAndDirectorOfDifferentCorporations(): void
    {
        $this->assertSame([
            ['corporation_id' => 501, 'character_id' => 101, 'role' => 'ceo'],
            ['corporation_id' => 502, 'character_id' => 102, 'role' => 'director'],
        ], IndustryRoles::of([102 => 502, 101 => 501], [501 => 101, 502 => 999], [102], [[502, 102]]));
    }

    public function testCeoWinsOverDirectorInTheSameCorporation(): void
    {
        // the CEO is also a Director, and another linked character is a Director with a lower id
        $this->assertSame(
            [['corporation_id' => 501, 'character_id' => 105, 'role' => 'ceo']],
            IndustryRoles::of([101 => 501, 105 => 501], [501 => 105], [101, 105], [[501, 101], [501, 105]]),
        );
    }

    public function testOneLinePerCorporationWithSeveralDirectors(): void
    {
        $this->assertSame(
            [['corporation_id' => 501, 'character_id' => 101, 'role' => 'director']],
            IndustryRoles::of([103 => 501, 101 => 501], [501 => 999], [103, 101], [[501, 103], [501, 101]]),
        );
    }

    public function testDirectorMustBeListedByTheCurrentCorporation(): void
    {
        // 101 kept a Director row from corporation 501, but is now in 502, which does not list it
        $this->assertSame([], IndustryRoles::of([101 => 502], [502 => 999], [101], [[501, 101]]));
        // and a corporation's list alone is not enough either
        $this->assertSame([], IndustryRoles::of([101 => 502], [502 => 999], [], [[502, 101]]));
    }

    public function testNoOfficeGivesNothing(): void
    {
        $this->assertSame([], IndustryRoles::of([101 => 501], [501 => 999], [], []));
        $this->assertSame([], IndustryRoles::of([], [], [], []));
    }

    public function testCeoOfAnotherCorporationDoesNotCount(): void
    {
        // corporation 502 still names 101 as CEO, but 101 is now in 501
        $this->assertSame([], IndustryRoles::of([101 => 501], [501 => 999, 502 => 101], [], []));
    }

    public function testCorporationWithoutASheetIsLeftOut(): void
    {
        $this->assertSame([], IndustryRoles::of([101 => 501], [], [101], [[501, 101]]));
    }
}
