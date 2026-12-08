<?php

namespace OpenDominion\Tests\Feature\Dominion;

use DB;
use OpenDominion\Calculators\Dominion\Actions\ExplorationCalculator;
use OpenDominion\Calculators\Dominion\LandCalculator;
use OpenDominion\Calculators\Dominion\MilitaryCalculator;
use OpenDominion\Calculators\Dominion\RelicCalculator;
use OpenDominion\Calculators\Dominion\ShipCalculator;
use OpenDominion\Exceptions\GameException;
use OpenDominion\Helpers\BuildingHelper;
use OpenDominion\Mappers\Dominion\InfoMapper;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\DominionSpell;
use OpenDominion\Models\Race;
use OpenDominion\Models\Relic;
use OpenDominion\Models\Round;
use OpenDominion\Models\Spell;
use OpenDominion\Services\Dominion\Actions\ConstructActionService;
use OpenDominion\Services\Dominion\Actions\InvadeActionService;
use OpenDominion\Services\Dominion\Actions\ShipActionService;
use OpenDominion\Services\Dominion\QueueService;
use OpenDominion\Services\Dominion\TickService;
use OpenDominion\Services\RoundPerkService;
use OpenDominion\Tests\AbstractTestCase;

class ShipyardTest extends AbstractTestCase
{
    protected Round $round;

    protected Dominion $dominion;

    protected ShipCalculator $shipCalculator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->round = $this->createRound('-5 days');
        $this->dominion = $this->createDominionWithLegacyStats(
            $this->createAndImpersonateUser(),
            $this->round,
            Race::where('key', 'vampire')->firstOrFail()
        );
        $this->dominion->protection_ticks_remaining = 0;
        $this->dominion->land_swamp = 2850;
        $this->dominion->save();

        $this->shipCalculator = app(ShipCalculator::class);

