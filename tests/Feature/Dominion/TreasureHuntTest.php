<?php

namespace OpenDominion\Tests\Feature\Dominion;

use DB;
use OpenDominion\Calculators\Dominion\Actions\ConstructionCalculator;
use OpenDominion\Calculators\Dominion\Actions\ExplorationCalculator;
use OpenDominion\Calculators\Dominion\LandCalculator;
use OpenDominion\Calculators\Dominion\RelicCalculator;
use OpenDominion\Calculators\Dominion\ShipCalculator;
use OpenDominion\Exceptions\GameException;
use OpenDominion\Helpers\BuildingHelper;
use OpenDominion\Mappers\Dominion\InfoMapper;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\Race;
use OpenDominion\Models\Relic;
use OpenDominion\Models\RelicTracking;
use OpenDominion\Models\Round;
use OpenDominion\Services\Dominion\Actions\ShipActionService;
use OpenDominion\Services\Dominion\QueueService;
use OpenDominion\Services\Dominion\RelicService;
use OpenDominion\Services\Dominion\TickService;
use OpenDominion\Services\RoundPerkService;
use OpenDominion\Tests\AbstractTestCase;

class TreasureHuntTest extends AbstractTestCase
{
    protected Round $round;

    protected Dominion $dominion;

    protected ShipCalculator $shipCalculator;

    protected function setUp(): void
    {
        parent::setUp();

        config(['relics.sources.treasure_maps' => true]);

        $this->round = $this->createRound('-5 days');
        app(RoundPerkService::class)->create($this->round, ['key' => 'treasure_hunts', 'value' => '1']);
        $this->dominion = $this->createHuntingDominion($this->round);
        $this->shipCalculator = app(ShipCalculator::class);

        global $mockRandomChance;
        $mockRandomChance = false;
    }

    public function testFactoriesReadyTreasureShipsEachTick(): void
    {
        $this->setTreasureShips(factories: 40, ships: 0);

        $this->tick();

        $this->assertEqualsWithDelta(1.0, $this->dominion->resource_ships, 0.0001);
        $this->assertEqualsWithDelta(1.0, $this->dominion->stat_total_ship_production, 0.0001);
        $this->assertEqualsWithDelta(0, $this->dominion->resource_warships, 0.0001);
    }

    public function testTreasureShipProductionStopsAtOnePerFactory(): void
    {
        $this->setTreasureShips(factories: 40, ships: 39.5);

        $this->tick();
        $this->assertEqualsWithDelta(40, $this->dominion->resource_ships, 0.0001);

        $this->tick();
        $this->assertEqualsWithDelta(40, $this->dominion->resource_ships, 0.0001);
    }

    public function testFactoriesBeyondTenPercentOfLandReadyNoTreasureShips(): void
    {
        $totalLand = app(LandCalculator::class)->getTotalLand($this->dominion);
        $this->setTreasureShips(factories: $totalLand, ships: 0);

        $effectiveFactories = $totalLand * ShipCalculator::MAX_FACTORY_PERCENTAGE / 100;
        $this->assertEqualsWithDelta($effectiveFactories, $this->shipCalculator->getEffectiveFactories($this->dominion), 0.0001);
        $this->assertEquals((int)ceil($effectiveFactories), $this->shipCalculator->getMaxTreasureShips($this->dominion));
        $this->assertEqualsWithDelta(
            $effectiveFactories * ShipCalculator::PRODUCTION_PER_BUILDING,
            $this->shipCalculator->getTreasureShipsReadiedPerHour($this->dominion),
            0.0001
        );
    }

