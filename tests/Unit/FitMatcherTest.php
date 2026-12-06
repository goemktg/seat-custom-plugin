<?php

namespace Goemktg\Seat\SeatCustomPlugin\Tests\Unit;

use Goemktg\Seat\SeatCustomPlugin\Conformance\CompiledFit;
use Goemktg\Seat\SeatCustomPlugin\Conformance\FitMatcher;
use Goemktg\Seat\SeatCustomPlugin\Conformance\ShipSnapshot;
use PHPUnit\Framework\TestCase;

final class FitMatcherTest extends TestCase
{
    private const HULL = 52907;

    private static function fit(int $id, array $slots, array $extra = []): CompiledFit
    {
        return new CompiledFit(
            id: $id,
            doctrine: 'Zirni',
            name: 'Fit ' . $id,
            shipTypeId: self::HULL,
            order: $extra['order'] ?? $id,
            slots: $slots + ['low' => [], 'mid' => [], 'high' => [], 'rig' => []],
            cargo: $extra['cargo'] ?? [],
            container: $extra['container'] ?? [],
            bays: $extra['bays'] ?? [],
            names: [],
            unresolved: $extra['unresolved'] ?? [],
        );
    }

    private static function ship(array $slots, array $extra = []): ShipSnapshot
    {
        return new ShipSnapshot(
            itemId: 1,
            typeId: self::HULL,
            name: 'NIS Zirni 01',
            division: 3,
            slots: $slots + ['low' => [], 'mid' => [], 'high' => [], 'rig' => []],
            cargo: $extra['cargo'] ?? [],
            container: $extra['container'] ?? [],
            bays: $extra['bays'] ?? [],
            loaded: $extra['loaded'] ?? [],
        );
    }

    public function testExactShipIsConformant(): void
    {
        $result = (new FitMatcher())->best(
            self::ship(['low' => [100 => 2], 'rig' => [400 => 1]]),
            [self::fit(1, ['low' => [100 => 2], 'rig' => [400 => 1]])],
        );

        $this->assertTrue($result->conformant);
        $this->assertSame(0, $result->score);
        $this->assertSame([], $result->missing);
        $this->assertSame([], $result->extra);
    }

    public function testReportsMissingAndExtraPerSection(): void
    {
        $result = (new FitMatcher())->best(
            self::ship(['low' => [100 => 1, 101 => 1], 'mid' => []]),
            [self::fit(1, ['low' => [100 => 2], 'mid' => [200 => 1]])],
        );

        $this->assertFalse($result->conformant);
        $this->assertSame(3, $result->score);
        $this->assertEquals([
            ['section' => 'low', 'typeId' => 100, 'count' => 1],
            ['section' => 'mid', 'typeId' => 200, 'count' => 1],
        ], $result->missing);
        $this->assertEquals([['section' => 'low', 'typeId' => 101, 'count' => 1]], $result->extra);
    }

    public function testSameModuleInWrongSectionIsMissingAndExtra(): void
    {
        $result = (new FitMatcher())->best(
            self::ship(['mid' => [100 => 1]]),
            [self::fit(1, ['low' => [100 => 1]])],
        );

        $this->assertEquals([['section' => 'low', 'typeId' => 100, 'count' => 1]], $result->missing);
        $this->assertEquals([['section' => 'mid', 'typeId' => 100, 'count' => 1]], $result->extra);
    }

    public function testSameStatVariantWithAnotherTypeIdCountsAsAddAndRemove(): void
    {
        $result = (new FitMatcher())->best(
            self::ship(['low' => [18979 => 1]]),
            [self::fit(1, ['low' => [18945 => 1]])],
        );

        $this->assertFalse($result->conformant);
        $this->assertEquals([['section' => 'low', 'typeId' => 18945, 'count' => 1]], $result->missing);
        $this->assertEquals([['section' => 'low', 'typeId' => 18979, 'count' => 1]], $result->extra);
    }

