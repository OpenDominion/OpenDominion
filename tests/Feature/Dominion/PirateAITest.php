<?php

namespace OpenDominion\Tests\Feature\Dominion;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use OpenDominion\Calculators\Dominion\Actions\TrainingCalculator;
use OpenDominion\Calculators\Dominion\LandCalculator;
use OpenDominion\Calculators\Dominion\MilitaryCalculator;
use OpenDominion\Factories\DominionFactory;
use OpenDominion\Helpers\AIHelper;
use OpenDominion\Helpers\BuildingHelper;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\Race;
use OpenDominion\Models\Realm;
use OpenDominion\Models\Round;
use OpenDominion\Services\Dominion\AIService;
use OpenDominion\Services\Dominion\QueueService;
use OpenDominion\Services\RoundPerkService;
use OpenDominion\Tests\AbstractBrowserKitTestCase;

class PirateAITest extends AbstractBrowserKitTestCase
{
    use DatabaseTransactions;

    protected AIHelper $aiHelper;

    protected AIService $aiService;

    protected LandCalculator $landCalculator;

    protected QueueService $queueService;

    protected Round $round;

    protected Realm $graveyard;

    protected Race $pirate;

    protected Dominion $pirateBot;

    protected function setUp(): void
    {
        parent::setUp();

        global $mockRandomChance;
        $mockRandomChance = false;

        // Actions are refused during the first seconds of each hour (tick), so never run these at :00
        request()->server->set('REQUEST_TIME', now()->setMinute(30)->timestamp);

        $this->aiHelper = $this->app->make(AIHelper::class);
        $this->aiService = $this->app->make(AIService::class);
        $this->landCalculator = $this->app->make(LandCalculator::class);
        $this->queueService = $this->app->make(QueueService::class);

        $this->round = $this->createRound('-7 days');
        $this->round->update(['mixed_alignment' => true]);

        $this->graveyard = Realm::create([
            'round_id' => $this->round->id,
            'alignment' => 'neutral',
            'number' => 0,
            'name' => 'The Graveyard',
        ]);

        $this->pirate = Race::where('name', 'Pirate')->firstOrFail();
        $this->pirateBot = $this->app->make(DominionFactory::class)->createRandomNonPlayer($this->graveyard, $this->pirate, 1000);
        $this->pirateBot->queues()->delete();
        $this->pirateBot->update([
            'ai_enabled' => true,
            'ai_config' => $this->aiHelper->generateAttackerConfig($this->pirate),
            'military_draftees' => 0,
            'military_unit1' => 0,
            'military_unit2' => 0,
            'military_unit3' => 0,
            'military_unit4' => 0,
            'resource_platinum' => 10000000,
            'resource_lumber' => 10000000,
            'resource_ore' => 10000000,
        ]);
        $this->pirateBot->refresh();
    }

    protected function tearDown(): void
    {
        global $mockRandomChance;
        $mockRandomChance = null;

        parent::tearDown();
    }

    /**
     * A fixed build plan in the shape generated for races housed on barren water.
     *
     * @return array<int, array{land_type: string, building: string, amount: float|int}>
     */
    protected function barrenWaterBuild(): array
    {
        return [
            ['land_type' => 'forest', 'building' => 'lumberyard', 'amount' => 0.035],
            ['land_type' => 'swamp', 'building' => 'tower', 'amount' => 0.05],
            ['land_type' => 'mountain', 'building' => 'ore_mine', 'amount' => 0.06],
            ['land_type' => 'plain', 'building' => 'smithy', 'amount' => 0.18],
            ['land_type' => 'water', 'building' => 'dock', 'amount' => 0.3],
            ['land_type' => 'cavern', 'building' => 'diamond_mine', 'amount' => 100],
            ['land_type' => 'water', 'building' => AIHelper::BARREN, 'amount' => 0.6],
            ['land_type' => 'water', 'building' => 'shipyard', 'amount' => -1],
            ['land_type' => 'water', 'building' => 'dock', 'amount' => -1],
        ];
    }

    /**
     * Sets the pirate's land and buildings, with every building in the plan at its target except docks, and the given
     * barren land on top. Peasants stay well below jobs unless given.
     *
     * @param array<string, int> $barren
     */
    protected function setLand(int $docks, array $barren, int $peasants = 5000): void
    {
        $buildings = array_fill_keys(
            array_map(fn (string $building) => "building_{$building}", $this->app->make(BuildingHelper::class)->getBuildingTypes()),
            0
        );
        $buildings = array_merge($buildings, [
            'building_lumberyard' => 35,
            'building_tower' => 50,
            'building_ore_mine' => 60,
            'building_smithy' => 180,
            'building_diamond_mine' => 100,
            'building_dock' => $docks,
        ]);

        $this->pirateBot->update(array_merge($buildings, [
            'land_forest' => 35 + ($barren['forest'] ?? 0),
            'land_swamp' => 50 + ($barren['swamp'] ?? 0),
            'land_mountain' => 60 + ($barren['mountain'] ?? 0),
            'land_plain' => 180 + ($barren['plain'] ?? 0),
            'land_cavern' => 100 + ($barren['cavern'] ?? 0),
            'land_hill' => $barren['hill'] ?? 0,
            'land_water' => $docks + ($barren['water'] ?? 0),
            'peasants' => $peasants,
            'ai_config' => array_merge($this->pirateBot->ai_config, ['build' => $this->barrenWaterBuild()]),
        ]));
        $this->pirateBot->refresh();
    }