    public function testTreasureShipsAtHomeStopAtTheLandCapRoundedUp(): void
    {
        $this->dominion->land_plain += 5;
        $totalLand = app(LandCalculator::class)->getTotalLand($this->dominion);
        $effectiveFactories = $totalLand * ShipCalculator::MAX_FACTORY_PERCENTAGE / 100;
        $this->assertNotEquals(floor($effectiveFactories), $effectiveFactories, 'Fixture assumption: the land cap leaves a part factory');
        $maxShips = (int)ceil($effectiveFactories);
        $this->setTreasureShips(factories: $totalLand, ships: $maxShips - 0.5);

        $this->tick();
        $this->assertEqualsWithDelta($maxShips, $this->dominion->resource_ships, 0.0001);
        $this->assertEquals($maxShips, $this->shipCalculator->getTreasureShipsAvailable($this->dominion));

        $this->tick();
        $this->assertEqualsWithDelta($maxShips, $this->dominion->resource_ships, 0.0001);
    }

    public function testFactoriesReadyNothingWhenTreasureHuntsAreOff(): void
    {
        $this->disableTreasureHunts();
        $this->setTreasureShips(factories: 40, ships: 0);

        $this->assertFalse($this->shipCalculator->showTreasureShips($this->dominion));
        $this->assertEquals(0, $this->shipCalculator->getTreasureShipsReadiedPerHour($this->dominion));

        $this->tick();

        $this->assertEqualsWithDelta(0, $this->dominion->resource_ships, 0.0001);
    }

    public function testTreasureHuntsApplyBeforeTheRoundStarts(): void
    {
        $round = $this->createRound('+2 days');
        app(RoundPerkService::class)->create($round, ['key' => 'treasure_hunts', 'value' => '1']);
        $this->dominion = $this->createHuntingDominion($round);
        $this->setTreasureShips(factories: 40, ships: 0);

        $this->assertTrue($this->shipCalculator->isTreasureHuntEnabled($this->dominion));
        $this->assertGreaterThan(0, $this->shipCalculator->getTreasureShipsReadiedPerHour($this->dominion));
    }

    public function testTreasureHuntsPerkForTheOtherAlignmentDoesNotApply(): void
    {
        $this->disableTreasureHunts();
        $this->enableTreasureHunts(['alignment' => 'evil']);
        $this->setTreasureShips(factories: 40, ships: 0);

        $this->assertFalse($this->shipCalculator->isTreasureHuntEnabled($this->dominion));
        $this->assertEquals(0, $this->shipCalculator->getTreasureShipsReadiedPerHour($this->dominion));
    }

    public function testFactoriesReadyNothingAfterTheTreasureHuntsPerkEnds(): void
    {
        $this->disableTreasureHunts();
        $this->enableTreasureHunts(['until_day' => 2]);
        $this->setTreasureShips(factories: 40, ships: 0);

        $this->assertFalse($this->shipCalculator->isTreasureHuntEnabled($this->dominion));
        $this->assertEquals(0, $this->shipCalculator->getTreasureShipsReadiedPerHour($this->dominion));
    }

    public function testTreasureShipsLeftOverAfterTreasureHuntsEndAreStillShown(): void
    {
        $this->setTreasureShips(factories: 40, ships: 5);
        $this->disableTreasureHunts();

        $this->assertTrue($this->shipCalculator->showTreasureShips($this->dominion));
        $this->assertEquals(0, $this->shipCalculator->getTreasureShipsReadiedPerHour($this->dominion));
    }

    public function testTreasureShipsAtSeaAfterTreasureHuntsEndAreStillShown(): void
    {
        $this->setTreasureShips(factories: 20, ships: 10);
        $this->sendHunt();
        $this->disableTreasureHunts();

        $this->assertTrue($this->shipCalculator->showTreasureShips($this->dominion));
    }

    public function testFactoryHelpTextAddsTreasureShipsOnlyWhileTreasureHuntsAreOn(): void
    {
        $buildingHelper = app(BuildingHelper::class);
        $withoutDominion = $buildingHelper->getBuildingHelpString('factory');
        $withPerk = $buildingHelper->getBuildingHelpString('factory', $this->dominion);

        $this->disableTreasureHunts();

        $this->assertNotSame($withoutDominion, $withPerk);
        $this->assertStringStartsWith($withoutDominion, $withPerk);
        $this->assertSame($withoutDominion, $buildingHelper->getBuildingHelpString('factory', $this->dominion));
    }