    public function testCargoContainerAndBayShortfalls(): void
    {
        $fit = self::fit(1, [], [
            'cargo' => [28668 => 50],
            'container' => [2032 => 4],
            'bays' => ['FuelBay' => [16274 => 141666], 'FleetHangar' => [41489 => 78]],
        ]);
        $ship = self::ship([], [
            'cargo' => [28668 => 60],
            'container' => [2032 => 1],
            'bays' => ['FuelBay' => [16274 => 90000], 'FleetHangar' => [41489 => 78]],
        ]);

        $result = (new FitMatcher())->best($ship, [$fit]);

        $this->assertFalse($result->conformant);
        $this->assertSame([], $result->cargoMissing);
        $this->assertEquals([['section' => 'container', 'typeId' => 2032, 'count' => 3]], $result->containerMissing);
        $this->assertEquals([['section' => 'FuelBay', 'typeId' => 16274, 'count' => 51666]], $result->bayMissing);
        $this->assertSame(3 + 51666, $result->score);
        $this->assertSame(2, $result->itemsToAdd());
        $this->assertSame(0, $result->itemsToRemove());
    }

    public function testPicksFitWithFewestModuleDifferencesBeforeHoldShortfalls(): void
    {
        $close = self::fit(1, ['low' => [100 => 2]], ['bays' => ['FuelBay' => [16274 => 1000]]]);
        $far = self::fit(2, ['low' => [100 => 1, 101 => 1]]);

        $result = (new FitMatcher())->best(self::ship(['low' => [100 => 2]]), [$far, $close]);

        $this->assertSame(1, $result->fit->id);
    }

    public function testIdenticalModulesPreferTheMoreSpecificLoadoutWhenBothFit(): void
    {
        // Zirnitra variants share fitted modules and differ only by bay contents
        $plain = self::fit(1, ['low' => [100 => 1]]);
        $fuelled = self::fit(2, ['low' => [100 => 1]], ['bays' => ['FuelBay' => [16274 => 10]]]);
        $ship = self::ship(['low' => [100 => 1]], ['bays' => ['FuelBay' => [16274 => 10]]]);

        $result = (new FitMatcher())->best($ship, [$plain, $fuelled]);

        $this->assertSame(2, $result->fit->id);
        $this->assertTrue($result->conformant);
    }

    public function testUnresolvedFitLinesMakeTheMatchNonConformant(): void
    {
        $result = (new FitMatcher())->best(
            self::ship(['low' => [100 => 1]]),
            [self::fit(1, ['low' => [100 => 1]], ['unresolved' => ['Typo Module II']])],
        );

        $this->assertFalse($result->conformant);
        $this->assertSame(['Typo Module II'], $result->fit->unresolved);
    }

    public function testFittedRefitCountsAsTheCargoRefit(): void
    {
        // fit: plate in low, refit membrane in cargo; ship: membrane fitted, cargo empty
        $fit = self::fit(1, ['low' => [100 => 1]], ['cargo' => [200 => 1]]);
        $ship = self::ship(['low' => [200 => 1]]);

        $result = (new FitMatcher())->best($ship, [$fit]);

        $this->assertFalse($result->conformant);
        $this->assertEquals([['section' => 'low', 'typeId' => 100, 'count' => 1]], $result->missing);
        $this->assertSame([], $result->extra);
        $this->assertSame([], $result->cargoMissing);
        $this->assertEquals([['section' => 'low', 'typeId' => 200, 'count' => 1]], $result->refits);
        $this->assertSame([], $result->stowed);
        $this->assertSame(1, $result->score);
        $this->assertSame(1, $result->itemsToAdd());
        $this->assertSame(0, $result->itemsToRemove());
    }

