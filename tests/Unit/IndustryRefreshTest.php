<?php

declare(strict_types=1);

namespace Goemktg\Seat\SeatCustomPlugin\Tests\Unit;

use Goemktg\Seat\SeatCustomPlugin\Support\IndustryRefresh;
use PHPUnit\Framework\TestCase;

final class IndustryRefreshTest extends TestCase
{
    public function testAssetAndIndustryJobsOfBothOwnerKindsAreRecorded(): void
    {
        $this->assertSame(['character', 'assets'], IndustryRefresh::of('Seat\Eveapi\Jobs\Assets\Character\Assets'));
        $this->assertSame(['corporation', 'assets'], IndustryRefresh::of('Seat\Eveapi\Jobs\Assets\Corporation\Assets'));
        $this->assertSame(['character', 'jobs'], IndustryRefresh::of('Seat\Eveapi\Jobs\Industry\Character\Jobs'));
        $this->assertSame(['corporation', 'jobs'], IndustryRefresh::of('Seat\Eveapi\Jobs\Industry\Corporation\Jobs'));
    }

    public function testOtherJobsAreNot(): void
    {
        // Names and Locations only annotate rows already there
        $this->assertNull(IndustryRefresh::of('Seat\Eveapi\Jobs\Assets\Character\Names'));
        $this->assertNull(IndustryRefresh::of('Seat\Eveapi\Jobs\Assets\Corporation\Locations'));
        $this->assertNull(IndustryRefresh::of('Seat\Eveapi\Jobs\Industry\Character\Mining'));
        $this->assertNull(IndustryRefresh::of(\stdClass::class));
    }
}