    public function testStatusPageRendersWithoutTreasureHunts(): void
    {
        $this->disableTreasureHunts();
        $this->selectDominion($this->dominion);

        $this->get(route('dominion.status'))->assertOk();
    }

    public function testTreasureShipsAtSeaDoNotCountTowardTheCap(): void
    {
        $this->setTreasureShips(factories: 50, ships: 50);

        $this->sendHunt();
        $this->tick();

        $this->assertEqualsWithDelta(50 * ShipCalculator::PRODUCTION_PER_BUILDING, $this->dominion->resource_ships, 0.0001);
        $this->assertEquals(50, $this->shipCalculator->getTreasureShipsAtSea($this->dominion));
    }

    public function testHuntSendsEveryWholeTreasureShip(): void
    {
        $this->setTreasureShips(factories: 20, ships: 12.5);

        $result = $this->sendHunt();

        $this->assertEquals(12, $result['data']['ships']);
        $this->assertEqualsWithDelta(0.5, $this->dominion->resource_ships, 0.0001);
        $this->assertDatabaseHas('dominion_queue', [
            'dominion_id' => $this->dominion->id,
            'source' => 'expedition',
            'resource' => 'resource_ships',
            'hours' => ShipCalculator::HUNT_HOURS,
            'amount' => 12,
        ]);
    }

    public function testHuntValueFollowsTheFactoryValueFormula(): void
    {
        $constructionCalculator = app(ConstructionCalculator::class);
        $cost = $constructionCalculator->getPlatinumCostRaw($this->dominion) + $constructionCalculator->getLumberCostRaw($this->dominion);
        $day = $this->round->daysInRound();
        $factoryValue = 4.2 * (2 + $day) / (($cost / 1000) ** 1.5);

        $this->assertEqualsWithDelta($factoryValue, $this->shipCalculator->getTreasureFactoryValue($this->dominion), 0.0001);
        $this->assertEquals((int)round(30 * 40 * $factoryValue), $this->shipCalculator->getTreasureHaulValue($this->dominion, 30));
        $this->assertEquals(0, $this->shipCalculator->getTreasureHaulValue($this->dominion, 0));
    }

    public function testHuntValueGrowsLaterInTheRound(): void
    {
        $laterRound = $this->createRound('-20 days');
        $laterDominion = $this->createHuntingDominion($laterRound);

        $this->assertGreaterThan(
            $this->shipCalculator->getTreasureFactoryValue($this->dominion),
            $this->shipCalculator->getTreasureFactoryValue($laterDominion)
        );
    }

    public function testRelicsCostTheirMedianAndMapsTwiceThat(): void
    {
        $rare = config('relics.rarities.rare');
        $median = (int)round(($rare['min'] + $rare['max']) / 2);

        $this->assertEquals($median, $this->shipCalculator->getRelicValue('rare'));
        $this->assertEquals($median * ShipCalculator::MAP_VALUE_MULTIPLIER, $this->shipCalculator->getMapValue('rare'));
    }

    public function testHaulGuaranteesAMapThenBuysRelicsWithTheRest(): void
    {
        $value = $this->shipCalculator->getMapValue('common') + $this->shipCalculator->getRelicValue('common') + 100;

        $haul = $this->shipCalculator->spendTreasureValue($value, 'common', false);

        $this->assertEquals(['common' => 1], $haul['maps']);
        $this->assertEquals(['common' => 1], $haul['relics']);
        $this->assertEquals(100, $haul['leftover']);
    }

