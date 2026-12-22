<?php

namespace OpenDominion\Tests\Feature\Dominion;

use OpenDominion\Calculators\Dominion\LandCalculator;
use OpenDominion\Calculators\Dominion\MilitaryCalculator;
use OpenDominion\Calculators\Dominion\ShipCalculator;
use OpenDominion\Exceptions\GameException;
use OpenDominion\Helpers\BuildingHelper;
use OpenDominion\Mappers\Dominion\InfoMapper;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\DominionSpell;
use OpenDominion\Models\Race;
use OpenDominion\Models\Round;
use OpenDominion\Models\Spell;
use OpenDominion\Services\Dominion\Actions\ConstructActionService;
use OpenDominion\Services\Dominion\Actions\InvadeActionService;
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
        $this->assertFalse($this->shipCalculator->isWarshipsEnabled($this->dominion));
        $this->assertFalse($this->shipCalculator->showWarships($this->dominion));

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

        $this->assertTrue($this->shipCalculator->isWarshipsEnabled($this->dominion));
        $this->assertTrue($this->shipCalculator->showWarships($this->dominion));
        $this->assertContains('shipyard', app(BuildingHelper::class)->getConstructableBuildingTypesByRace($this->dominion)['water']);
    }

    public function testWarshipsReadiedStayUsableWhenShipyardsAreDisabled(): void
    {
        $this->dominion->resource_warships = 1;

        $this->assertFalse($this->shipCalculator->isWarshipsEnabled($this->dominion));
        $this->assertTrue($this->shipCalculator->showWarships($this->dominion));
    }

    public function testShipyardsReadyWarshipsEachTick(): void
    {
        $this->setWarships(shipyards: 40, warships: 0);

        $this->tick();

        $this->assertEqualsWithDelta(1.0, $this->dominion->resource_warships, 0.0001);
        $this->assertEqualsWithDelta(1.0, $this->dominion->stat_total_warship_production, 0.0001);
    }

    public function testShipProductionStopsAtOneShipPerShipyard(): void
    {
        $this->setWarships(shipyards: 40, warships: 39.5);

        $this->tick();
        $this->assertEqualsWithDelta(40, $this->dominion->resource_warships, 0.0001);

        $this->tick();
        $this->assertEqualsWithDelta(40, $this->dominion->resource_warships, 0.0001);
    }

    public function testShipyardsBeyondTheLandCapReadyNoShips(): void
    {
        $totalLand = app(LandCalculator::class)->getTotalLand($this->dominion);
        $this->setWarships(shipyards: $totalLand, warships: 0);

        $this->assertEqualsWithDelta($totalLand / 200, $this->shipCalculator->getWarshipsReadiedPerHour($this->dominion), 0.0001);

        $this->tick();

        $this->assertEqualsWithDelta($totalLand / 200, $this->dominion->resource_warships, 0.0001);
    }

    public function testShipsAtHomeStopAtTheLandCap(): void
    {
        $this->dominion->land_swamp += 2;
        $totalLand = app(LandCalculator::class)->getTotalLand($this->dominion);
        $maxShipyards = $totalLand * ShipCalculator::MAX_SHIPYARD_PERCENTAGE / 100;
        $this->assertNotEquals(floor($maxShipyards), $maxShipyards, 'Fixture assumption: the land cap leaves a part shipyard');
        $maxShips = (int)ceil($maxShipyards);
        $this->setWarships(shipyards: $totalLand, warships: $maxShips - 0.5);

        $this->assertEquals($maxShips, $this->shipCalculator->getMaxWarships($this->dominion));

        $this->tick();
        $this->assertEqualsWithDelta($maxShips, $this->dominion->resource_warships, 0.0001);
        $this->assertEquals($maxShips, $this->shipCalculator->getWarshipsAvailable($this->dominion));

        $this->tick();
        $this->assertEqualsWithDelta($maxShips, $this->dominion->resource_warships, 0.0001);
    }

    public function testWarshipsAtTheLandCapGiveTheFullOffenseBonus(): void
    {
        $this->dominion->land_swamp += 2;
        $totalLand = app(LandCalculator::class)->getTotalLand($this->dominion);
        $this->setWarships(shipyards: $totalLand, warships: 0);

        $maxWarships = $this->shipCalculator->getMaxWarships($this->dominion);

        $this->assertEqualsWithDelta(
            ShipCalculator::MAX_OFFENSE,
            $this->shipCalculator->getOffensivePowerMultiplier($this->dominion, $maxWarships),
            0.000001
        );
    }

    public function testShipyardsUnderConstructionReadyWarships(): void
    {
        $this->setWarships(shipyards: 0, warships: 0);
        $this->queueShipyards(40, hours: 6);

        $this->assertEqualsWithDelta(1.0, $this->shipCalculator->getWarshipsReadiedPerHour($this->dominion), 0.0001);

        $this->tick();

        $this->assertEqualsWithDelta(1.0, $this->dominion->resource_warships, 0.0001);
    }

    public function testShipyardsUnderConstructionRaiseTheCap(): void
    {
        $this->setWarships(shipyards: 20, warships: 20);
        $this->queueShipyards(20, hours: 6);

        $this->assertEquals(40, $this->shipCalculator->getMaxWarships($this->dominion));

        $this->tick();

        $this->assertEqualsWithDelta(21.0, $this->dominion->resource_warships, 0.0001);
    }

    public function testShipyardFinishingNextHourIsNotCountedTwice(): void
    {
        $this->setWarships(shipyards: 0, warships: 0);
        $this->queueShipyards(40, hours: 1);

        $this->tick();

        $this->assertEquals(40, $this->dominion->building_shipyard);
        $this->assertEqualsWithDelta(1.0, $this->dominion->resource_warships, 0.0001);
    }

    public function testShipyardsUnderConstructionCountTowardTheLandCap(): void
    {
        $totalLand = app(LandCalculator::class)->getTotalLand($this->dominion);
        $maxShipyards = $totalLand * ShipCalculator::MAX_SHIPYARD_PERCENTAGE / 100;
        $this->setWarships(shipyards: (int)floor($maxShipyards), warships: 0);
        $this->queueShipyards(100, hours: 6);

        $this->assertEqualsWithDelta($maxShipyards, $this->shipCalculator->getEffectiveShipyards($this->dominion), 0.0001);
    }

    public function testShipsAtWarDoNotCountTowardTheCap(): void
    {
        $this->setWarships(shipyards: 100, warships: 100);

        $this->invade(warships: 60);
        $this->dominion->load('queues');
        $this->assertEquals(60, $this->shipCalculator->getWarshipsAtWar($this->dominion));

        $this->tick();

        $this->assertEqualsWithDelta(40 + 100 * ShipCalculator::PRODUCTION_PER_BUILDING, $this->dominion->resource_warships, 0.0001);
    }

    public function testShipsSentAddOffensivePowerUpToTheCap(): void
    {
        $militaryCalculator = app(MilitaryCalculator::class);
        $totalLand = app(LandCalculator::class)->getTotalLand($this->dominion);
        $baseMultiplier = $militaryCalculator->getOffensivePowerMultiplier($this->dominion);

        $this->dominion->warshipsSent = (int)round($totalLand * 0.05);
        $expectedBonus = $this->dominion->warshipsSent / $totalLand * ShipCalculator::OFFENSE_PER_SHIP_PERCENT;
        $this->assertEqualsWithDelta($baseMultiplier + $expectedBonus, $militaryCalculator->getOffensivePowerMultiplier($this->dominion), 0.0001);

        $this->dominion->warshipsSent = $totalLand;
        $this->assertEqualsWithDelta($baseMultiplier + ShipCalculator::MAX_OFFENSE, $militaryCalculator->getOffensivePowerMultiplier($this->dominion), 0.0001);
    }

    public function testOffenseSimulatorUsesWarshipsPercentage(): void
    {
        $militaryCalculator = app(MilitaryCalculator::class);

        $this->dominion->calc = ['tech_offense' => 0];
        $baseMultiplier = $militaryCalculator->getOffensivePowerMultiplier($this->dominion);

        $this->dominion->calc = ['tech_offense' => 0, 'warships_percent' => 4];
        $this->assertEqualsWithDelta($baseMultiplier + 0.08, $militaryCalculator->getOffensivePowerMultiplier($this->dominion), 0.0001);

        $this->dominion->calc = ['tech_offense' => 0, 'warships_percent' => 50];
        $this->assertEqualsWithDelta($baseMultiplier + ShipCalculator::MAX_OFFENSE, $militaryCalculator->getOffensivePowerMultiplier($this->dominion), 0.0001);
    }

    public function testInvadingWithShipsUsesThemAndBringsBackCargo(): void
    {
        $this->setWarships(shipyards: 100, warships: 100);

        $result = $this->invade(warships: 60);

        $this->assertTrue($result['result']['success'], 'Fixture assumption: the invasion lands');
        $this->assertEquals(60, $result['attacker']['warshipsSent']);
        $this->assertEquals(60 * ShipCalculator::CARGO['ore'], $result['attacker']['warshipsCargo']['resource_ore']);
        $this->assertEqualsWithDelta(40, $this->dominion->resource_warships, 0.0001);
        $this->assertEquals(0, $this->dominion->warshipsSent);

        $this->assertQueued('resource_warships', 60, ShipCalculator::RETURN_HOURS);
        $this->assertQueued('resource_ore', 60 * ShipCalculator::CARGO['ore'], ShipCalculator::RETURN_HOURS);
        $this->assertQueued('resource_lumber', 60 * ShipCalculator::CARGO['lumber'], ShipCalculator::RETURN_HOURS);
        $this->assertQueued('resource_gems', 60 * ShipCalculator::CARGO['gems'], ShipCalculator::RETURN_HOURS);
    }

    public function testShipsReturnFasterWithFasterReturnSpells(): void
    {
        $this->setWarships(shipyards: 100, warships: 100);
        DominionSpell::create([
            'dominion_id' => $this->dominion->id,
            'spell_id' => Spell::where('key', 'blustery_gale')->firstOrFail()->id,
            'duration' => 12,
        ]);
        $this->dominion->load('spells');

        $returnHours = ShipCalculator::RETURN_HOURS - $this->dominion->getSpellPerkValue('faster_return');
        $this->assertLessThan(ShipCalculator::RETURN_HOURS, $returnHours, 'Fixture assumption: the spell speeds up returns');

        $this->invade(warships: 10);

        $this->assertQueued('resource_warships', 10, $returnHours);
        $this->assertQueued('resource_ore', 10 * ShipCalculator::CARGO['ore'], $returnHours);
    }

    public function testShipsAddOffensivePowerToTheInvasion(): void
    {
        $this->setWarships(shipyards: 100, warships: 100);

        $withoutShips = $this->invade(warships: 0, target: $this->createTarget());
        $withShips = $this->invade(warships: 60, target: $this->createTarget());

        $this->assertArrayNotHasKey('warshipsSent', $withoutShips['attacker']);
        $this->assertGreaterThan($withoutShips['attacker']['op'], $withShips['attacker']['op']);
    }

    public function testFailedInvasionUsesShipsWithoutCargo(): void
    {
        $this->setWarships(shipyards: 100, warships: 100);

        $result = $this->invade(warships: 30, targetDefenders: 22000);

        $this->assertFalse($result['result']['success'], 'Fixture assumption: the invasion fails');
        $this->assertEquals(30, $result['attacker']['warshipsSent']);
        $this->assertArrayNotHasKey('warshipsCargo', $result['attacker']);
        $this->assertEqualsWithDelta(70, $this->dominion->resource_warships, 0.0001);
        $this->assertQueued('resource_warships', 30, ShipCalculator::RETURN_HOURS);
        $this->assertEquals(0, app(QueueService::class)->getInvasionQueueTotalByResource($this->dominion->fresh(), 'resource_gems'));
    }

    public function testInvadingWithMoreShipsThanReadiedIsRefused(): void
    {
        $this->setWarships(shipyards: 10, warships: 9.9);

        try {
            $this->invade(warships: 10);
            $this->fail('Expected the invasion to be refused');
        } catch (GameException $e) {
            $this->assertEquals(0, $this->dominion->warshipsSent);
            $this->assertEqualsWithDelta(9.9, $this->dominion->fresh()->resource_warships, 0.0001);
        }
    }

    public function testWarshipsAtWarAreNotRevealed(): void
    {
        $this->setWarships(shipyards: 50, warships: 30);
        app(QueueService::class)->queueResources('invasion', $this->dominion, ['resource_warships' => 10], 9);
        $this->dominion->load('queues');

        $infoMapper = app(InfoMapper::class);

        $this->assertEqualsWithDelta(30, $infoMapper->mapStatus($this->dominion, false)['resource_warships'], 0.0001);
        $this->assertArrayNotHasKey('warships', $infoMapper->mapResources($this->dominion)['incoming'] ?? []);
    }

    public function testInvadingUsesWarshipsNotTreasureShips(): void
    {
        $this->setWarships(shipyards: 100, warships: 100);
        $this->dominion->resource_ships = 25;
        $this->dominion->save();

        $this->invade(warships: 60);

        $this->assertEqualsWithDelta(25, $this->dominion->resource_ships, 0.0001);
        $this->assertEqualsWithDelta(40, $this->dominion->resource_warships, 0.0001);
    }

    public function testStatusTableRendersOldClearSightsWithoutWarships(): void
    {
        $this->enableShipyards();
        $this->selectDominion($this->dominion);
        $data = app(InfoMapper::class)->mapStatus($this->dominion, false);
        $warshipsHelp = e(app(\OpenDominion\Helpers\MiscHelper::class)->getResourceHelpString('warships'));

        $this->assertStringContainsString($warshipsHelp, $this->renderStatus($data));

        unset($data['resource_warships']);
        $this->assertStringNotContainsString($warshipsHelp, $this->renderStatus($data));
    }

    public function testInvadePageHidesWarshipsWhenShipyardsAreDisabled(): void
    {
        $this->selectDominion($this->dominion);

        $this->get(route('dominion.invade'))->assertOk()->assertDontSee('name="warships"', false);
    }

    public function testInvadePageOffersWarshipsWhenShipyardsAreEnabled(): void
    {
        $this->enableShipyards();
        $this->selectDominion($this->dominion);

        $html = $this->get(route('dominion.invade'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/name="unit\[\d\]".*name="warships".*id="invasion-force-op"/s', $html);
    }

    public function testInvasionCalculationEndpointAcceptsWarships(): void
    {
        $this->enableShipyards();
        $this->setWarships(shipyards: 40, warships: 20);
        $this->dominion->military_unit4 = 1000;
        $this->dominion->save();
        $this->selectDominion($this->dominion);

        $response = $this->getJson(route('api.dominion.invasion', ['unit' => [4 => 100], 'warships' => 20]))->assertOk();

        $this->assertEqualsWithDelta(
            $this->shipCalculator->getOffensivePowerMultiplier($this->dominion, 20) * 100,
            $response->json('warships_offense'),
            0.0001
        );
    }

    public function testInvadePageDefaultsToAllWarshipsReadied(): void
    {
        $this->enableShipyards();
        $this->setWarships(shipyards: 40, warships: 20.5);
        $this->selectDominion($this->dominion);

        $html = $this->get(route('dominion.invade'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<input[^>]*name="warships"[^>]*value="20"/s', $html);
    }

    public function testInvasionCalculationReportsShipOffenseOnly(): void
    {
        $this->setWarships(shipyards: 40, warships: 20);
        $this->dominion->military_unit4 = 1000;

        $result = app(\OpenDominion\Services\Dominion\API\InvadeCalculationService::class)
            ->calculate($this->dominion, null, [4 => 100], null, 20);

        $this->assertEqualsWithDelta($this->shipCalculator->getOffensivePowerMultiplier($this->dominion, 20) * 100, $result['warships_offense'], 0.0001);
        $this->assertArrayNotHasKey('ships_cargo', $result);
        $this->assertEquals(0, $this->dominion->warshipsSent);
    }

    public function testOffenseCalculatorCurrentWarshipsAreTheTargetsWarshipsAtHome(): void
    {
        $this->enableShipyards();
        $this->setWarships(shipyards: 155, warships: 60.75);
        $this->selectDominion($this->dominion);
        $expected = round(60 / app(LandCalculator::class)->getTotalLand($this->dominion) * 100, 6);

        $html = $this->get(route('dominion.calculations.military', ['dominion' => $this->dominion->id]))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/name="calc\[warships_percent\]"[^>]*data-current="' . preg_quote((string)$expected, '/') . '"/s', $html);
    }

    public function testOffenseCalculatorCurrentWarshipsIgnoresShipyardsWithoutWarships(): void
    {
        $this->enableShipyards();
        $this->setWarships(shipyards: 155, warships: 0);
        $this->selectDominion($this->dominion);

        $html = $this->get(route('dominion.calculations.military', ['dominion' => $this->dominion->id]))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/name="calc\[warships_percent\]"[^>]*data-current="0"/s', $html);
    }

    public function testMaxWarshipsPercentageIsCappedAtTheShipyardLimit(): void
    {
        $this->assertEqualsWithDelta(10, $this->shipCalculator->getMaxWarshipsPercentage(100, 1000), 0.000001);
        $this->assertEquals(ShipCalculator::MAX_SHIPYARD_PERCENTAGE, $this->shipCalculator->getMaxWarshipsPercentage(500, 1000));
        $this->assertEquals(0, $this->shipCalculator->getMaxWarshipsPercentage(100, 0));
    }

    public function testOffenseCalculatorIncomingWarshipsCountsShipyardsUnderConstructionAndIncomingLand(): void
    {
        $this->enableShipyards();
        $this->setWarships(shipyards: 100, warships: 10);
        $this->queueShipyards(50, 6);
        app(QueueService::class)->queueResources('exploration', $this->dominion, ['land_water' => 200], 9);
        $this->selectDominion($this->dominion);
        $totalLand = app(LandCalculator::class)->getTotalLand($this->dominion);
        $expected = round(150 / ($totalLand + 200) * 100, 6);

        $html = $this->get(route('dominion.calculations.military', ['dominion' => $this->dominion->id]))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/name="calc\[warships_percent\]"[^>]*data-incoming="' . preg_quote((string)$expected, '/') . '"[^>]*value="' . preg_quote((string)$expected, '/') . '"/s', $html);
    }

    public function testOffenseCalculatorIncomingWarshipsIsCappedAtTheShipyardLimit(): void
    {
        $this->enableShipyards();
        $this->setWarships(shipyards: 2000, warships: 0);
        $this->selectDominion($this->dominion);

        $html = $this->get(route('dominion.calculations.military', ['dominion' => $this->dominion->id]))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/name="calc\[warships_percent\]"[^>]*data-incoming="' . ShipCalculator::MAX_SHIPYARD_PERCENTAGE . '"/s', $html);
    }

    protected function enableShipyards(): void
    {
        app(RoundPerkService::class)->create($this->round, ['key' => 'enable_building', 'value' => 'shipyard']);
        $this->dominion->round->load('perks');
    }

    protected function setWarships(int $shipyards, float $warships): void
    {
        $this->dominion->building_shipyard = $shipyards;
        $this->dominion->resource_warships = $warships;
        $this->dominion->save();
    }

    protected function queueShipyards(int $amount, int $hours): void
    {
        app(QueueService::class)->queueResources('construction', $this->dominion, ['building_shipyard' => $amount], $hours);
        $this->dominion->load('queues');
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
    protected function invade(int $warships, ?Dominion $target = null, int $targetDefenders = 15000): array
    {
        $this->dominion->military_unit3 = 10000;
        $this->dominion->military_unit4 = 15000;

        $target ??= $this->createTarget($targetDefenders);

        $invadeActionService = $this->app->build(InvadeActionService::class);
        $invadeActionService->invade($this->dominion, $target, [4 => 14000], false, $warships);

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
