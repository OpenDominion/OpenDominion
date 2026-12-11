<?php

namespace OpenDominion\Tests\Feature;

use Artisan;
use DB;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use OpenDominion\Calculators\Dominion\PopulationCalculator;
use OpenDominion\Calculators\Dominion\ProductionCalculator;
use OpenDominion\Calculators\Dominion\SpellCalculator;
use OpenDominion\Models\DominionSpell;
use OpenDominion\Models\Race;
use OpenDominion\Models\Spell;
use OpenDominion\Services\Dominion\Actions\SpellActionService;
use OpenDominion\Services\Dominion\QueueService;
use OpenDominion\Services\Dominion\TickService;
use OpenDominion\Tests\AbstractBrowserKitTestCase;
use Throwable;

class TickTest extends AbstractBrowserKitTestCase
{
    use DatabaseTransactions;

    // todo: add test: dominion shouldnt tick on hour 0

    public function testMoraleTick()
    {
        $user = $this->createUser();
        $round = $this->createRound('-7 days');
        $dominion = $this->createDominionWithLegacyStats($user, $round);
        $tickService = app(TickService::class);

        $dominion->protection_ticks_remaining = 0;
        $dominion->morale = 71;
        $dominion->save();

        // Test +6 morale below 80
        $tickService->performTick($round);
        $this->seeInDatabase('dominions', ['id' => $dominion->id, 'morale' => 77]);

        // Test +3 morale above 80
        $tickService->performTick($round);
        $this->seeInDatabase('dominions', ['id' => $dominion->id, 'morale' => 83]);
    }

    /**
     * @throws Throwable
     */
    public function testQueuesTick()
    {
        $user = $this->createUser();
        $round = $this->createRound('-7 days');
        $dominion = $this->createDominionWithLegacyStats($user, $round);
        $tickService = app(TickService::class);
        $queueService = app(QueueService::class);

        $dominion->protection_ticks_remaining = 0;
        $dominion->land_plain = 0;
        $dominion->building_home = 0;
        $dominion->save();

        $queueService->queueResources('exploration', $dominion, ['land_plain' => 10], 3);
        $queueService->queueResources('exploration', $dominion, ['land_plain' => 5], 2);
        $queueService->queueResources('construction', $dominion, ['building_home' => 10], 3);

        // Test queue hours 3 -> 2
        $tickService->performTick($round);
        $this
            ->seeInDatabase('dominions', ['id' => $dominion->id, 'land_plain' => 0, 'building_home' => 0])
            ->seeInDatabase('dominion_queue', ['dominion_id' => $dominion->id, 'source' => 'exploration', 'resource' => 'land_plain', 'hours' => 2, 'amount' => 10])
            ->seeInDatabase('dominion_queue', ['dominion_id' => $dominion->id, 'source' => 'construction', 'resource' => 'building_home', 'hours' => 2, 'amount' => 10]);

        // Test queue hours 2 -> 1
        $tickService->performTick($round);
        $this
            ->seeInDatabase('dominions', ['id' => $dominion->id, 'land_plain' => 5, 'building_home' => 0])
            ->seeInDatabase('dominion_queue', ['dominion_id' => $dominion->id, 'source' => 'exploration', 'resource' => 'land_plain', 'hours' => 1, 'amount' => 10])
            ->seeInDatabase('dominion_queue', ['dominion_id' => $dominion->id, 'source' => 'construction', 'resource' => 'building_home', 'hours' => 1, 'amount' => 10]);

        // Test queues get processed on hour 0
        $tickService->performTick($round);
        $this
            ->seeInDatabase('dominions', ['id' => $dominion->id, 'land_plain' => 15, 'building_home' => 10])
            ->dontSeeInDatabase('dominion_queue', ['dominion_id' => $dominion->id, 'source' => 'exploration', 'resource' => 'land_plain'])
            ->dontSeeInDatabase('dominion_queue', ['dominion_id' => $dominion->id, 'source' => 'construction', 'resource' => 'building_home']);
    }