    public function testHaulDropsRarityUntilItFits(): void
    {
        $value = $this->shipCalculator->getMapValue('uncommon') + $this->shipCalculator->getRelicValue('common');

        $haul = $this->shipCalculator->spendTreasureValue($value, 'rare', false);

        $this->assertEquals(['uncommon' => 1], $haul['maps']);
        $this->assertEquals(['common' => 1], $haul['relics']);
        $this->assertEquals(0, $haul['leftover']);
    }

    public function testHaulTooSmallForAMapBuysRelicsOnly(): void
    {
        $value = $this->shipCalculator->getMapValue('common') - 1;

        $haul = $this->shipCalculator->spendTreasureValue($value, 'common', false);

        $this->assertEmpty($haul['maps']);
        $this->assertEquals(['common' => 1], $haul['relics']);
        $this->assertEquals($value - $this->shipCalculator->getRelicValue('common'), $haul['leftover']);
    }

    public function testHaulTooSmallForARelicIsAllLeftover(): void
    {
        $value = $this->shipCalculator->getRelicValue('common') - 1;

        $haul = $this->shipCalculator->spendTreasureValue($value, 'legendary', true);

        $this->assertEmpty($haul['maps']);
        $this->assertEmpty($haul['relics']);
        $this->assertEquals($value, $haul['leftover']);
    }

    public function testHaulFindsNoMapsWhenTreasureMapsAreOff(): void
    {
        config(['relics.sources.treasure_maps' => false]);
        $value = $this->shipCalculator->getRelicValue('common') * 2;

        $haul = $this->shipCalculator->spendTreasureValue($value, 'common', false);

        $this->assertEmpty($haul['maps']);
        $this->assertEquals(['common' => 2], $haul['relics']);
    }

    public function testUpgradeHitsBecomeExtraMapsWhenMapsAreOn(): void
    {
        global $mockRandomChance;
        $mockRandomChance = true;
        $value = $this->shipCalculator->getMapValue('common') * 2;

        $haul = $this->shipCalculator->spendTreasureValue($value, 'common', true);

        $this->assertEquals(['common' => 2], $haul['maps']);
        $this->assertEmpty($haul['relics']);
    }

    public function testUpgradeHitsRaiseRarityWhenMapsAreOff(): void
    {
        config(['relics.sources.treasure_maps' => false]);
        global $mockRandomChance;
        $mockRandomChance = true;

        $haul = $this->shipCalculator->spendTreasureValue($this->shipCalculator->getRelicValue('uncommon'), 'common', true);

        $this->assertEquals(['uncommon' => 1], $haul['relics']);
    }

    public function testLeftoverIsSplitBetweenOreLumberAndGemsAtTheirValues(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $resources = $this->shipCalculator->splitTreasureResources(10000);

            $this->assertEquals(['resource_ore', 'resource_lumber', 'resource_gems'], array_keys($resources));
            $value = $resources['resource_ore'] + $resources['resource_lumber']
                + $resources['resource_gems'] * ShipCalculator::TREASURE_RESOURCE_VALUES['resource_gems'];
            $this->assertLessThanOrEqual(10000, $value);
            $this->assertGreaterThan(10000 - 5, $value);
        }