    public function testSwappedRefitAndMainModuleIsConformant(): void
    {
        // refit fitted, the fit's main module carried in cargo: everything is on board
        $fit = self::fit(1, ['low' => [100 => 2]], ['cargo' => [200 => 2, 300 => 10]]);
        $ship = self::ship(['low' => [200 => 2]], ['cargo' => [100 => 2, 300 => 10]]);

        $result = (new FitMatcher())->best($ship, [$fit]);

        $this->assertTrue($result->conformant);
        $this->assertSame(0, $result->score);
        $this->assertSame([], $result->missing);
        $this->assertSame([], $result->extra);
        $this->assertSame([], $result->cargoMissing);
        $this->assertEquals([['section' => 'low', 'typeId' => 200, 'count' => 2]], $result->refits);
        $this->assertEquals([['section' => 'low', 'typeId' => 100, 'count' => 2]], $result->stowed);
    }

    public function testFittedRefitCoversOnlyTheQuantityTheFitCarries(): void
    {
        $fit = self::fit(1, [], ['cargo' => [200 => 2]]);
        $ship = self::ship(['low' => [200 => 3]]);

        $result = (new FitMatcher())->best($ship, [$fit]);

        $this->assertEquals([['section' => 'low', 'typeId' => 200, 'count' => 2]], $result->refits);
        $this->assertEquals([['section' => 'low', 'typeId' => 200, 'count' => 1]], $result->extra);
        $this->assertSame([], $result->cargoMissing);

        $short = (new FitMatcher())->best(self::ship(['low' => [200 => 1]]), [$fit]);
        $this->assertEquals([['section' => 'low', 'typeId' => 200, 'count' => 1]], $short->refits);
        $this->assertEquals([['section' => 'cargo', 'typeId' => 200, 'count' => 1]], $short->cargoMissing);
    }

    public function testCargoStackIsUsedBeforeAFittedRefit(): void
    {
        // the refit is already in cargo, so the fitted copy is a real extra
        $fit = self::fit(1, [], ['cargo' => [200 => 1]]);
        $ship = self::ship(['low' => [200 => 1]], ['cargo' => [200 => 1]]);

        $result = (new FitMatcher())->best($ship, [$fit]);

        $this->assertSame([], $result->refits);
        $this->assertEquals([['section' => 'low', 'typeId' => 200, 'count' => 1]], $result->extra);
    }

    public function testFittedModuleTheFitDoesNotCarryStaysExtra(): void
    {
        $fit = self::fit(1, ['low' => [100 => 1]], ['cargo' => [200 => 1]]);
        $ship = self::ship(['low' => [100 => 1, 999 => 1]], ['cargo' => [200 => 1]]);

        $result = (new FitMatcher())->best($ship, [$fit]);

        $this->assertEquals([['section' => 'low', 'typeId' => 999, 'count' => 1]], $result->extra);
        $this->assertSame([], $result->refits);
    }

    public function testCargoNeededByTheFitIsNotCountedAsAStowedModule(): void
    {
        // one plate in cargo is the fit's own spare, so the empty low slot stays missing
        $fit = self::fit(1, ['low' => [100 => 1]], ['cargo' => [100 => 1]]);
        $ship = self::ship([], ['cargo' => [100 => 1]]);

        $result = (new FitMatcher())->best($ship, [$fit]);

        $this->assertEquals([['section' => 'low', 'typeId' => 100, 'count' => 1]], $result->missing);
        $this->assertSame([], $result->stowed);
    }

    public function testItemsInsideContainersTheFitNeedsAreNotStowedModules(): void
    {
        // container contents are also part of cargo; the ones the fit's container needs stay there
        $fit = self::fit(1, ['low' => [100 => 1]], ['container' => [100 => 1]]);
        $ship = self::ship([], ['cargo' => [100 => 1], 'container' => [100 => 1]]);

        $result = (new FitMatcher())->best($ship, [$fit]);

        $this->assertEquals([['section' => 'low', 'typeId' => 100, 'count' => 1]], $result->missing);
        $this->assertSame([], $result->stowed);
    }