    protected function constructBuildings(): void
    {
        $totalLand = $this->landCalculator->getTotalLandIncoming($this->pirateBot);
        $this->aiService->constructBuildings($this->pirateBot, $this->pirateBot->ai_config, $totalLand);
        $this->pirateBot->refresh();
    }

    protected function constructing(string $building): int
    {
        return $this->queueService->getConstructionQueueTotalByResource($this->pirateBot, "building_{$building}");
    }

    protected function enableShipyards(): void
    {
        $this->app->make(RoundPerkService::class)->create($this->round, ['key' => 'enable_building', 'value' => 'shipyard']);
        $this->pirateBot->round->load('perks');
    }

    public function testSpawnRunsDocksAndBarrenWaterInsteadOfFarmsAndHomes(): void
    {
        $dominion = $this->app->make(DominionFactory::class)->createRandomNonPlayer($this->graveyard, $this->pirate, 600);
        $barrenLand = $this->landCalculator->getBarrenLandByLandType($dominion);

        $this->assertEquals(600, $this->landCalculator->getTotalLand($dominion));
        $this->assertEquals(0, $dominion->building_farm);
        $this->assertEquals(0, $dominion->building_home);
        $this->assertEquals(180, $dominion->building_dock);
        $this->assertGreaterThan(0, $barrenLand['water']);
        $this->assertEquals($barrenLand['water'], array_sum($barrenLand));
    }

    public function testOtherRacesStillSpawnWithFarmsAndHomesAndNoBarrenLand(): void
    {
        $human = Race::where('name', 'Human')->firstOrFail();
        $dominion = $this->app->make(DominionFactory::class)->createRandomNonPlayer($this->graveyard, $human, 600);

        $this->assertGreaterThan(0, $dominion->building_farm);
        $this->assertGreaterThan(0, $dominion->building_home);
        $this->assertEquals(0, $dominion->building_dock);
        $this->assertEquals(0, $this->landCalculator->getTotalBarrenLand($dominion));
    }

    public function testCaptainsOnlyUseBoatsBuccaneersDoNotNeed(): void
    {
        $boatCapacity = $this->app->make(MilitaryCalculator::class)->getBoatCapacity($this->pirateBot);
        $this->pirateBot->update([
            'military_unit1' => 100 * $boatCapacity,
            'military_draftees' => 100000,
            'resource_boats' => 130,
            'resource_platinum' => 1000000,
        ]);
        $costs = $this->app->make(TrainingCalculator::class)->getTrainingCostsPerUnit($this->pirateBot->refresh());

        $this->aiService->trainOffense($this->pirateBot, $this->pirateBot->ai_config['offense']);
        $this->pirateBot->refresh();

        $captains = $this->queueService->getTrainingQueueTotalByResource($this->pirateBot, 'military_unit4');
        $buccaneers = $this->queueService->getTrainingQueueTotalByResource($this->pirateBot, 'military_unit1');
        $this->assertEquals(30, $captains);
        $this->assertEquals(100, $this->pirateBot->resource_boats);
        $this->assertEquals((int) floor((1000000 - $captains * $costs['unit4']['platinum']) / $costs['unit1']['platinum']), $buccaneers);
    }

    public function testNoCaptainsAreTrainedWithoutSpareBoats(): void
    {
        $boatCapacity = $this->app->make(MilitaryCalculator::class)->getBoatCapacity($this->pirateBot);
        $this->pirateBot->update([
            'military_unit1' => 100 * $boatCapacity,
            'military_draftees' => 100000,
            'resource_boats' => 100,
            'resource_platinum' => 1000000,
        ]);

        $this->aiService->trainOffense($this->pirateBot->refresh(), $this->pirateBot->ai_config['offense']);
        $this->pirateBot->refresh();

        $this->assertEquals(0, $this->queueService->getTrainingQueueTotalByResource($this->pirateBot, 'military_unit4'));
        $this->assertGreaterThan(0, $this->queueService->getTrainingQueueTotalByResource($this->pirateBot, 'military_unit1'));
        $this->assertEquals(100, $this->pirateBot->resource_boats);
    }