    /**
     * @throws Throwable
     */
    public function testQueueShouldntTickLockedDominions()
    {
        $user = $this->createUser();
        $round = $this->createRound('-7 days');
        $dominion = $this->createDominionWithLegacyStats($user, $round);
        $tickService = app(TickService::class);
        $queueService = app(QueueService::class);

        $dominion->fill([
            'peasants' => 0,
            'morale' => 0,
            'spy_strength' => 0,
            'wizard_strength' => 0,
            'resource_platinum' => 0,
            'building_home' => 100,
            'building_alchemy' => 100,
            'protection_ticks_remaining' => 0,
            'locked_at' => now(),
        ])->save();

        $this->assertTrue($dominion->isLocked());

        $queueService->queueResources('exploration', $dominion, ['land_plain' => 10], 3);
        $queueService->queueResources('construction', $dominion, ['building_home' => 10], 3);

        $tickService->performTick($round);

        $this
            ->seeInDatabase('dominions', [
                'id' => $dominion->id,
                'peasants' => 0,
                'morale' => 0,
                'spy_strength' => 0,
                'wizard_strength' => 0,
                'resource_platinum' => 0,
            ])
            ->seeInDatabase('dominion_queue', ['dominion_id' => $dominion->id, 'source' => 'exploration', 'resource' => 'land_plain', 'hours' => 3, 'amount' => 10])
            ->seeInDatabase('dominion_queue', ['dominion_id' => $dominion->id, 'source' => 'construction', 'resource' => 'building_home', 'hours' => 3, 'amount' => 10]);
    }

    public function testResourcesGetGeneratedOnTheSameHourThatBuildingsComeIn()
    {
        $user = $this->createUser();
        $round = $this->createRound('-7 days');
        $dominion = $this->createDominionWithLegacyStats($user, $round);
        $tickService = app(TickService::class);
        $queueService = app(QueueService::class);

        $dominion->protection_ticks_remaining = 0;
        $dominion->resource_gems = 0;
        $dominion->resource_mana = 0;
        $dominion->save();

        $queueService->queueResources('construction', $dominion, ['building_diamond_mine' => 20], 1);
        $queueService->queueResources('construction', $dominion, ['building_tower' => 20], 1);
        // Manually precalculate when queuing for next hour
        $tickService->precalculateTick($dominion);

        $tickService->performTick($round);

        $this->seeInDatabase('dominions', [
            'id' => $dominion->id,
            'resource_gems' => 300,
            'resource_mana' => 500,
        ]);
    }

    // https://github.com/WaveHack/OpenDominion/issues/217
    public function testTheProperAmountOfPlatinumGetsAddedOnTick()
    {
        $user1 = $this->createUser();
        $user2 = $this->createUser();
        $round = $this->createRound('-7 days');
        $dominion1 = $this->createDominionWithLegacyStats($user1, $round);
        $dominion2 = $this->createDominionWithLegacyStats($user2, $round);
        $tickService = app(TickService::class);

        $populationCalculator = $this->app->make(PopulationCalculator::class);
        $productionCalculator = $this->app->make(ProductionCalculator::class);
        $spellActionService = $this->app->make(SpellActionService::class);
        $spellCalculator = $this->app->make(SpellCalculator::class);

        $dominion1->fill([
            'peasants' => 30000,
            'resource_platinum' => 1000,
            'resource_mana' => 9999999,
            'building_alchemy' => 850,
            'protection_ticks_remaining' => 0,
            'infamy' => 0,
        ])->save();

        // just duplicate values, yolo
        $dominion2->fill([
            'peasants' => 30000,
            'resource_platinum' => 1000,
            'resource_mana' => 9999999,
            'building_alchemy' => 850,
            'protection_ticks_remaining' => 0,
            'infamy' => 0,
        ])->save();

        // 850 alch * 45 plat = 38,250 plat
        // 18k jobs * 2.7 plat = 48,600 plat

        $platToBeAdded = 86850;

        $this->assertEquals(18000, $populationCalculator->getPopulationEmployed($dominion1));
        $this->assertEquals($platToBeAdded, $productionCalculator->getPlatinumProduction($dominion1));
        $this->assertFalse($spellCalculator->isSpellActive($dominion1, 'midas_touch'));

        $this->assertEquals(18000, $populationCalculator->getPopulationEmployed($dominion2));
        $this->assertEquals($platToBeAdded, $productionCalculator->getPlatinumProduction($dominion2));
        $this->assertFalse($spellCalculator->isSpellActive($dominion2, 'midas_touch'));

        // cast self spell for dominion 2 ONLY

        $spellActionService->castSpell($dominion2, 'midas_touch');

        // Refresh active spells
        $dominion1->refresh();
        $this->assertFalse($spellCalculator->isSpellActive($dominion1, 'midas_touch'));
        $this->assertEquals($platToBeAdded * 1.0, $productionCalculator->getPlatinumProduction($dominion1));

        $dominion2->refresh();
        $this->assertTrue($spellCalculator->isSpellActive($dominion2, 'midas_touch'));
        $this->assertEquals(floor($platToBeAdded * 1.1), $productionCalculator->getPlatinumProduction($dominion2));

        $tickService->performTick($round);
        $dominion1->refresh();
        $dominion2->refresh();

        $this->assertEquals(1000 + $platToBeAdded * 1.0, $dominion1->resource_platinum);
        $this->assertEquals(floor(1000 + $platToBeAdded * 1.1), $dominion2->resource_platinum);
    }