    public function testFleetHangarContainersDoNotUseUpLooseCargo(): void
    {
        // the fit's container need is met in the fleet hangar, so the loose cargo plate is spare
        $fit = self::fit(1, ['low' => [100 => 1]], ['container' => [100 => 1]]);
        $ship = new ShipSnapshot(
            itemId: 1, typeId: self::HULL, name: 'NIS Zirni 01', division: 3,
            slots: ['low' => [], 'mid' => [], 'high' => [], 'rig' => []],
            cargo: [100 => 1],
            container: [100 => 1],
            bays: [],
            fleetContainer: [100 => 1],
        );

        $result = (new FitMatcher())->best($ship, [$fit]);

        $this->assertTrue($result->conformant);
        $this->assertEquals([['section' => 'low', 'typeId' => 100, 'count' => 1]], $result->stowed);
    }

    public function testRigsAreNeverSwapped(): void
    {
        // a fitted rig is destroyed when removed, so a rig in cargo is not "fitted"
        // and a fitted rig does not stand in for one the fit carries in cargo
        $fit = self::fit(1, ['rig' => [400 => 1]], ['cargo' => [401 => 1]]);
        $ship = self::ship(['rig' => [401 => 1]], ['cargo' => [400 => 1]]);

        $result = (new FitMatcher())->best($ship, [$fit]);

        $this->assertFalse($result->conformant);
        $this->assertEquals([['section' => 'rig', 'typeId' => 400, 'count' => 1]], $result->missing);
        $this->assertEquals([['section' => 'rig', 'typeId' => 401, 'count' => 1]], $result->extra);
        $this->assertEquals([['section' => 'cargo', 'typeId' => 401, 'count' => 1]], $result->cargoMissing);
        $this->assertSame([], $result->refits);
        $this->assertSame([], $result->stowed);
    }

    public function testRefitOfAnotherTypeIdIsNotTheCargoItem(): void
    {
        $fit = self::fit(1, [], ['cargo' => [200 => 1]]);

        $result = (new FitMatcher())->best(self::ship(['low' => [201 => 1]]), [$fit]);

        $this->assertFalse($result->conformant);
        $this->assertSame([], $result->refits);
        $this->assertEquals([['section' => 'cargo', 'typeId' => 200, 'count' => 1]], $result->cargoMissing);
        $this->assertEquals([['section' => 'low', 'typeId' => 201, 'count' => 1]], $result->extra);
    }

    public function testCargoHoldDoesNotAcceptAnotherTypeIdWithTheSameStats(): void
    {
        $result = (new FitMatcher())->best(
            self::ship([], ['cargo' => [201 => 5]]),
            [self::fit(1, [], ['cargo' => [200 => 5]])],
        );

        $this->assertFalse($result->conformant);
        $this->assertEquals([['section' => 'cargo', 'typeId' => 200, 'count' => 5]], $result->cargoMissing);
    }

    public function testNoCandidatesGivesNull(): void
    {
        $this->assertNull((new FitMatcher())->best(self::ship([]), []));
    }

    private const AMMO = 21000;
    private const RIG_T1 = 31000;
    private const RIG_T2 = 31001;
    private const RIG_OTHER_T1 = 31100;
    private const RIGS = [
        self::RIG_T1 => ['family' => '773|large core defense field extender', 'tier' => 1],
        self::RIG_T2 => ['family' => '773|large core defense field extender', 'tier' => 2],
        self::RIG_OTHER_T1 => ['family' => '773|large trimark armor pump', 'tier' => 1],
    ];

    public function testLoadedChargeCountsAsTheCargoCharge(): void
    {
        $fit = self::fit(1, [], ['cargo' => [self::AMMO => 4]]);

        $result = (new FitMatcher())->best(self::ship([], ['loaded' => [self::AMMO => 4]]), [$fit]);

        $this->assertTrue($result->conformant);
        $this->assertSame([], $result->cargoMissing);
        $this->assertEquals([['section' => 'cargo', 'typeId' => self::AMMO, 'count' => 4]], $result->loaded);
        $this->assertSame(1, $result->acceptedCount());
    }

    public function testNoLoadedChargeLeavesTheCargoShortfall(): void
    {
        $fit = self::fit(1, [], ['cargo' => [self::AMMO => 4]]);

        $result = (new FitMatcher())->best(self::ship([]), [$fit]);

        $this->assertFalse($result->conformant);
        $this->assertEquals([['section' => 'cargo', 'typeId' => self::AMMO, 'count' => 4]], $result->cargoMissing);
        $this->assertSame([], $result->loaded);
    }