    public function testBuccaneersInTrainingAndReturningReserveBoats(): void
    {
        $boatCapacity = $this->app->make(MilitaryCalculator::class)->getBoatCapacity($this->pirateBot);
        $this->pirateBot->update([
            'military_unit1' => 50 * $boatCapacity,
            'resource_boats' => 120,
        ]);
        $this->queueService->queueResources('training', $this->pirateBot, ['military_unit1' => 30 * $boatCapacity], 9);
        $this->queueService->queueResources('invasion', $this->pirateBot, [
            'military_unit1' => 20 * $boatCapacity,
            'resource_boats' => 15,
        ], 12);
        $this->pirateBot->refresh();

        // 100 boats needed, 15 of them on their way back
        $this->assertEquals(120 - 85, $this->aiService->getSpareBoats($this->pirateBot));

        $this->pirateBot->update(['resource_boats' => 50]);
        $this->assertEquals(0, $this->aiService->getSpareBoats($this->pirateBot->refresh()));
    }

    public function testCaptainsSailWithoutBoats(): void
    {
        $this->pirateBot->update([
            'military_unit1' => 3000,
            'military_unit4' => 500,
            'resource_boats' => 10,
        ]);
        $boatCapacity = $this->app->make(MilitaryCalculator::class)->getBoatCapacity($this->pirateBot);

        $this->assertEquals([1 => 10 * $boatCapacity, 4 => 500], $this->aiService->getAvailableOffensiveUnits($this->pirateBot->refresh()));
    }

    public function testConstructionKeepsWaterBarrenUpToItsShare(): void
    {
        $this->setLand(250, ['water' => 325]);

        $this->constructBuildings();

        // Docks reach 30%, the rest of the water stays barren since water is under 60%
        $this->assertEquals(50, $this->constructing('dock'));
        $this->assertEquals(0, $this->constructing('shipyard'));
        $this->assertEquals(275, $this->landCalculator->getBarrenLandByLandType($this->pirateBot)['water']);
    }

    public function testWaterBeyondItsShareBecomesDocksWhileShipyardsAreDisabled(): void
    {
        // 1,100 acres: docks reach 330, 330 more water stays barren and the last 15 acres of water become docks
        $this->setLand(250, ['water' => 425]);

        $this->constructBuildings();

        $this->assertEquals(80 + 15, $this->constructing('dock'));
        $this->assertEquals(0, $this->constructing('shipyard'));
        $this->assertEquals(330, $this->landCalculator->getBarrenLandByLandType($this->pirateBot)['water']);
    }

    public function testWaterBeyondItsShareBecomesShipyardsWhenEnabled(): void
    {
        $this->enableShipyards();
        $this->setLand(250, ['water' => 425]);

        $this->constructBuildings();

        $this->assertEquals(80, $this->constructing('dock'));
        $this->assertEquals(15, $this->constructing('shipyard'));
        $this->assertEquals(330, $this->landCalculator->getBarrenLandByLandType($this->pirateBot)['water']);
    }

    public function testUnemploymentReleasesBarrenWaterForJobBuildings(): void
    {
        // 675 job buildings plus 50 docks about to be built employ 14,500; 2,000 more peasants need 100 buildings
        $this->setLand(250, ['water' => 325], 16500);

        $this->constructBuildings();

        $this->assertEquals(50 + 75, $this->constructing('dock'));
        $this->assertEquals(200, $this->landCalculator->getBarrenLandByLandType($this->pirateBot)['water']);
    }

    public function testRezonesSurplusLandToWaterUnderItsShare(): void
    {
        $this->setLand(300, ['water' => 175, 'plain' => 100]);

        $totalLand = $this->landCalculator->getTotalLandIncoming($this->pirateBot);
        $this->aiService->rezoneForBuildPlan($this->pirateBot, $this->pirateBot->ai_config, $totalLand);
        $this->pirateBot->refresh();

        $barrenLand = $this->landCalculator->getBarrenLandByLandType($this->pirateBot);
        $this->assertEquals(0, $barrenLand['plain']);
        $this->assertEquals(275, $barrenLand['water']);
    }

    public function testBarrenWaterUpToItsShareIsNotRezoned(): void
    {
        $this->setLand(300, ['water' => 300]);

        $totalLand = $this->landCalculator->getTotalLandIncoming($this->pirateBot);
        $this->aiService->rezoneForBuildPlan($this->pirateBot, $this->pirateBot->ai_config, $totalLand);
        $this->pirateBot->refresh();

        $this->assertEquals(300, $this->landCalculator->getBarrenLandByLandType($this->pirateBot)['water']);
    }

    public function testExplorersExploreWaterUpToItsShare(): void
    {
        $this->setLand(300, ['water' => 200]);
        $this->pirateBot->update(['military_draftees' => 10000, 'military_unit3' => 10000, 'morale' => 100]);

        $totalLand = $this->landCalculator->getTotalLandIncoming($this->pirateBot->refresh());
        $this->aiService->exploreLand($this->pirateBot, $this->pirateBot->ai_config, $totalLand);
        $this->pirateBot->refresh();

        $incoming = $this->queueService->getExplorationQueueTotal($this->pirateBot);
        $this->assertGreaterThan(0, $incoming);
        $this->assertEquals($incoming, $this->queueService->getExplorationQueueTotalByResource($this->pirateBot, 'land_water'));
    }
}