    // https://github.com/WaveHack/OpenDominion/issues/227
    public function testTheProperAmountOfFoodGetsAddedOnTick()
    {
        $user = $this->createUser();
        $round = $this->createRound('-7 days');
        $tickService = app(TickService::class);
        // don't use a race that has food-related perks
        $race = \OpenDominion\Models\Race::where('name', 'Human')->first();
        $dominion = $this->createDominionWithLegacyStats($user, $round, $race);

        $productionCalculator = $this->app->make(ProductionCalculator::class);
        $spellActionService = $this->app->make(SpellActionService::class);
        $spellCalculator = $this->app->make(SpellCalculator::class);

        $dominion->fill([
            'peasants' => 7553 * 4, // each person eats 0.25 food /hr
            'resource_food' => 27487,
            'resource_mana' => 9999999,
            'building_farm' => 80,
            'military_draftees' => 0,
            'military_unit2' => 0,
            'military_spies' => 0,
            'military_wizards' => 0,
            'protection_ticks_remaining' => 0,
        ])->save();

        // 80 farms * 80 food * 1.075 human+prestige = 6880 food
        $this->assertEquals(6880, $productionCalculator->getFoodProduction($dominion));
        $this->assertEquals(7553, $productionCalculator->getFoodConsumption($dominion));
        $this->assertEquals(275, round($productionCalculator->getFoodDecay($dominion)));

        // 6880 - 7553 - 275 = -948 food
        $this->assertEquals(-948, $productionCalculator->getFoodNetChange($dominion));

        $spellActionService->castSpell($dominion, 'gaias_watch');

        // Refresh active spells
        $dominion->refresh();

        // 80 farms * 80 food * 1.175 human+gaias+prestige = 7520 food
        $this->assertEquals(7520, $productionCalculator->getFoodProduction($dominion));
        $this->assertEquals(7553, $productionCalculator->getFoodConsumption($dominion));
        $this->assertEquals(275, round($productionCalculator->getFoodDecay($dominion)));

        // 7520 - 7553 - 275 = -308
        $this->assertEquals(-308, $productionCalculator->getFoodNetChange($dominion));

        $tickService->precalculateTick($dominion);
        $tickService->performTick($round);
        $dominion->refresh();

        // 27487 food - 308 net change = 27179 food
        $this->assertEquals(27179, $dominion->resource_food);
    }

    /**
     * Planewalker Summoners produce 1 Elemental per 20 Summoners per hour,
     * queued onto training for 12 hours.
     */
    public function testPlanewalkerSummonsElementalsFromSummoners()
    {
        $dominion = $this->preparePlanewalkerDominion([
            'military_unit1' => 0,
            'military_unit2' => 0,
            'military_unit3' => 0,
            'military_unit4' => 60,
        ]);

        app(TickService::class)->performTick($dominion->round);

        // 60 Summoners / 20 per source = 3 Elementals queued.
        $this->seeInDatabase('dominion_queue', [
            'dominion_id' => $dominion->id,
            'source' => 'training',
            'resource' => 'military_unit1',
            'hours' => 12,
            'amount' => 3,
        ]);
    }

    /**
     * Cap is 3 target units per source unit (home + queued + returning combined).
     * 100 Summoners but 297 Elementals already accounted for → only 3 more should be summoned.
     */
    public function testPlanewalkerSummoningRespectsCap()
    {
        $dominion = $this->preparePlanewalkerDominion([
            'military_unit1' => 297,
            'military_unit4' => 100,
        ]);

        app(TickService::class)->performTick($dominion->round);

        // 100/20 = 5 ideal, cap = 3*100 - 297 = 3 remaining → produce 3.
        $this->seeInDatabase('dominion_queue', [
            'dominion_id' => $dominion->id,
            'source' => 'training',
            'resource' => 'military_unit1',
            'hours' => 12,
            'amount' => 3,
        ]);
    }

    /**
     * No production when source units below the per-source threshold.
     */
    public function testPlanewalkerSummoningSkipsWhenBelowThreshold()
    {
        $dominion = $this->preparePlanewalkerDominion([
            'military_unit1' => 0,
            'military_unit4' => 19,
        ]);

        app(TickService::class)->performTick($dominion->round);

        $this->dontSeeInDatabase('dominion_queue', [
            'dominion_id' => $dominion->id,
            'source' => 'training',
            'resource' => 'military_unit1',
        ]);
    }

