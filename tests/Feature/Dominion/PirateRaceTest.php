<?php

namespace OpenDominion\Tests\Feature\Dominion;

use OpenDominion\Calculators\Dominion\Actions\TrainingCalculator;
use OpenDominion\Calculators\Dominion\MilitaryCalculator;
use OpenDominion\Calculators\Dominion\PopulationCalculator;
use OpenDominion\Calculators\Dominion\ProductionCalculator;
use OpenDominion\Exceptions\GameException;
use OpenDominion\Helpers\BuildingHelper;
use OpenDominion\Helpers\RaceHelper;
use OpenDominion\Helpers\UnitHelper;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\DominionSpell;
use OpenDominion\Models\Race;
use OpenDominion\Models\Spell;
use OpenDominion\Services\Dominion\Actions\ConstructActionService;
use OpenDominion\Services\Dominion\Actions\InvadeActionService;
use OpenDominion\Services\Dominion\Actions\Military\TrainActionService;
use OpenDominion\Services\Dominion\AutomationService;
use OpenDominion\Services\Dominion\InvasionService;
use OpenDominion\Tests\AbstractTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class PirateRaceTest extends AbstractTestCase
{
    /** @var Dominion */
    protected $dominion;

    /** @var Race */
    protected $pirate;

    protected function setUp(): void
    {
        parent::setUp();

        $user = $this->createAndImpersonateUser();
        $round = $this->createRound('-7 days');
        $this->pirate = Race::where('key', 'pirate')->firstOrFail();

        $this->dominion = $this->createAndSelectDominionWithLegacyStats($user, $round, $this->pirate);
    }

    public function testHousingDisabledBlocksHomesAndBarracksForPiratesOnly(): void
    {
        $buildingHelper = app(BuildingHelper::class);
        $human = Race::where('key', 'human')->firstOrFail();

        $this->assertEqualsCanonicalizing(['home', 'barracks'], $buildingHelper->getDisabledBuildingTypes($this->pirate));
        $this->assertTrue($buildingHelper->isBuildingDisabled('home', $this->pirate));
        $this->assertTrue($buildingHelper->isBuildingDisabled('barracks', $this->pirate));
        $this->assertFalse($buildingHelper->isBuildingDisabled('dock', $this->pirate));
        $this->assertSame([], $buildingHelper->getDisabledBuildingTypes($human));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function disabledBuildingProvider(): array
    {
        return [
            'home' => ['building_home'],
            'barracks' => ['building_barracks'],
        ];
    }

    #[DataProvider('disabledBuildingProvider')]
    public function testConstructingADisabledBuildingIsRefused(string $buildingType): void
    {
        $this->giveBarrenLandAndResources();

        $this->expectException(GameException::class);

        app(ConstructActionService::class)->construct($this->dominion, [$buildingType => 1]);
    }

    public function testConstructingDocksIsAllowed(): void
    {
        $this->giveBarrenLandAndResources();

        app(ConstructActionService::class)->construct($this->dominion, ['building_dock' => 1]);

        $this->assertEquals(1, $this->dominion->queues()->where('resource', 'building_dock')->sum('amount'));
    }

    public function testStartingBuildingsRefuseDisabledBuildings(): void
    {
        $totalLand = app(\OpenDominion\Calculators\Dominion\LandCalculator::class)->getTotalLand($this->dominion);

        $this->expectException(GameException::class);

        app(AutomationService::class)->processStartingBuildings($this->dominion, [
            'building_home' => 1,
            'building_dock' => $totalLand - 1,
        ]);
    }

    public function testConstructionTableDisablesHomeAndBarracksInputs(): void
    {
        $buildingHelper = app(BuildingHelper::class);

        $html = view('partials.dominion.construction.table', [
            'selectedDominion' => $this->dominion,
            'landTypesBuildingTypes' => $buildingHelper->getBuildingTypesByRace($this->pirate),
            'buildingHelper' => $buildingHelper,
            'constructionCalculator' => app(\OpenDominion\Calculators\Dominion\Actions\ConstructionCalculator::class),
            'landCalculator' => app(\OpenDominion\Calculators\Dominion\LandCalculator::class),
            'queueService' => app(\OpenDominion\Services\Dominion\QueueService::class),
        ])->render();

        $this->assertMatchesRegularExpression('/name="construct\[building_home\]"[^>]*disabled/', $html);
        $this->assertMatchesRegularExpression('/name="construct\[building_barracks\]"[^>]*disabled/', $html);
        $this->assertDoesNotMatchRegularExpression('/name="construct\[building_dock\]"[^>]*disabled/', $html);
    }

    public function testBarrenWaterHousesExtraPopulation(): void
    {
        $populationCalculator = app(PopulationCalculator::class);
        $barrenWaterPopulation = $this->pirate->getPerkValue('barren_water_population');

        $this->dominion->land_water = 100;
        $this->dominion->building_home = 0;
        $this->dominion->building_dock = 0;
        $populationWithBarrenWater = $populationCalculator->getMaxPopulationRaw($this->dominion);

        // Building 10 docks trades 10 barren acres (5 + perk each) for 10 buildings (15 each)
        $this->dominion->building_dock = 10;
        $populationWithDocks = $populationCalculator->getMaxPopulationRaw($this->dominion);

        $this->assertGreaterThan(0, $barrenWaterPopulation);
        $this->assertEquals(10 * (5 + $barrenWaterPopulation - 15), $populationWithBarrenWater - $populationWithDocks);
    }

    public function testBarrenWaterPopulationDoesNotApplyToOtherBarrenLand(): void
    {
        $populationCalculator = app(PopulationCalculator::class);

        $populationBefore = $populationCalculator->getMaxPopulationRaw($this->dominion);
        $this->dominion->land_plain += 10;
        $populationAfter = $populationCalculator->getMaxPopulationRaw($this->dominion);

        $this->assertEquals(10 * 5, $populationAfter - $populationBefore);
    }

    public function testBoatProtectionIsReduced(): void
    {
        $this->dominion->building_dock = 100;
        $boatsProtectedPerDock = 2.25 + (0.05 * $this->dominion->round->daysInRound());
        $multiplier = 1 + $this->pirate->getPerkMultiplier('boat_protection');

        $this->assertLessThan(1, $multiplier);
        $this->assertEquals(
            rceil(100 * $boatsProtectedPerDock * $multiplier),
            app(MilitaryCalculator::class)->getBoatsProtected($this->dominion)
        );
    }

    public function testBoatProductionIsIncreased(): void
    {
        $this->assertEquals(
            1 + $this->pirate->getPerkMultiplier('boat_production'),
            app(ProductionCalculator::class)->getBoatProductionMultiplier($this->dominion)
        );
        $this->assertGreaterThan(1, app(ProductionCalculator::class)->getBoatProductionMultiplier($this->dominion));
    }

    public function testCaptainCostsBoatsAndIsLimitedByBoats(): void
    {
        $trainingCalculator = app(TrainingCalculator::class);
        $this->dominion->resource_boats = 3;
        $this->dominion->military_draftees = 100;

        $captainCosts = $trainingCalculator->getTrainingCostsPerUnit($this->dominion)['unit4'];

        $this->assertEquals(1, $captainCosts['boats']);
        $this->assertEquals(3, $trainingCalculator->getMaxTrainable($this->dominion)['unit4']);
        $this->assertArrayNotHasKey('boats', $trainingCalculator->getTrainingCostsPerUnit($this->dominion)['unit1']);
    }

    public function testTrainingCaptainsSpendsBoats(): void
    {
        $this->dominion->resource_boats = 3;
        $this->dominion->military_draftees = 100;

        $result = app(TrainActionService::class)->train($this->dominion, ['military_unit4' => 2]);

        $this->assertEquals(2, $result['data']['totalCosts']['boats']);
        $this->assertEquals(1, $this->dominion->resource_boats);
    }

    public function testTrainingCaptainsWithoutEnoughBoatsIsRefused(): void
    {
        $this->dominion->resource_boats = 1;
        $this->dominion->military_draftees = 100;

        $this->expectException(GameException::class);

        app(TrainActionService::class)->train($this->dominion, ['military_unit4' => 2]);
    }

    public function testUnitCostStringIncludesBoats(): void
    {
        $captain = $this->pirate->units->firstWhere('slot', 4);

        $this->assertStringContainsString('boat', app(UnitHelper::class)->getUnitCostString($captain));
    }

    public function testEveryPiratePerkHasADescription(): void
    {
        $raceHelper = app(RaceHelper::class);

        foreach ($this->pirate->perks as $perk) {
            $this->assertNotSame('', $raceHelper->getPerkDescriptionHtml($perk), $perk->key);
            $this->assertNotNull($raceHelper->getPerkDescriptionHtmlWithValue($perk), $perk->key);
        }
    }

    public function testBuccaneersCaptureTargetBoatsIgnoringDocks(): void
    {
        $target = $this->setUpInvasion(targetBoats: 50, targetDocks: 100);

        $invasionResult = $this->invade($target, [1 => 1000, 4 => 20000]);
        $expectedCaptured = $this->expectedBoatsCaptured($invasionResult, 1000);

        $this->assertTrue($invasionResult['result']['success']);
        $this->assertGreaterThan(0, $expectedCaptured);
        $this->assertEquals($expectedCaptured, $invasionResult['attacker']['boatsCaptured']);
        $this->assertEquals($expectedCaptured, $invasionResult['defender']['boatsLost']);
        $this->assertEquals(50 - $expectedCaptured, $target->resource_boats);
    }

    public function testBoatCaptureIsLimitedToTargetBoatsAtHome(): void
    {
        $target = $this->setUpInvasion(targetBoats: 4, targetDocks: 100);

        $invasionResult = $this->invade($target, [1 => 1000, 4 => 20000]);

        $this->assertEquals(4, $invasionResult['attacker']['boatsCaptured']);
        $this->assertEquals(0, $target->resource_boats);
    }

    public function testBoatCaptureIsCappedAtSixHoursOfTargetBoatProduction(): void
    {
        $target = $this->setUpInvasion(targetBoats: 50, targetDocks: 20);
        $maxCaptured = (int)rfloor(6 * app(ProductionCalculator::class)->getBoatProductionRaw($target));

        $invasionResult = $this->invade($target, [1 => 1000, 4 => 20000]);

        $this->assertGreaterThan($maxCaptured, $this->expectedBoatsCaptured($invasionResult, 1000));
        $this->assertEquals($maxCaptured, $invasionResult['attacker']['boatsCaptured']);
        $this->assertEquals(50 - $maxCaptured, $target->resource_boats);
    }

    public function testTargetsWithoutBoatProductionLoseNoBoats(): void
    {
        $target = $this->setUpInvasion(targetBoats: 50, targetDocks: 0);

        $invasionResult = $this->invade($target, [1 => 1000, 4 => 20000]);

        $this->assertTrue($invasionResult['result']['success']);
        $this->assertArrayNotHasKey('boatsCaptured', $invasionResult['attacker']);
        $this->assertEquals(50, $target->resource_boats);
    }

    public function testCapturedBoatsReturnWithTheArmy(): void
    {
        $target = $this->setUpInvasion(targetBoats: 50, targetDocks: 100);
        $boatsSent = (int)rfloor(1000 / app(MilitaryCalculator::class)->getBoatCapacity($this->dominion));

        $invasionResult = $this->invade($target, [1 => 1000, 4 => 20000]);

        $returningBoats = $this->dominion->queues()
            ->where('source', 'invasion')
            ->where('resource', 'resource_boats')
            ->sum('amount');

        $this->assertEquals($boatsSent + $invasionResult['attacker']['boatsCaptured'], $returningBoats);
    }

    public function testBlusteryGaleSpeedsUpUnitsButNotLand(): void
    {
        $invasionService = app(InvasionService::class);

        $this->assertEquals(12, $invasionService->getUnitReturnHoursForSlot($this->dominion, 1));

        DominionSpell::create([
            'dominion_id' => $this->dominion->id,
            'spell_id' => Spell::where('key', 'blustery_gale')->firstOrFail()->id,
            'duration' => 12,
        ]);
        $this->dominion->load('spells');

        $fasterReturn = $this->dominion->getSpellPerkValue('faster_return');

        $this->assertGreaterThan(0, $fasterReturn);
        $this->assertEquals(12 - $fasterReturn, $invasionService->getUnitReturnHoursForSlot($this->dominion, 1));
        $this->assertEquals(12 - $fasterReturn, $invasionService->getSlowestUnitReturnHours($this->dominion, [1 => 10]));
        $this->assertEquals(12, $invasionService->getResourceReturnHours($this->dominion));
    }

    /**
     * Boats are captured by the Buccaneers that survive the battle.
     *
     * @param array<string, mixed> $invasionResult
     */
    protected function expectedBoatsCaptured(array $invasionResult, int $buccaneersSent): int
    {
        $buccaneer = $this->pirate->units->firstWhere('slot', 1);
        $survivors = $buccaneersSent - ($invasionResult['attacker']['unitsLost'][1] ?? 0);

        return (int)rfloor($survivors * $buccaneer->getPerkValue('plunder_boats'));
    }

    protected function giveBarrenLandAndResources(): void
    {
        $this->dominion->land_water += 20;
        $this->dominion->land_hill += 20;
        $this->dominion->resource_platinum = 1000000;
        $this->dominion->resource_lumber = 1000000;
    }

    protected function setUpInvasion(int $targetBoats, int $targetDocks): Dominion
    {
        $this->dominion->land_plain = 2850;
        $this->dominion->military_unit1 = 1000;
        $this->dominion->military_unit2 = 100000;
        $this->dominion->military_unit4 = 20000;
        $this->dominion->resource_boats = 100;

        $targetRace = Race::where('key', 'lycanthrope')->firstOrFail();
        $target = $this->createDominionWithLegacyStats(
            $this->createUser(),
            $this->dominion->round,
            $targetRace,
            $this->createRealm($this->dominion->round, $targetRace->alignment)
        );
        $target->land_plain = 2850;
        $target->military_draftees = 0;
        $target->military_unit2 = 1000;
        $target->resource_boats = $targetBoats;
        $target->building_dock = $targetDocks;

        global $mockRandomChance;
        $mockRandomChance = false;

        return $target;
    }

    /**
     * @param array<int, int> $units
     * @return array<string, mixed>
     */
    protected function invade(Dominion $target, array $units): array
    {
        $invadeActionService = app(InvadeActionService::class);
        $invadeActionService->invade($this->dominion, $target, $units, false);

        $resultProperty = new \ReflectionProperty($invadeActionService, 'invasionResult');

        return $resultProperty->getValue($invadeActionService);
    }
}