    public function testLoadedChargeShortOfTheRequirementKeepsTheRest(): void
    {
        $fit = self::fit(1, [], ['cargo' => [self::AMMO => 4]]);

        $result = (new FitMatcher())->best(self::ship([], ['loaded' => [self::AMMO => 1]]), [$fit]);

        $this->assertEquals([['section' => 'cargo', 'typeId' => self::AMMO, 'count' => 3]], $result->cargoMissing);
        $this->assertEquals([['section' => 'cargo', 'typeId' => self::AMMO, 'count' => 1]], $result->loaded);
    }

    public function testCargoAndLoadedChargesAddUp(): void
    {
        $fit = self::fit(1, [], ['cargo' => [self::AMMO => 4]]);

        $result = (new FitMatcher())->best(self::ship([], ['cargo' => [self::AMMO => 1], 'loaded' => [self::AMMO => 3]]), [$fit]);

        $this->assertTrue($result->conformant);
        $this->assertEquals([['section' => 'cargo', 'typeId' => self::AMMO, 'count' => 3]], $result->loaded);
    }

    public function testLoadedChargesBeyondTheRequirementAreNotCounted(): void
    {
        $fit = self::fit(1, [], ['cargo' => [self::AMMO => 2]]);

        $result = (new FitMatcher())->best(self::ship([], ['loaded' => [self::AMMO => 9]]), [$fit]);

        $this->assertTrue($result->conformant);
        $this->assertEquals([['section' => 'cargo', 'typeId' => self::AMMO, 'count' => 2]], $result->loaded);
    }

    public function testRequiredFourLoadedTenIsConformant(): void
    {
        $result = (new FitMatcher())->best(
            self::ship([], ['loaded' => [self::AMMO => 10]]),
            [self::fit(1, [], ['cargo' => [self::AMMO => 4]])],
        );

        $this->assertTrue($result->conformant);
        $this->assertSame([], $result->extra);
    }

    public function testAChargeTheFitDoesNotAskForLoadedIsIgnoredNotListedToRemove(): void
    {
        $result = (new FitMatcher())->best(
            self::ship(['low' => [100 => 1]], ['loaded' => [self::AMMO => 8]]),
            [self::fit(1, ['low' => [100 => 1]])],
        );

        $this->assertTrue($result->conformant);
        $this->assertSame([], $result->extra);
        $this->assertSame([], $result->loaded, 'not shown as an accepted difference either');
        $this->assertSame(0, $result->acceptedCount());
    }

    public function testAnotherChargeLoadedDoesNotCountAsTheCargoCharge(): void
    {
        $fit = self::fit(1, [], ['cargo' => [self::AMMO => 4]]);

        $result = (new FitMatcher())->best(self::ship([], ['loaded' => [self::AMMO + 1 => 4]]), [$fit]);

        $this->assertFalse($result->conformant);
        $this->assertSame([], $result->loaded);
    }

    public function testTechTwoRigFittedWhereTheFitWantsTechOne(): void
    {
        $result = (new FitMatcher(self::RIGS))->best(
            self::ship(['rig' => [self::RIG_T2 => 1]]),
            [self::fit(1, ['rig' => [self::RIG_T1 => 1]])],
        );

        $this->assertTrue($result->conformant);
        $this->assertSame([], $result->missing);
        $this->assertSame([], $result->extra);
        $this->assertEquals([['section' => 'rig', 'typeId' => self::RIG_T2, 'wantTypeId' => self::RIG_T1, 'shipTier' => 2, 'fitTier' => 1, 'count' => 1]], $result->rigTiers);
    }

