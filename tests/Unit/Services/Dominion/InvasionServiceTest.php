<?php

namespace OpenDominion\Tests\Unit\Services\Dominion;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use OpenDominion\Calculators\Dominion\MilitaryCalculator;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\Race;
use OpenDominion\Services\Dominion\InvasionService;
use OpenDominion\Tests\AbstractBrowserKitTestCase;

class InvasionServiceTest extends AbstractBrowserKitTestCase
{
    use DatabaseTransactions;

    protected InvasionService $invasionService;

    protected Dominion $dominion;

    protected int $boatCapacity;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dominion = $this->createDominionWithLegacyStats(
            $this->createAndImpersonateUser(),
            $this->createRound('last week'),
            Race::where('key', 'goblin')->firstOrFail()
        );

        $this->invasionService = app(InvasionService::class);
        $this->boatCapacity = app(MilitaryCalculator::class)->getBoatCapacity($this->dominion);
    }

    public function testPartlyFilledBoatIsNeeded(): void
    {
        $units = [3 => $this->boatCapacity + 1];

        $this->assertEquals(2, $this->invasionService->getBoatsNeeded($this->dominion, $units));
        $this->assertEquals([12 => 2], $this->invasionService->getBoatsNeededByReturnHours($this->dominion, $units));
    }

    public function testUnitsReturningAtDifferentTimesShareBoats(): void
    {
        $units = [3 => 1, 4 => 1];

        $boatsByReturnHours = $this->invasionService->getBoatsNeededByReturnHours($this->dominion, $units);

        $this->assertEqualsCanonicalizing([9, 12], array_keys($boatsByReturnHours));
        $this->assertEquals(1, array_sum($boatsByReturnHours));
        $this->assertEquals(1, $this->invasionService->getBoatsNeeded($this->dominion, $units));
    }

    public function testBoatsByReturnHoursAddUpToBoatsNeeded(): void
    {
        $units = [3 => $this->boatCapacity * 3 + 7, 4 => $this->boatCapacity * 2 + 11];

        $boatsNeeded = $this->invasionService->getBoatsNeeded($this->dominion, $units);

        $this->assertEquals(6, $boatsNeeded);
        $this->assertEquals($boatsNeeded, array_sum($this->invasionService->getBoatsNeededByReturnHours($this->dominion, $units)));
    }

    public function testUnitsThatDoNotNeedBoatsAreIgnored(): void
    {
        $this->assertEquals(0, $this->invasionService->getBoatsNeeded($this->dominion, []));
        $this->assertEquals(0, $this->invasionService->getBoatsNeeded($this->dominion, [3 => 0]));
    }

    public function testHasEnoughBoatsNeedsTheBoatsNeeded(): void
    {
        $units = [3 => $this->boatCapacity + 1];

        $this->dominion->resource_boats = 1.9;
        $this->assertFalse($this->invasionService->hasEnoughBoats($this->dominion, $units));

        $this->dominion->resource_boats = 2;
        $this->assertTrue($this->invasionService->hasEnoughBoats($this->dominion, $units));
    }
}