    /**
     * Planar Focus halts Elemental/Golem summoning while active.
     */
    public function testPlanarFocusHaltsSummoning()
    {
        $dominion = $this->preparePlanewalkerDominion([
            'military_unit1' => 0,
            'military_unit4' => 60,
            'resource_mana' => 99999,
        ]);

        $this->app->make(SpellActionService::class)->castSpell($dominion, 'planar_focus');
        $dominion->refresh();

        app(TickService::class)->performTick($dominion->round);

        $this->dontSeeInDatabase('dominion_queue', [
            'dominion_id' => $dominion->id,
            'source' => 'training',
            'resource' => 'military_unit1',
        ]);
    }

    /**
     * Planar Focus adds raw research point production scaled to total land while active.
     */
    public function testPlanarFocusAddsResearchPointsPerAcre()
    {
        $dominion = $this->preparePlanewalkerDominion([
            'resource_mana' => 99999,
            'building_school' => 0,
        ]);

        $productionCalculator = $this->app->make(ProductionCalculator::class);
        $landCalculator = $this->app->make(\OpenDominion\Calculators\Dominion\LandCalculator::class);

        // Baseline: no schools, no active spells → 0 raw research.
        $this->assertEquals(0, $productionCalculator->getTechProductionRaw($dominion));

        $this->app->make(SpellActionService::class)->castSpell($dominion, 'planar_focus');
        $dominion->refresh();

        // 0.1 RP per acre of total land.
        $expected = $landCalculator->getTotalLand($dominion) * 0.1;
        $this->assertEquals($expected, $productionCalculator->getTechProductionRaw($dominion));
    }

    private function preparePlanewalkerDominion(array $overrides)
    {
        $user = $this->createUser();
        $round = $this->createRound('-7 days');
        $race = Race::where('key', 'planewalker')->firstOrFail();
        $dominion = $this->createDominionWithLegacyStats($user, $round, $race);
        $dominion->update($overrides);
        return $dominion->fresh();
    }

    public function testAbandonmentRevokesApiKey()
    {
        $user = $this->createUser();
        $round = $this->createRound('-7 days');
        $abandonedDominion = $this->createDominion($user, $round);
        $pendingDominion = $this->createDominion($this->createUser(), $round);
        $tickService = app(TickService::class);

        $abandonedDominion->update(['api_key' => 'abandoned-key', 'abandoned_at' => now()->startOfHour()]);
        $pendingDominion->update(['api_key' => 'pending-key', 'abandoned_at' => now()->addHours(12)->startOfHour()]);

        $tickService->checkForAbandonedDominions($round);

        $this->seeInDatabase('dominions', ['id' => $abandonedDominion->id, 'api_key' => null]);
        $this->seeInDatabase('dominions', ['id' => $pendingDominion->id, 'api_key' => 'pending-key']);
    }

    public function testDailyRankingsExcludeBots()
    {
        $round = $this->createRound('-7 days');
        $humanDominion = $this->createDominionWithLegacyStats($this->createUser(), $round);
        $botDominion = $this->createDominionWithLegacyStats($this->createUser(), $round);
        $botDominion->user_id = null;
        $botDominion->save();

        DB::table('daily_rankings')->insert([
            'round_id' => $round->id,
            'dominion_id' => $botDominion->id,
            'dominion_name' => $botDominion->name,
            'race_name' => $botDominion->race->name,
            'realm_number' => $botDominion->realm->number,
            'realm_name' => $botDominion->realm->name,
            'key' => 'largest-dominions',
            'value' => 999999,
            'rank' => 1,
        ]);

        app(TickService::class)->updateDailyRankings();

        $this->seeInDatabase('daily_rankings', ['dominion_id' => $humanDominion->id, 'key' => 'largest-dominions', 'rank' => 1]);
        $this->notSeeInDatabase('daily_rankings', ['dominion_id' => $botDominion->id]);
    }

    public function testExpiringBurningConvertsToRejuvenationWithDayExtension(): void
    {
        $round = $this->createRound('-23 days');
        $dominion = $this->createDominionWithLegacyStats($this->createUser(), $round);
        $burningSpell = Spell::where('key', 'burning')->firstOrFail();
        $rejuvenationSpell = Spell::where('key', 'rejuvenation')->firstOrFail();

        DominionSpell::create([
            'dominion_id' => $dominion->id,
            'spell_id' => $burningSpell->id,
            'duration' => 1,
            'cast_by_dominion_id' => $dominion->id,
        ]);

        app(TickService::class)->performTick($round);

        $this->notSeeInDatabase('dominion_spells', ['dominion_id' => $dominion->id, 'spell_id' => $burningSpell->id]);
        $this->seeInDatabase('dominion_spells', [
            'dominion_id' => $dominion->id,
            'spell_id' => $rejuvenationSpell->id,
            'duration' => $rejuvenationSpell->duration + 10,
        ]);
    }
}