    public function testTechOneRigFittedWhereTheFitWantsTechTwo(): void
    {
        $result = (new FitMatcher(self::RIGS))->best(
            self::ship(['rig' => [self::RIG_T1 => 2]]),
            [self::fit(1, ['rig' => [self::RIG_T2 => 2]])],
        );

        $this->assertTrue($result->conformant);
        $this->assertSame(1, $result->acceptedCount());
        $this->assertSame([2, 1, 2], [$result->rigTiers[0]['fitTier'], $result->rigTiers[0]['shipTier'], $result->rigTiers[0]['count']]);
    }

    public function testRigOfAnotherFamilyIsStillADifference(): void
    {
        $result = (new FitMatcher(self::RIGS))->best(
            self::ship(['rig' => [self::RIG_OTHER_T1 => 1]]),
            [self::fit(1, ['rig' => [self::RIG_T1 => 1]])],
        );

        $this->assertFalse($result->conformant);
        $this->assertEquals([['section' => 'rig', 'typeId' => self::RIG_T1, 'count' => 1]], $result->missing);
        $this->assertEquals([['section' => 'rig', 'typeId' => self::RIG_OTHER_T1, 'count' => 1]], $result->extra);
        $this->assertSame([], $result->rigTiers);
    }

    public function testRigTechDifferenceNeedsTheTierTableAndIsNeverAGeneralEquivalence(): void
    {
        $result = (new FitMatcher())->best(
            self::ship(['rig' => [self::RIG_T2 => 1]]),
            [self::fit(1, ['rig' => [self::RIG_T1 => 1]])],
        );

        $this->assertFalse($result->conformant);
        $this->assertSame([], $result->rigTiers);
    }

    public function testOtherModulesWithAnotherTypeIdStayDifferentEvenIfTheyLookLikeTechVariants(): void
    {
        // the same tier table, but the slot is not a rig slot
        $result = (new FitMatcher(self::RIGS))->best(
            self::ship(['low' => [self::RIG_T2 => 1]]),
            [self::fit(1, ['low' => [self::RIG_T1 => 1]])],
        );

        $this->assertFalse($result->conformant);
        $this->assertSame([], $result->rigTiers);
        $this->assertSame(2, $result->score);
    }

    public function testChargeSurplusIsAllowedWhenLoadedAndCargoTogetherExceedTheRequirement(): void
    {
        // required 4, loaded 4 plus 2 in cargo: nothing to remove, nothing short
        $result = (new FitMatcher())->best(
            self::ship([], ['cargo' => [self::AMMO => 2], 'loaded' => [self::AMMO => 4]]),
            [self::fit(1, [], ['cargo' => [self::AMMO => 4]])],
        );

        $this->assertTrue($result->conformant);
        $this->assertSame([], $result->extra);
        $this->assertSame([], $result->cargoMissing);
    }

    public function testChargeSurplusIsAllowedWhenOnlyLoaded(): void
    {
        $result = (new FitMatcher())->best(
            self::ship([], ['loaded' => [self::AMMO => 10]]),
            [self::fit(1, [], ['cargo' => [self::AMMO => 4]])],
        );

        $this->assertTrue($result->conformant);
        $this->assertSame([], $result->extra);
        $this->assertSame(0, $result->itemsToRemove());
    }

    public function testChargesBelowTheRequirementAreShortByTheRest(): void
    {
        // required 4, loaded 1 plus 2 in cargo = 3: one short
        $result = (new FitMatcher())->best(
            self::ship([], ['cargo' => [self::AMMO => 2], 'loaded' => [self::AMMO => 1]]),
            [self::fit(1, [], ['cargo' => [self::AMMO => 4]])],
        );

        $this->assertFalse($result->conformant);
        $this->assertEquals([['section' => 'cargo', 'typeId' => self::AMMO, 'count' => 1]], $result->cargoMissing);
    }

    public function testUnrequiredChargesInCargoAreNotAnExtra(): void
    {
        $result = (new FitMatcher())->best(
            self::ship([], ['cargo' => [self::AMMO + 5 => 50]]),
            [self::fit(1, [])],
        );

        $this->assertTrue($result->conformant);
        $this->assertSame([], $result->extra);
    }
}