        $this->assertEquals(0, array_sum($this->shipCalculator->splitTreasureResources(0)));
    }

    public function testHuntStoresItsHaulAndQueuesOnlyOreLumberAndGems(): void
    {
        $this->setTreasureShips(factories: 100, ships: 100);
        $estimate = $this->shipCalculator->getTreasureHaulEstimate($this->dominion);

        $this->sendHunt();

        $hunt = RelicTracking::where('dominion_id', $this->dominion->id)->firstOrFail()->treasure_hunt;
        $this->assertEquals(100, $hunt['ships']);
        $this->assertEquals($estimate['value'], $hunt['value']);
        $this->assertEquals($estimate['maps'], $hunt['maps']);
        $this->assertEquals($estimate['relics'], $hunt['relics']);

        $queuedResources = DB::table('dominion_queue')
            ->where('dominion_id', $this->dominion->id)
            ->where('source', 'expedition')
            ->where('resource', '!=', 'resource_ships')
            ->pluck('resource')
            ->all();
        $this->assertEmpty(array_diff($queuedResources, ['resource_ore', 'resource_lumber', 'resource_gems']));
    }

    public function testReturningHuntGrantsItsHaulAndClearsIt(): void
    {
        $this->setTreasureShips(factories: 100, ships: 100);
        $this->sendHunt();
        $hunt = RelicTracking::where('dominion_id', $this->dominion->id)->firstOrFail()->treasure_hunt;
        $this->assertNotEmpty($hunt['maps'], 'Fixture assumption: the hunt is worth a map');

        for ($i = 0; $i < ShipCalculator::HUNT_HOURS; $i++) {
            $this->tick();
        }

        $maps = $this->dominion->relics()->where('category', Relic::CATEGORY_TREASURE_MAP)->get();
        $relics = $this->dominion->relics()->where('category', '!=', Relic::CATEGORY_TREASURE_MAP)->get();
        $this->assertCount(array_sum($hunt['maps']), $maps);
        $this->assertCount(array_sum($hunt['relics']), $relics);
        $this->assertTrue($maps->concat($relics)->every(fn (Relic $relic) => $relic->source === Relic::SOURCE_EXPEDITION));
        $this->assertNull(RelicTracking::where('dominion_id', $this->dominion->id)->first()->treasure_hunt);
        $this->assertFalse($this->shipCalculator->hasHuntAtSea($this->dominion));
        $notification = $this->dominion->notifications->first(fn ($notification) => $notification->data['type'] === 'expedition_completed');
        $this->assertNotNull($notification);
        $this->assertEquals(count($maps), $notification->data['data']['maps']);
        $this->assertNotEmpty(app(\OpenDominion\Helpers\NotificationHelper::class)->getNotificationMessage(
            $notification->data['category'],
            $notification->data['type'],
            $notification->data['data']
        ));
    }

    public function testRoundTickPaysOutReturningHuntsWithoutQueryingEveryDominion(): void
    {
        $bystanders = collect(range(1, 3))->map(fn () => $this->createDominionWithLegacyStats($this->createUser(), $this->round));
        $this->setTreasureShips(factories: 100, ships: 100);
        $this->sendHunt();
        $hunt = RelicTracking::where('dominion_id', $this->dominion->id)->firstOrFail()->treasure_hunt;
        DB::table('dominion_queue')
            ->where('dominion_id', $this->dominion->id)
            ->where('source', 'expedition')
            ->update(['hours' => 1]);
        $tickService = app(TickService::class);
        $tickService->precalculateTick($this->dominion);
        $bystanders->each(fn (Dominion $bystander) => $tickService->precalculateTick($bystander));

        DB::enableQueryLog();
        $tickService->performTick($this->round);
        $expeditionQueries = collect(DB::getQueryLog())
            ->filter(fn (array $query) => str_starts_with($query['query'], 'select')
                && str_contains($query['query'], 'dominion_queue')
                && in_array('expedition', $query['bindings'], true))
            ->count();
        DB::disableQueryLog();

        $this->assertEquals(array_sum($hunt['maps']) + array_sum($hunt['relics']), $this->dominion->relics()->count());
        $this->assertNull(RelicTracking::where('dominion_id', $this->dominion->id)->first()->treasure_hunt);
        $this->assertEquals(0, Relic::whereIn('dominion_id', $bystanders->pluck('id'))->count());
        $this->assertEquals(2, $expeditionQueries, 'One lookup for the round, one payout for the returning hunt');
    }

    public function testTreasureThatDoesNotFitIsPaidOutAsResources(): void
    {
        Relic::factory()->ownedBy($this->dominion)->count(config('relics.inventory_cap'))->create();
        app(RelicService::class)->storeTreasureHunt($this->dominion, 10, [
            'value' => 0,
            'maps' => ['common' => 1],
            'relics' => ['common' => 1],
        ]);
        $before = $this->dominion->only(['resource_platinum', 'resource_ore', 'resource_lumber', 'resource_gems']);

        $result = app(RelicService::class)->completeTreasureHunt($this->dominion);

        $this->assertEmpty($result['maps']);
        $this->assertEmpty($result['relics']);
        $this->assertEquals(config('relics.inventory_cap'), $this->dominion->relics()->count());
        $this->dominion->refresh();
        $this->assertEquals($before['resource_platinum'], $this->dominion->resource_platinum);
        $paidOut = ($this->dominion->resource_ore - $before['resource_ore'])
            + ($this->dominion->resource_lumber - $before['resource_lumber'])
            + ($this->dominion->resource_gems - $before['resource_gems']) * ShipCalculator::TREASURE_RESOURCE_VALUES['resource_gems'];
        $expected = $this->shipCalculator->getMapValue('common') + $this->shipCalculator->getRelicValue('common');
        $this->assertLessThanOrEqual($expected, $paidOut);
        $this->assertGreaterThan($expected - 5, $paidOut);
        $this->assertNull(RelicTracking::where('dominion_id', $this->dominion->id)->first()->treasure_hunt);
    }

    public function testOnlyOneHuntCanBeAtSea(): void
    {
        $this->setTreasureShips(factories: 20, ships: 10);
        $this->sendHunt();
        $this->setTreasureShips(factories: 20, ships: 5);

        try {
            $this->sendHunt();
            $this->fail('A second hunt should not set sail');
        } catch (GameException $e) {
            $this->assertEquals(10, $this->shipCalculator->getTreasureShipsAtSea($this->dominion));
            $this->assertEqualsWithDelta(5, $this->dominion->fresh()->resource_ships, 0.0001);
        }
    }

    public function testAnotherHuntCanSailOnceTheLastReturns(): void
    {
        $this->setTreasureShips(factories: 20, ships: 10);
        $this->sendHunt();
        DB::table('dominion_queue')->where('dominion_id', $this->dominion->id)->where('source', 'expedition')->delete();
        $this->dominion->load('queues');
        $this->setTreasureShips(factories: 20, ships: 5);

        $result = $this->sendHunt();

        $this->assertEquals(5, $result['data']['ships']);
    }

    public function testHuntRefusesWithoutAWholeShip(): void
    {
        $this->setTreasureShips(factories: 20, ships: 0.9);

        $this->expectException(GameException::class);

        $this->sendHunt();
    }

    public function testHuntRefusesDuringTheFirstThreeDays(): void
    {
        $dominion = $this->createHuntingDominion($this->createRound('-1 days'));
        $dominion->building_factory = 20;
        $dominion->resource_ships = 10;
        $dominion->save();

        $this->assertTrue(app(RelicCalculator::class)->isRoundLocked($dominion->round));
        $this->expectException(GameException::class);

        app(ShipActionService::class)->sendExpedition($dominion);
    }

    public function testHuntRefusesUnderProtection(): void
    {
        $this->setTreasureShips(factories: 20, ships: 10);
        $this->dominion->protection_finished = false;
        $this->dominion->save();

        $this->expectException(GameException::class);

        $this->sendHunt();
    }

    public function testHuntRefusesWhenTreasureHuntsAreOff(): void
    {
        $this->setTreasureShips(factories: 20, ships: 10);
        $this->disableTreasureHunts();

        $this->expectException(GameException::class);

        $this->sendHunt();
    }

    public function testHuntDoesNotReduceExploreCost(): void
    {
        $explorationCalculator = app(ExplorationCalculator::class);
        $this->setTreasureShips(factories: 100, ships: 100);
        $multiplierBefore = $explorationCalculator->getPlatinumCostMultiplier($this->dominion);

        $this->sendHunt();

        $this->assertEqualsWithDelta($multiplierBefore, $explorationCalculator->getPlatinumCostMultiplier($this->dominion), 0.0001);
    }

    public function testTreasureShipsAtSeaAreNotRevealed(): void
    {
        $this->setTreasureShips(factories: 50, ships: 50);
        $this->sendHunt();
        $this->setTreasureShips(factories: 50, ships: 7);

        $infoMapper = app(InfoMapper::class);

        $this->assertEqualsWithDelta(7, $infoMapper->mapStatus($this->dominion, false)['resource_ships'], 0.0001);
        $this->assertArrayNotHasKey('ships', $infoMapper->mapResources($this->dominion)['incoming'] ?? []);
    }

    public function testExplorePageShowsTheHuntAndItsEstimate(): void
    {
        $this->setTreasureShips(factories: 100, ships: 100);
        $this->selectDominion($this->dominion);

        $this->get(route('dominion.explore'))
            ->assertOk()
            ->assertSee(route('dominion.explore.expedition'))
            ->assertSee('id="treasure-estimate"', false)
            ->assertDontSee('name="ships"', false);
    }

    public function testExplorePageHidesTheHuntWhenTreasureHuntsAreOff(): void
    {
        $this->disableTreasureHunts();
        $this->selectDominion($this->dominion);

        $this->get(route('dominion.explore'))->assertOk()->assertDontSee(route('dominion.explore.expedition'));
    }

    public function testExplorePageDisablesSailingWhileAHuntIsAtSea(): void
    {
        $this->setTreasureShips(factories: 20, ships: 10);
        $this->sendHunt();
        $this->setTreasureShips(factories: 20, ships: 5);
        $this->selectDominion($this->dominion);

        $html = $this->get(route('dominion.explore'))->assertOk()->getContent();

        $expeditionForm = preg_quote('action="' . route('dominion.explore.expedition') . '"', '/');
        $this->assertMatchesRegularExpression('/' . $expeditionForm . '(?:(?!<\/form>).)*<button type="submit"[^>]*\sdisabled>/s', $html);
    }

    protected function createHuntingDominion(Round $round): Dominion
    {
        $dominion = $this->createDominionWithLegacyStats(
            $this->createAndImpersonateUser(),
            $round,
            Race::where('key', 'human')->firstOrFail()
        );
        $dominion->land_hill += 1000;
        $dominion->save();

        return $dominion;
    }

    protected function setTreasureShips(int $factories, float $ships): void
    {
        $this->dominion->building_factory = $factories;
        $this->dominion->resource_ships = $ships;
        $this->dominion->save();
    }

    /**
     * @return array{message: string, data: array{ships: int, hours: int, value: int}}
     */
    protected function sendHunt(): array
    {
        $result = app(ShipActionService::class)->sendExpedition($this->dominion);
        $this->dominion->load('queues');

        return $result;
    }

    /**
     * @param array<string, mixed> $attributes
     */
    protected function enableTreasureHunts(array $attributes = []): void
    {
        app(RoundPerkService::class)->create($this->round, ['key' => 'treasure_hunts', 'value' => '1'] + $attributes);
        $this->round->unsetRelation('perks');
        $this->dominion->round->unsetRelation('perks');
    }

    /**
     * Removes the round's treasure_hunts perk, one model at a time so the cached round is cleared.
     */
    protected function disableTreasureHunts(): void
    {
        $this->round->perks()->where('key', 'treasure_hunts')->get()->each->delete();
        $this->round->unsetRelation('perks');
        $this->dominion->round->unsetRelation('perks');
    }

    protected function tick(): void
    {
        $tickService = app(TickService::class);
        $tickService->precalculateTick($this->dominion);
        $tickService->performTick($this->round, $this->dominion);

        $this->dominion->refresh();
        $this->dominion->load('queues');
    }
}