        global $mockRandomChance;
        $mockRandomChance = false;
    }

    public function testShipyardsAreDisabledByDefault(): void
    {
        $buildingHelper = app(BuildingHelper::class);

        $this->assertTrue($buildingHelper->isDisabledByDefault('shipyard'));
        $this->assertFalse($this->shipCalculator->isEnabled($this->dominion));
        $this->assertFalse($this->shipCalculator->showShips($this->dominion));

        $this->dominion->land_water += 20;
        $this->dominion->resource_platinum = 1000000;
        $this->dominion->resource_lumber = 1000000;

        $this->expectException(GameException::class);
        $this->expectExceptionMessage($buildingHelper->getBuildingName('shipyard'));

        app(ConstructActionService::class)->construct($this->dominion, ['building_shipyard' => 1]);
    }

    public function testEnableBuildingPerkAllowsShipyards(): void
    {
        $this->enableShipyards();

        $this->assertTrue($this->shipCalculator->isEnabled($this->dominion));
        $this->assertTrue($this->shipCalculator->showShips($this->dominion));
        $this->assertContains('shipyard', app(BuildingHelper::class)->getConstructableBuildingTypesByRace($this->dominion)['water']);
    }

    public function testShipsReadiedStayUsableWhenShipyardsAreDisabled(): void
    {
        $this->dominion->resource_ships = 1;

        $this->assertFalse($this->shipCalculator->isEnabled($this->dominion));
        $this->assertTrue($this->shipCalculator->showShips($this->dominion));
    }

    public function testShipyardsReadyShipsEachTick(): void
    {
        $this->setShips(shipyards: 40, ships: 0);

        $this->tick();

        $this->assertEqualsWithDelta(1.0, $this->dominion->resource_ships, 0.0001);
        $this->assertEqualsWithDelta(1.0, $this->dominion->stat_total_ship_production, 0.0001);
    }

    public function testShipProductionStopsAtOneShipPerShipyard(): void
    {
        $this->setShips(shipyards: 40, ships: 39.5);

        $this->tick();
        $this->assertEqualsWithDelta(40, $this->dominion->resource_ships, 0.0001);

        $this->tick();
        $this->assertEqualsWithDelta(40, $this->dominion->resource_ships, 0.0001);
    }

    public function testShipyardsBeyondTheLandCapReadyNoShips(): void
    {
        $totalLand = app(LandCalculator::class)->getTotalLand($this->dominion);
        $this->setShips(shipyards: $totalLand, ships: 0);

        $this->assertEqualsWithDelta($totalLand / 200, $this->shipCalculator->getShipsReadiedPerHour($this->dominion), 0.0001);

        $this->tick();

        $this->assertEqualsWithDelta($totalLand / 200, $this->dominion->resource_ships, 0.0001);
    }

    public function testShipsAtHomeStopAtTheLandCap(): void
    {
        $totalLand = app(LandCalculator::class)->getTotalLand($this->dominion);
        $maxShips = (int)floor($totalLand * ShipCalculator::MAX_SHIPYARD_PERCENTAGE / 100);
        $this->setShips(shipyards: $totalLand, ships: $maxShips - 0.5);

        $this->assertEquals($maxShips, $this->shipCalculator->getMaxShips($this->dominion));

        $this->tick();
        $this->assertEqualsWithDelta($maxShips, $this->dominion->resource_ships, 0.0001);

        $this->tick();
        $this->assertEqualsWithDelta($maxShips, $this->dominion->resource_ships, 0.0001);
    }

    public function testShipsAwayDoNotCountTowardTheCap(): void
    {
        $this->setShips(shipyards: 50, ships: 50);

        $this->sendExpedition(25);
        $this->tick();

        $this->assertEqualsWithDelta(25 + 50 * ShipCalculator::PRODUCTION_PER_SHIPYARD, $this->dominion->resource_ships, 0.0001);
        $this->assertEquals(25, $this->shipCalculator->getShipsOnExpedition($this->dominion));
    }

    public function testShipsAtHomeRefillToTheCapWhileShipsAreAway(): void
    {
        $this->setShips(shipyards: 50, ships: 50);
        $this->sendExpedition(5);

        for ($i = 0; $i < 6; $i++) {
            $this->tick();
        }

        $this->assertEqualsWithDelta(50, $this->dominion->resource_ships, 0.0001);
        $this->assertEquals(5, $this->shipCalculator->getShipsOnExpedition($this->dominion));
        $this->assertEquals(0, $this->shipCalculator->getShipsReadiedPerHour($this->dominion));
    }

    public function testShipsAtWarDoNotCountTowardTheCap(): void
    {
        $this->setShips(shipyards: 100, ships: 100);

        $this->invade(ships: 60);
        $this->dominion->load('queues');
        $this->assertEquals(60, $this->shipCalculator->getShipsAtWar($this->dominion));

        $this->tick();

        $this->assertEqualsWithDelta(40 + 100 * ShipCalculator::PRODUCTION_PER_SHIPYARD, $this->dominion->resource_ships, 0.0001);
    }

    public function testShipsDoNotReturnFromExpeditions(): void
    {
        $this->setShips(shipyards: 50, ships: 50);
        $this->sendExpedition(25);

        $ticks = 0;
        while ($this->shipCalculator->getShipsOnExpedition($this->dominion) > 0 && $ticks < 20) {
            $this->tick();
            $this->assertLessThanOrEqual(50, $this->dominion->resource_ships);
            $ticks++;
        }

        $this->assertEquals(0, app(QueueService::class)->getExpeditionQueueTotal($this->dominion));
        $this->assertEqualsWithDelta(
            25 + $ticks * 50 * ShipCalculator::PRODUCTION_PER_SHIPYARD,
            $this->dominion->resource_ships,
            0.0001,
            'Ships sent out must not be added back'
        );
        $this->assertTrue(
            $this->dominion->notifications->contains(fn ($notification) => $notification->data['type'] === 'expedition_completed')
        );
    }

    public function testExpeditionSendsWholeShipsAway(): void
    {
        $this->setShips(shipyards: 20, ships: 12.5);

        $result = $this->sendExpedition(10);

        $this->assertEquals(10, $result['data']['ships']);
        $this->assertEqualsWithDelta(2.5, $this->dominion->resource_ships, 0.0001);
        $this->assertDatabaseHas('dominion_queue', [
            'dominion_id' => $this->dominion->id,
            'source' => 'expedition',
            'resource' => 'resource_ships',
            'hours' => ShipCalculator::EXPEDITION_HOURS,
            'amount' => 10,
        ]);
    }

    public function testExpeditionFindsATreasureMapAsItSetsSail(): void
    {
        config(['relics.sources.treasure_maps' => true]);
        $this->setShips(shipyards: 20, ships: 5);
        $expectedRarity = app(RelicCalculator::class)->getFinderRarity($this->dominion);

        $result = $this->sendExpedition(1);

        $map = Relic::findOrFail($result['data']['treasureMapId']);
        $this->assertTrue($map->isTreasureMap());
        $this->assertEquals($this->dominion->id, $map->dominion_id);
        $this->assertEquals(Relic::SOURCE_EXPEDITION, $map->source);
        $this->assertEquals($expectedRarity, $map->rarity);
        $this->assertEquals(Relic::MAP_STATUS_UNSTARTED, $map->mapStatus());
    }

    public function testExpeditionFindsNoTreasureMapWhenMapsAreOff(): void
    {
        config(['relics.sources.treasure_maps' => false]);
        $this->setShips(shipyards: 20, ships: 5);

        $result = $this->sendExpedition(1);

        $this->assertNull($result['data']['treasureMapId']);
        $this->assertEquals(0, $this->dominion->relics()->count());
    }

    public function testExpeditionWithAFullInventoryFindsNothingButStillSails(): void
    {
        config(['relics.sources.treasure_maps' => true]);
        $this->setShips(shipyards: 20, ships: 5);
        Relic::factory()->ownedBy($this->dominion)->count(config('relics.inventory_cap'))->create();

        $result = $this->sendExpedition(1);

        $this->assertNull($result['data']['treasureMapId']);
        $this->assertEquals(1, $this->shipCalculator->getShipsOnExpedition($this->dominion));
    }

    public function testExpeditionFillingTheInventoryTurnsSearchOff(): void
    {
        config(['relics.sources.treasure_maps' => true]);
        $this->setShips(shipyards: 20, ships: 5);
        Relic::factory()->ownedBy($this->dominion)->count(config('relics.inventory_cap') - 1)->create();
        $this->dominion->settings = ['relics' => ['search_intensity' => 2]];
        $this->dominion->save();

        $result = $this->sendExpedition(1);

        $this->assertNotNull($result['data']['treasureMapId']);
        $this->assertEquals(0, $this->dominion->fresh()->getSetting('relics.search_intensity'));
    }

    public function testExpeditionRefusesMoreShipsThanReadied(): void
    {
        $this->setShips(shipyards: 20, ships: 12.5);

        $this->expectException(GameException::class);

        $this->sendExpedition(13);
    }

    public function testOnlyOneExpeditionCanBeAtSea(): void
    {
        $this->setShips(shipyards: 20, ships: 10);
        $this->sendExpedition(5);

        try {
            $this->sendExpedition(5);
            $this->fail('A second expedition should not set sail');
        } catch (GameException $e) {
            $this->assertEquals(5, $this->shipCalculator->getShipsOnExpedition($this->dominion));
            $this->assertEqualsWithDelta(5, $this->dominion->fresh()->resource_ships, 0.0001);
        }
    }

    public function testAnotherExpeditionCanSailOnceTheLastReturns(): void
    {
        $this->setShips(shipyards: 20, ships: 10);
        $this->sendExpedition(5);
        DB::table('dominion_queue')->where('dominion_id', $this->dominion->id)->where('source', 'expedition')->delete();
        $this->dominion->load('queues');

        $result = $this->sendExpedition(5);

        $this->assertEquals(5, $result['data']['ships']);
    }

    public function testExplorePageDisablesSailingWhileAnExpeditionIsAtSea(): void
    {
        $this->setShips(shipyards: 20, ships: 10);
        $this->sendExpedition(5);
        $this->selectDominion($this->dominion);

        $html = $this->get(route('dominion.explore'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<button type="submit"[^>]*\sdisabled>Set Sail<\/button>/', $html);
    }

    public function testExpeditionRefusesZeroShips(): void
    {
        $this->setShips(shipyards: 20, ships: 12.5);

        $this->expectException(GameException::class);

        $this->sendExpedition(0);
    }

    public function testShipsOnExpeditionReduceExplorePlatinumCost(): void
    {
        $explorationCalculator = app(ExplorationCalculator::class);
        $totalLand = app(LandCalculator::class)->getTotalLand($this->dominion);
        $ships = (int)floor($totalLand * 0.05);
        $this->setShips(shipyards: $ships, ships: $ships);

        $multiplierBefore = $explorationCalculator->getPlatinumCostMultiplier($this->dominion);
        $this->sendExpedition($ships);

        $expectedReduction = $ships / $totalLand * ShipCalculator::EXPLORE_DISCOUNT_PER_SHIP_PERCENT;
        $this->assertEqualsWithDelta($expectedReduction, $this->shipCalculator->getExplorePlatinumCostReduction($this->dominion), 0.0001);
        $this->assertEqualsWithDelta($multiplierBefore - $expectedReduction, $explorationCalculator->getPlatinumCostMultiplier($this->dominion), 0.0001);
    }

    public function testExplorePlatinumCostReductionIsCapped(): void
    {
        $totalLand = app(LandCalculator::class)->getTotalLand($this->dominion);
        app(QueueService::class)->queueResources('expedition', $this->dominion, ['resource_ships' => $totalLand], 12);
        $this->dominion->load('queues');

        $this->assertEquals(ShipCalculator::MAX_EXPLORE_DISCOUNT, $this->shipCalculator->getExplorePlatinumCostReduction($this->dominion));
    }

    public function testShipsSentAddOffensivePowerUpToTheCap(): void
    {
        $militaryCalculator = app(MilitaryCalculator::class);
        $totalLand = app(LandCalculator::class)->getTotalLand($this->dominion);
        $baseMultiplier = $militaryCalculator->getOffensivePowerMultiplier($this->dominion);

        $this->dominion->shipsSent = (int)round($totalLand * 0.05);
        $expectedBonus = $this->dominion->shipsSent / $totalLand * ShipCalculator::OFFENSE_PER_SHIP_PERCENT;
        $this->assertEqualsWithDelta($baseMultiplier + $expectedBonus, $militaryCalculator->getOffensivePowerMultiplier($this->dominion), 0.0001);

        $this->dominion->shipsSent = $totalLand;
        $this->assertEqualsWithDelta($baseMultiplier + ShipCalculator::MAX_OFFENSE, $militaryCalculator->getOffensivePowerMultiplier($this->dominion), 0.0001);
    }

    public function testOffenseSimulatorUsesShipsPercentage(): void
    {
        $militaryCalculator = app(MilitaryCalculator::class);

        $this->dominion->calc = ['tech_offense' => 0];
        $baseMultiplier = $militaryCalculator->getOffensivePowerMultiplier($this->dominion);

        $this->dominion->calc = ['tech_offense' => 0, 'ships_percent' => 4];
        $this->assertEqualsWithDelta($baseMultiplier + 0.08, $militaryCalculator->getOffensivePowerMultiplier($this->dominion), 0.0001);

        $this->dominion->calc = ['tech_offense' => 0, 'ships_percent' => 50];
        $this->assertEqualsWithDelta($baseMultiplier + ShipCalculator::MAX_OFFENSE, $militaryCalculator->getOffensivePowerMultiplier($this->dominion), 0.0001);
    }

    public function testInvadingWithShipsUsesThemAndBringsBackCargo(): void
    {
        $this->setShips(shipyards: 100, ships: 100);

        $result = $this->invade(ships: 60);

        $this->assertTrue($result['result']['success'], 'Fixture assumption: the invasion lands');
        $this->assertEquals(60, $result['attacker']['shipsSent']);
        $this->assertEquals(60 * ShipCalculator::CARGO['ore'], $result['attacker']['shipsCargo']['resource_ore']);
        $this->assertEqualsWithDelta(40, $this->dominion->resource_ships, 0.0001);
        $this->assertEquals(0, $this->dominion->shipsSent);

        $this->assertQueued('resource_ships', 60, ShipCalculator::RETURN_HOURS);
        $this->assertQueued('resource_ore', 60 * ShipCalculator::CARGO['ore'], ShipCalculator::RETURN_HOURS);
        $this->assertQueued('resource_lumber', 60 * ShipCalculator::CARGO['lumber'], ShipCalculator::RETURN_HOURS);
        $this->assertQueued('resource_gems', 60 * ShipCalculator::CARGO['gems'], ShipCalculator::RETURN_HOURS);
    }

    public function testShipsReturnFasterWithFasterReturnSpells(): void
    {
        $this->setShips(shipyards: 100, ships: 100);
        DominionSpell::create([
            'dominion_id' => $this->dominion->id,
            'spell_id' => Spell::where('key', 'blustery_gale')->firstOrFail()->id,
            'duration' => 12,
        ]);
        $this->dominion->load('spells');

        $returnHours = ShipCalculator::RETURN_HOURS - $this->dominion->getSpellPerkValue('faster_return');
        $this->assertLessThan(ShipCalculator::RETURN_HOURS, $returnHours, 'Fixture assumption: the spell speeds up returns');

        $this->invade(ships: 10);

        $this->assertQueued('resource_ships', 10, $returnHours);
        $this->assertQueued('resource_ore', 10 * ShipCalculator::CARGO['ore'], $returnHours);
    }

    public function testShipsAddOffensivePowerToTheInvasion(): void
    {
        $this->setShips(shipyards: 100, ships: 100);

        $withoutShips = $this->invade(ships: 0, target: $this->createTarget());
        $withShips = $this->invade(ships: 60, target: $this->createTarget());

        $this->assertArrayNotHasKey('shipsSent', $withoutShips['attacker']);
        $this->assertGreaterThan($withoutShips['attacker']['op'], $withShips['attacker']['op']);
    }

    public function testFailedInvasionUsesShipsWithoutCargo(): void
    {
        $this->setShips(shipyards: 100, ships: 100);

        $result = $this->invade(ships: 30, targetDefenders: 22000);

        $this->assertFalse($result['result']['success'], 'Fixture assumption: the invasion fails');
        $this->assertEquals(30, $result['attacker']['shipsSent']);
        $this->assertArrayNotHasKey('shipsCargo', $result['attacker']);
        $this->assertEqualsWithDelta(70, $this->dominion->resource_ships, 0.0001);
        $this->assertQueued('resource_ships', 30, ShipCalculator::RETURN_HOURS);
        $this->assertEquals(0, app(QueueService::class)->getInvasionQueueTotalByResource($this->dominion->fresh(), 'resource_gems'));
    }

    public function testInvadingWithMoreShipsThanReadiedIsRefused(): void
    {
        $this->setShips(shipyards: 10, ships: 9.9);

        try {
            $this->invade(ships: 10);
            $this->fail('Expected the invasion to be refused');
        } catch (GameException $e) {
            $this->assertEquals(0, $this->dominion->shipsSent);
            $this->assertEqualsWithDelta(9.9, $this->dominion->fresh()->resource_ships, 0.0001);
        }
    }

    public function testShipsAwayAreNotRevealed(): void
    {
        $this->setShips(shipyards: 50, ships: 50);
        $this->sendExpedition(20);
        app(QueueService::class)->queueResources('invasion', $this->dominion, ['resource_ships' => 10], 9);
        $this->dominion->load('queues');

        $infoMapper = app(InfoMapper::class);

        $this->assertEqualsWithDelta(30, $infoMapper->mapStatus($this->dominion, false)['resource_ships'], 0.0001);
        $this->assertArrayNotHasKey('ships', $infoMapper->mapResources($this->dominion)['incoming'] ?? []);
    }

    public function testStatusTableRendersOldClearSightsWithoutShips(): void
    {
        $this->enableShipyards();
        $this->selectDominion($this->dominion);
        $data = app(InfoMapper::class)->mapStatus($this->dominion, false);
        $shipsHelp = e(app(\OpenDominion\Helpers\MiscHelper::class)->getResourceHelpString('ships'));

        $this->assertStringContainsString($shipsHelp, $this->renderStatus($data));

        unset($data['resource_ships']);
        $this->assertStringNotContainsString($shipsHelp, $this->renderStatus($data));
    }

    public function testExploreAndInvadePagesHideShipsWhenShipyardsAreDisabled(): void
    {
        $this->selectDominion($this->dominion);

        $this->get(route('dominion.explore'))->assertOk()->assertDontSee(route('dominion.explore.expedition'));
        $this->get(route('dominion.invade'))->assertOk()->assertDontSee('name="ships"', false);
    }

    public function testExploreAndInvadePagesOfferShipsWhenShipyardsAreEnabled(): void
    {
        $this->enableShipyards();
        $this->selectDominion($this->dominion);

        $this->get(route('dominion.explore'))->assertOk()->assertSee(route('dominion.explore.expedition'));
        $this->get(route('dominion.invade'))->assertOk()->assertSee('name="ships"', false);
    }

    public function testInvadePageDefaultsToAllShipsReadied(): void
    {
        $this->enableShipyards();
        $this->setShips(shipyards: 40, ships: 20.5);
        $this->selectDominion($this->dominion);

        $html = $this->get(route('dominion.invade'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<input[^>]*name="ships"[^>]*value="20"/s', $html);
    }

    public function testExplorePageDefaultsToAllShipsAvailable(): void
    {
        $this->enableShipyards();
        $this->setShips(shipyards: 40, ships: 12.5);
        $this->selectDominion($this->dominion);

        $html = $this->get(route('dominion.explore'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<input[^>]*name="ships"[^>]*value="12"/s', $html);
    }

    public function testInvasionCalculationReportsShipOffenseOnly(): void
    {
        $this->setShips(shipyards: 40, ships: 20);
        $this->dominion->military_unit4 = 1000;

        $result = app(\OpenDominion\Services\Dominion\API\InvadeCalculationService::class)
            ->calculate($this->dominion, null, [4 => 100], null, 20);

        $this->assertEqualsWithDelta($this->shipCalculator->getOffensivePowerMultiplier($this->dominion, 20) * 100, $result['ships_offense'], 0.0001);
        $this->assertArrayNotHasKey('ships_cargo', $result);
        $this->assertEquals(0, $this->dominion->shipsSent);
    }

    public function testOffenseCalculatorDefaultsWarshipsToTheTargetsShipyards(): void
    {
        $this->enableShipyards();
        $this->setShips(shipyards: 155, ships: 0);
        $this->selectDominion($this->dominion);
        $expected = round(155 / app(LandCalculator::class)->getTotalLand($this->dominion) * 100, 6);

        $html = $this->get(route('dominion.calculations.military', ['dominion' => $this->dominion->id]))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/name="calc\[ships_percent\]"[^>]*value="' . preg_quote((string)$expected, '/') . '"/s', $html);
    }

    public function testOffenseCalculatorCapsTheTargetsShipyardsAtTheLandCap(): void
    {
        $this->enableShipyards();
        $this->setShips(shipyards: app(LandCalculator::class)->getTotalLand($this->dominion), ships: 0);
        $this->selectDominion($this->dominion);
        $expected = ShipCalculator::MAX_SHIPYARD_PERCENTAGE;

        $html = $this->get(route('dominion.calculations.military', ['dominion' => $this->dominion->id]))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/name="calc\[ships_percent\]"[^>]*value="' . preg_quote((string)$expected, '/') . '"/s', $html);
    }

    protected function enableShipyards(): void
    {
        app(RoundPerkService::class)->create($this->round, ['key' => 'enable_building', 'value' => 'shipyard']);
        $this->dominion->round->load('perks');
    }

    protected function setShips(int $shipyards, float $ships): void
    {
        $this->dominion->building_shipyard = $shipyards;
        $this->dominion->resource_ships = $ships;
        $this->dominion->save();
    }

    /**
     * @return array{message: string, data: array{ships: int, hours: int}}
     */
    protected function sendExpedition(int $ships): array
    {
        $result = app(ShipActionService::class)->sendExpedition($this->dominion, $ships);
        $this->dominion->load('queues');

        return $result;
    }

    protected function tick(): void
    {
        $tickService = app(TickService::class);
        $tickService->precalculateTick($this->dominion);
        $tickService->performTick($this->round, $this->dominion);

        $this->dominion->refresh();
        $this->dominion->load('queues');
    }

    protected function createTarget(int $defenders = 15000): Dominion
    {
        $target = $this->createDominionWithLegacyStats(
            $this->createUser(),
            $this->round,
            Race::where('key', 'human')->firstOrFail()
        );
        $target->protection_ticks_remaining = 0;

        $attackerLand = app(LandCalculator::class)->getTotalLand($this->dominion);
        foreach (['plain', 'mountain', 'swamp', 'cavern', 'forest', 'hill', 'water'] as $landType) {
            $target->{'land_' . $landType} = 0;
        }
        $target->land_plain = $attackerLand;
        $target->military_draftees = 0;
        $target->military_unit2 = $defenders;

        return $target;
    }

    /**
     * @return array<string, mixed>
     */
    protected function invade(int $ships, ?Dominion $target = null, int $targetDefenders = 15000): array
    {
        $this->dominion->military_unit3 = 10000;
        $this->dominion->military_unit4 = 15000;

        $target ??= $this->createTarget($targetDefenders);

        $invadeActionService = $this->app->build(InvadeActionService::class);
        $invadeActionService->invade($this->dominion, $target, [4 => 14000], false, $ships);

        $resultProperty = new \ReflectionProperty($invadeActionService, 'invasionResult');

        return $resultProperty->getValue($invadeActionService);
    }

    protected function assertQueued(string $resource, int $amount, int $hours): void
    {
        $this->assertDatabaseHas('dominion_queue', [
            'dominion_id' => $this->dominion->id,
            'source' => 'invasion',
            'resource' => $resource,
            'hours' => $hours,
            'amount' => $amount,
        ]);
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function renderStatus(array $data): string
    {
        return view('partials.dominion.info.status', [
            'data' => $data,
            'race' => $this->dominion->race,
            'selectedDominion' => $this->dominion,
            'miscHelper' => app(\OpenDominion\Helpers\MiscHelper::class),
            'unitHelper' => app(\OpenDominion\Helpers\UnitHelper::class),
        ])->render();
    }
}
