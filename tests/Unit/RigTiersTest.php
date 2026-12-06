<?php

namespace Goemktg\Seat\SeatCustomPlugin\Tests\Unit;

use Goemktg\Seat\SeatCustomPlugin\Conformance\RigTiers;
use PHPUnit\Framework\TestCase;

final class RigTiersTest extends TestCase
{
    public function testTechOneAndTwoOfOneRigShareAFamily(): void
    {
        $tiers = RigTiers::fromRows([
            ['typeId' => 1, 'name' => 'Large Core Defense Field Extender I', 'groupId' => 773],
            ['typeId' => 2, 'name' => 'Large Core Defense Field Extender II', 'groupId' => 773],
            ['typeId' => 3, 'name' => 'Large Trimark Armor Pump I', 'groupId' => 773],
            ['typeId' => 4, 'name' => 'Large Core Defense Field Extender I', 'groupId' => 999],
            ['typeId' => 5, 'name' => 'Capital Auxiliary Nano Pump', 'groupId' => 773],
        ]);

        $this->assertSame($tiers[1]['family'], $tiers[2]['family']);
        $this->assertSame([1, 2], [$tiers[1]['tier'], $tiers[2]['tier']]);
        $this->assertNotSame($tiers[1]['family'], $tiers[3]['family']);
        $this->assertNotSame($tiers[1]['family'], $tiers[4]['family'], 'another item group is another family');
        $this->assertArrayNotHasKey(5, $tiers);
    }
}
