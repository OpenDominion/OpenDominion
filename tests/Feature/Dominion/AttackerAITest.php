<?php

namespace OpenDominion\Tests\Feature\Dominion;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use OpenDominion\Calculators\Dominion\Actions\TrainingCalculator;
use OpenDominion\Calculators\Dominion\LandCalculator;
use OpenDominion\Calculators\Dominion\MilitaryCalculator;
use OpenDominion\Calculators\Dominion\PopulationCalculator;
use OpenDominion\Calculators\Dominion\RangeCalculator;
use OpenDominion\Calculators\Dominion\SpellCalculator;
use OpenDominion\Exceptions\GameException;
use OpenDominion\Factories\DominionFactory;
use OpenDominion\Helpers\AIHelper;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\GameEvent;
use OpenDominion\Models\Race;
use OpenDominion\Models\Realm;
use OpenDominion\Models\Round;
use OpenDominion\Services\Dominion\Actions\InvadeActionService;
use OpenDominion\Services\Dominion\AIService;
use OpenDominion\Services\Dominion\InvasionService;
use OpenDominion\Services\Dominion\QueueService;
use OpenDominion\Tests\AbstractBrowserKitTestCase;

class AttackerAITest extends AbstractBrowserKitTestCase
{
    use DatabaseTransactions;

    protected AIHelper $aiHelper;

    protected AIService $aiService;

    protected MilitaryCalculator $militaryCalculator;

    protected QueueService $queueService;

    protected Round $round;

    protected Realm $graveyard;

    protected Dominion $attacker;

    protected Dominion $target;

    protected function setUp(): void
    {
        parent::setUp();

        global $mockRandomChance;
        $mockRandomChance = false;

        // Actions are refused during the first seconds of each hour (tick), so never run these at :00
        request()->server->set('REQUEST_TIME', now()->setMinute(30)->timestamp);

        $this->aiHelper = $this->app->make(AIHelper::class);
        $this->aiService = $this->app->make(AIService::class);
        $this->militaryCalculator = $this->app->make(MilitaryCalculator::class);
        $this->queueService = $this->app->make(QueueService::class);

        $this->round = $this->createRound('-7 days');
        $this->round->update(['mixed_alignment' => true]);

        $this->graveyard = Realm::create([
            'round_id' => $this->round->id,
            'alignment' => 'neutral',
            'number' => 0,
            'name' => 'The Graveyard',
        ]);

        $orc = Race::where('name', 'Orc')->firstOrFail();
        $human = Race::where('name', 'Human')->firstOrFail();

        $this->attacker = $this->createBot($orc, 1000, [
            'military_unit1' => 10000,
            'military_unit3' => 8000,
            'resource_boats' => 1000,
        ]);
        $this->attacker->update([
            'ai_enabled' => true,
            'ai_config' => $this->aiHelper->generateAttackerConfig($orc),
        ]);

        // 78% range, inside the attacker target band
        $this->target = $this->createBot($human, 780, [
            'military_unit2' => 2000,
        ]);
    }

    protected function tearDown(): void
    {
        global $mockRandomChance;
        $mockRandomChance = null;

        parent::tearDown();
    }

    /**
     * Creates a bot in the graveyard with no military other than the given attributes.
     */
    protected function createBot(Race $race, int $landSize, array $attributes = []): Dominion
    {
        $dominionFactory = $this->app->make(DominionFactory::class);
        $dominion = $dominionFactory->createRandomNonPlayer($this->graveyard, $race, $landSize);
        $dominion->queues()->delete();

        $dominion->update(array_merge([
            'morale' => 100,
            'prestige' => 250,
            'military_draftees' => 0,
            'military_unit1' => 0,
            'military_unit2' => 0,
            'military_unit3' => 0,
            'military_unit4' => 0,
        ], $attributes));

        return $dominion->refresh();
    }

    public function testHomeGuardDefenseIgnoresOffensiveUnits(): void
    {
        $homeGuardDefense = $this->aiService->getHomeGuardDefense($this->attacker);

        $this->attacker->military_unit4 = 5000;
        $this->assertEquals($homeGuardDefense, $this->aiService->getHomeGuardDefense($this->attacker));
        $this->assertGreaterThan($homeGuardDefense, $this->militaryCalculator->getDefensivePower($this->attacker));

        $this->queueService->queueResources('training', $this->attacker, ['military_unit3' => 100], 9);
        $this->assertGreaterThan($homeGuardDefense, $this->aiService->getHomeGuardDefense($this->attacker->refresh()));
    }

    public function testUnitSwapAppliesAtPrestigeThreshold(): void
    {
        $config = $this->attacker->ai_config;

        $this->attacker->prestige = 599;
        $unchanged = $this->aiService->applyUnitSwap($this->attacker, $config);
        $this->assertEquals('unit3', $unchanged['military'][0]['unit']);
        $this->assertEquals('unit1', $unchanged['offense']);
        $this->assertArrayHasKey('unit_swap', $unchanged);

        $this->attacker->prestige = 600;
        $swapped = $this->aiService->applyUnitSwap($this->attacker, $config);
        $this->assertEquals('unit3', $swapped['military'][0]['unit']);
        $this->assertEquals(['unit4' => 0.5, 'unit1' => 0.5], $swapped['offense']);
        $this->assertArrayNotHasKey('unit_swap', $swapped);
        $this->assertEquals($swapped, $this->attacker->refresh()->ai_config);
    }

    public function testTrainsDefenseBeforeOffense(): void
    {
        $landCalculator = $this->app->make(LandCalculator::class);
        $totalLand = $landCalculator->getTotalLandIncoming($this->attacker);
        $defenseRequired = $this->aiHelper->getDefenseForNonPlayer($this->round, $totalLand);

        $this->attacker->update([
            'military_unit1' => 0,
            'military_unit3' => 0,
            'military_draftees' => 2000,
            'resource_platinum' => 500000,
            'resource_lumber' => 500000,
            'resource_ore' => 500000,
        ]);
        $this->assertLessThan($defenseRequired, $this->aiService->getHomeGuardDefense($this->attacker));

        $this->aiService->trainAttackerMilitary($this->attacker, $this->attacker->ai_config, $totalLand);
        $this->attacker->refresh();
        $this->assertGreaterThan(0, $this->queueService->getTrainingQueueTotalByResource($this->attacker, 'military_unit3'));
        $this->assertEquals(0, $this->queueService->getTrainingQueueTotalByResource($this->attacker, 'military_unit1'));

        $this->attacker->queues()->delete();
        $this->attacker->update([
            'military_unit3' => 20000,
            'military_draftees' => 2000,
            'resource_platinum' => 500000,
        ]);
        $this->assertGreaterThanOrEqual($defenseRequired, $this->aiService->getHomeGuardDefense($this->attacker->refresh()));

        $this->aiService->trainAttackerMilitary($this->attacker, $this->attacker->ai_config, $totalLand);
        $this->attacker->refresh();
        $this->assertGreaterThan(0, $this->queueService->getTrainingQueueTotalByResource($this->attacker, 'military_unit1'));
        $this->assertEquals(0, $this->queueService->getTrainingQueueTotalByResource($this->attacker, 'military_unit3'));
    }

    public function testLateRoundOverridesUnitsFromItsDayWithoutSaving(): void
    {
        $config = $this->attacker->ai_config;
        $config['military'][0]['unit'] = 'unit2';
        $config['offense'] = 'unit4';
        $this->attacker->update(['ai_config' => $config, 'military_unit1' => 0, 'military_unit3' => 0]);

        $this->round->update(['start_date' => now()->subDays(23)]);
        $this->assertEquals($config, $this->aiService->applyLateRound($this->attacker->refresh()->load('round'), $config));

        $this->round->update(['start_date' => now()->subDays(24)]);
        $lateRound = $this->aiService->applyLateRound($this->attacker->refresh()->load('round'), $config);
        $this->assertEquals('unit3', $lateRound['military'][0]['unit']);
        $this->assertEquals('unit4', $lateRound['offense']);
        $this->assertEquals(['unit2' => 'unit3'], $lateRound['retrain']);
        $this->assertEquals(array_merge($config, ['late_round' => true]), $this->attacker->refresh()->ai_config);
    }

    public function testLateRoundIsCheckedOnceAndNeverReverts(): void
    {
        $config = $this->attacker->ai_config;
        $this->attacker->update(['military_unit1' => 0, 'military_unit3' => 30000, 'peasants' => 10000]);

        $this->aiService->applyLateRound($this->attacker->refresh(), $config);
        $savedConfig = $this->attacker->refresh()->ai_config;
        $this->assertTrue($savedConfig['late_round']);
        $this->assertEquals($config['offense'], $savedConfig['offense']);

        $this->attacker->update(['military_unit3' => 0]);
        $this->assertEquals('unit4', $this->aiService->applyLateRound($this->attacker->refresh(), $savedConfig)['offense']);
    }

    public function testLateRoundAppliesEarlyOnceMilitaryIsHeavy(): void
    {
        $populationCalculator = $this->app->make(PopulationCalculator::class);
        $config = $this->attacker->ai_config;
        $config['offense'] = ['unit4' => 0.5, 'unit1' => 0.5];

        $this->attacker->update(['military_unit1' => 0, 'military_unit3' => 0, 'peasants' => 10000]);
        $this->assertLessThan(75, $populationCalculator->getPopulationMilitaryPercentage($this->attacker->refresh()));
        $this->assertEquals($config, $this->aiService->applyLateRound($this->attacker, $config));

        $this->attacker->update(['military_unit3' => 30000]);
        $this->assertGreaterThanOrEqual(75, $populationCalculator->getPopulationMilitaryPercentage($this->attacker->refresh()));
        $this->assertEquals('unit4', $this->aiService->applyLateRound($this->attacker, $config)['offense']);
    }

    public function testOffenseIsSplitByPlatinumShares(): void
    {
        $this->attacker->update([
            'military_draftees' => 100000,
            'resource_platinum' => 1000000,
            'resource_lumber' => 1000000,
        ]);
        $costs = $this->app->make(TrainingCalculator::class)
            ->getTrainingCostsPerUnit($this->attacker->refresh());

        $this->aiService->trainOffense($this->attacker, ['unit4' => 0.5, 'unit1' => 0.5]);
        $this->attacker->refresh();

        $bonebreakers = $this->queueService->getTrainingQueueTotalByResource($this->attacker, 'military_unit4');
        $savages = $this->queueService->getTrainingQueueTotalByResource($this->attacker, 'military_unit1');
        $this->assertEquals((int) floor(500000 / $costs['unit4']['platinum']), $bonebreakers);
        $this->assertEquals((int) floor((1000000 - $bonebreakers * $costs['unit4']['platinum']) / $costs['unit1']['platinum']), $savages);
    }

    public function testOffenseMixTrainsEarlierUnitsFirstWhenDrafteesRunShort(): void
    {
        $this->attacker->update([
            'military_draftees' => 300,
            'resource_platinum' => 1000000,
            'resource_lumber' => 1000000,
        ]);

        $this->aiService->trainOffense($this->attacker->refresh(), ['unit4' => 0.5, 'unit1' => 0.5]);
        $this->attacker->refresh();

        $this->assertEquals(300, $this->queueService->getTrainingQueueTotalByResource($this->attacker, 'military_unit4'));
        $this->assertEquals(0, $this->queueService->getTrainingQueueTotalByResource($this->attacker, 'military_unit1'));
    }

    public function testRetrainReplacesGuardsWithVoodooMagiAndRefundsGuards(): void
    {
        $trainingCalculator = $this->app->make(TrainingCalculator::class);
        $this->attacker->update([
            'military_unit1' => 0,
            'military_unit2' => 20000,
            'military_unit3' => 0,
            'military_draftees' => 0,
            'resource_platinum' => 10000000,
        ]);
        $this->attacker->refresh();
        $costs = $trainingCalculator->getTrainingCostsPerUnit($this->attacker);
        $defenseMultiplier = $this->militaryCalculator->getDefensivePowerMultiplier($this->attacker);
        $defenseBefore = $this->militaryCalculator->getDefensivePower($this->attacker);
        $homeGuardBefore = $this->aiService->getHomeGuardDefense($this->attacker);

        $this->aiService->retrainUnits($this->attacker, ['retrain' => ['unit2' => 'unit3']]);
        $this->attacker->refresh();

        $released = 20000 - $this->attacker->military_unit2;
        $voodooMagi = $this->queueService->getTrainingQueueTotalByResource($this->attacker, 'military_unit3');
        $this->assertGreaterThan(0, $released);
        $this->assertEquals((int) ceil($released / 2), $voodooMagi);
        $this->assertEquals($released - $voodooMagi, $this->attacker->military_draftees);
        $this->assertGreaterThanOrEqual($homeGuardBefore, $this->aiService->getHomeGuardDefense($this->attacker));
        $this->assertLessThanOrEqual(0.02, round(($released * 3 * $defenseMultiplier) / $defenseBefore, 9));
        $this->assertEquals(
            10000000 - ($voodooMagi * $costs['unit3']['platinum']) + ($released * $costs['unit2']['platinum']),
            $this->attacker->resource_platinum
        );

        for ($run = 0; $run < 10; $run++) {
            $this->aiService->retrainUnits($this->attacker->refresh(), ['retrain' => ['unit2' => 'unit3']]);
        }
        $totalReleased = 20000 - $this->attacker->refresh()->military_unit2;
        $this->assertGreaterThan($released, $totalReleased);
        $this->assertLessThan(0.15, ($totalReleased * 3 * $defenseMultiplier) / $defenseBefore);
    }

    public function testRetrainRunsBeforeTrainingSoItIsNotStarvedOfPlatinum(): void
    {
        $this->round->update(['start_date' => now()->subDays(30)]);
        $this->attacker->update([
            'military_unit2' => 20000,
            'military_draftees' => 1000,
            'resource_platinum' => 500000,
            'resource_lumber' => 1000000,
        ]);

        $this->aiService->performAttackerActions($this->attacker->refresh()->load('round'), $this->attacker->ai_config);

        $this->assertLessThan(20000, $this->attacker->refresh()->military_unit2);
        $this->assertGreaterThan(0, $this->queueService->getTrainingQueueTotalByResource($this->attacker, 'military_unit3'));
    }

    public function testRetrainIsLimitedByPlatinum(): void
    {
        $this->attacker->update([
            'military_unit2' => 20000,
            'resource_platinum' => 0,
        ]);

        $this->aiService->retrainUnits($this->attacker->refresh(), ['retrain' => ['unit2' => 'unit3']]);

        $this->assertEquals(20000, $this->attacker->refresh()->military_unit2);
        $this->assertEquals(0, $this->queueService->getTrainingQueueTotalByResource($this->attacker, 'military_unit3'));
    }

    public function testAttackersWithLittleDefensiveOffenseCastAresCallHourly(): void
    {
        $this->attacker->spells()->detach();
        $this->attacker->update(['military_unit4' => 999, 'resource_platinum' => 0, 'resource_lumber' => 0]);
        $this->assertEquals(999, $this->aiService->getDefensiveOffense($this->attacker->refresh()));

        $this->aiService->performAttackerActions($this->attacker, $this->attacker->ai_config);

        $this->assertTrue($this->app->make(SpellCalculator::class)->isSpellActive($this->attacker->refresh(), 'ares_call'));
    }

    public function testDefensiveOffenseCountsReturningUnitsButNotTraining(): void
    {
        $this->attacker->update(['military_unit4' => 400]);
        $this->queueService->queueResources('invasion', $this->attacker, ['military_unit4' => 500], 6);
        $this->queueService->queueResources('training', $this->attacker, ['military_unit4' => 700], 6);

        $this->assertEquals(900, $this->aiService->getDefensiveOffense($this->attacker->refresh()));
    }

    public function testAttackersWithDefensiveOffenseOnlyCastAresCallAfterInvading(): void
    {
        $spellCalculator = $this->app->make(SpellCalculator::class);
        $this->assertContains('ares_call', $this->attacker->ai_config['spells']);
        $this->attacker->spells()->detach();
        $this->attacker->update(['military_unit1' => 0, 'military_unit4' => 5000, 'resource_platinum' => 0, 'resource_lumber' => 0]);

        $this->aiService->performAttackerActions($this->attacker->refresh(), $this->attacker->ai_config);
        $this->assertFalse($spellCalculator->isSpellActive($this->attacker->refresh(), 'ares_call'));
        $this->assertTrue($spellCalculator->isSpellActive($this->attacker, 'midas_touch'));

        $this->assertTrue($this->aiService->attemptInvasion($this->attacker, $this->attacker->ai_config));
        $this->assertTrue($spellCalculator->isSpellActive($this->attacker->refresh(), 'ares_call'));
        $this->assertGreaterThanOrEqual(AIService::ARMY_OUT_SPELLS_DEFENSIVE_OFFENSE_LIMIT, $this->aiService->getDefensiveOffense($this->attacker));
    }

    public function testAresCallIsNotCastWhenNoInvasionIsMade(): void
    {
        $this->attacker->spells()->detach();
        $this->target->update(['military_unit2' => 50000]);

        $this->assertFalse($this->aiService->attemptInvasion($this->attacker->refresh(), $this->attacker->ai_config));
        $this->assertFalse($this->app->make(SpellCalculator::class)->isSpellActive($this->attacker->refresh(), 'ares_call'));
    }

    public function testSurplusDrafteesAreReleasedDownToReserve(): void
    {
        $this->attacker->update(['military_draftees' => 1000]);
        $this->aiService->releaseSurplusDraftees($this->attacker->refresh());
        $this->assertEquals(1000, $this->attacker->refresh()->military_draftees);

        $this->attacker->update(['military_draftees' => 1001]);
        $this->aiService->releaseSurplusDraftees($this->attacker->refresh());
        $this->assertEquals(500, $this->attacker->refresh()->military_draftees);

        $this->attacker->update(['military_draftees' => 9000]);
        $this->aiService->releaseSurplusDraftees($this->attacker->refresh());
        $this->assertEquals(500, $this->attacker->refresh()->military_draftees);
    }

    public function testAttackerActionsReleaseSurplusDraftees(): void
    {
        $this->attacker->update([
            'military_draftees' => 5000,
            'resource_platinum' => 0,
            'resource_lumber' => 0,
            'resource_ore' => 0,
        ]);

        $this->aiService->performAttackerActions($this->attacker->refresh(), $this->attacker->ai_config);

        $this->assertEquals(500, $this->attacker->refresh()->military_draftees);
    }

    public function testRezonesBarrenLandTheBuildPlanDoesNotUse(): void
    {
        $landCalculator = $this->app->make(LandCalculator::class);
        $this->attacker->update([
            'land_mountain' => $this->attacker->land_mountain + 50,
            'resource_platinum' => 1000000,
        ]);
        $this->attacker->refresh();
        $this->assertEquals(50, $landCalculator->getBarrenLandByLandType($this->attacker)['mountain']);

        $totalLand = $landCalculator->getTotalLandIncoming($this->attacker);
        $this->aiService->rezoneForBuildPlan($this->attacker, $this->attacker->ai_config, $totalLand);

        $this->attacker->refresh();
        $this->assertEquals(0, $landCalculator->getBarrenLandByLandType($this->attacker)['mountain']);
        $this->assertEquals($totalLand, $landCalculator->getTotalLandIncoming($this->attacker));
    }

    public function testUnitsToSendIsEntireAvailableOffense(): void
    {
        $rangeCalculator = $this->app->make(RangeCalculator::class);
        $landRatio = $rangeCalculator->getDominionRange($this->attacker, $this->target) / 100;
        $targetDefense = $this->militaryCalculator->getDefensivePowerWithTemples($this->attacker, $this->target);
        $availableUnits = $this->aiService->getAvailableOffensiveUnits($this->attacker);

        $units = $this->aiService->getUnitsToSend($this->attacker, $this->target, $landRatio, $availableUnits, $targetDefense);

        $this->assertEquals(array_filter($availableUnits), $units);

        $this->assertNull($this->aiService->getUnitsToSend($this->attacker, $this->target, $landRatio, [1 => 10], $targetDefense));
        $this->assertEquals([1 => 10], $this->aiService->getUnitsToSend($this->attacker, $this->target, $landRatio, [1 => 10], $targetDefense, false));
    }

    public function testUnitsToSendHoldsBackOnlyWhatTheFiveFourRuleRequires(): void
    {
        $this->attacker->update(['military_unit1' => 40000]);
        $this->attacker->refresh();

        $invasionService = $this->app->make(InvasionService::class);
        $rangeCalculator = $this->app->make(RangeCalculator::class);
        $landRatio = $rangeCalculator->getDominionRange($this->attacker, $this->target) / 100;
        $targetDefense = $this->militaryCalculator->getDefensivePowerWithTemples($this->attacker, $this->target);
        $availableUnits = $this->aiService->getAvailableOffensiveUnits($this->attacker);
        $this->assertFalse($invasionService->passes54RatioRule($this->attacker, $this->target, $landRatio, array_filter($availableUnits)));

        $units = $this->aiService->getUnitsToSend($this->attacker, $this->target, $landRatio, $availableUnits, $targetDefense);

        $this->assertEquals([1], array_keys($units));
        $this->assertLessThan(40000, $units[1]);
        $this->assertTrue($invasionService->passes54RatioRule($this->attacker, $this->target, $landRatio, $units));
        $this->assertFalse($invasionService->passes54RatioRule($this->attacker, $this->target, $landRatio, [1 => $units[1] + 1]));
    }

    public function testAvailableOffensiveUnitsAreLimitedByBoats(): void
    {
        $boatCapacity = $this->militaryCalculator->getBoatCapacity($this->attacker);
        $this->attacker->resource_boats = 10;

        $this->assertEquals([1 => 10 * $boatCapacity, 4 => 0], $this->aiService->getAvailableOffensiveUnits($this->attacker));
    }

    public function testAttackerInvadesBotInGraveyard(): void
    {
        $this->assertTrue($this->aiService->attemptInvasion($this->attacker, $this->attacker->ai_config));

        $invasion = GameEvent::where('type', 'invasion')
            ->where('source_id', $this->attacker->id)
            ->where('target_id', $this->target->id)
            ->first();
        $this->assertNotNull($invasion);
        $this->assertTrue($invasion->data['result']['success']);
        $this->assertEquals(0, $this->attacker->refresh()->military_unit1);
    }

    public function testAttackerSkipsBotsThatRecentlyInvaded(): void
    {
        $invadeActionService = $this->app->make(InvadeActionService::class);
        // Inside the attacker's target band, so only the grace period keeps it safe
        $recentAttacker = $this->createBot($this->attacker->race, 780, [
            'military_unit1' => 10000,
            'military_unit3' => 8000,
            'resource_boats' => 1000,
        ]);
        $victim = $this->createBot($this->target->race, 780, ['military_unit2' => 2000]);
        $invadeActionService->invade($recentAttacker, $victim, [1 => 5000], false);
        $recentAttacker->update(['military_unit3' => 500]);
        $this->target->update(['military_unit2' => 50000]);
        $victim->update(['military_unit2' => 50000]);

        $this->assertEquals([$recentAttacker->id], $this->aiService->getRecentAttackerIds([$recentAttacker->id, $this->target->id]));
        $this->assertFalse($this->aiService->attemptInvasion($this->attacker->refresh(), $this->attacker->ai_config));
        $this->assertEquals(0, GameEvent::where('type', 'invasion')->where('target_id', $recentAttacker->id)->count());

        GameEvent::where('type', 'invasion')
            ->where('source_id', $recentAttacker->id)
            ->update(['created_at' => now()->subHours(3)->subMinute()]);

        $this->assertEquals([], $this->aiService->getRecentAttackerIds([$recentAttacker->id]));
        $this->assertTrue($this->aiService->attemptInvasion($this->attacker->refresh(), $this->attacker->ai_config));
        $this->assertEquals(1, GameEvent::where('type', 'invasion')->where('target_id', $recentAttacker->id)->count());
    }

    public function testAttackSpellsAreCastOnlyWhenLookingForTargets(): void
    {
        $spellCalculator = $this->app->make(SpellCalculator::class);

        $this->aiService->castSpells($this->attacker, $this->attacker->ai_config);
        $this->assertFalse($spellCalculator->isSpellActive($this->attacker->refresh(), 'bloodrage'));

        $this->attacker->update(['military_unit1' => 100]);
        $this->aiService->attemptInvasion($this->attacker, $this->attacker->ai_config);
        $this->assertFalse($spellCalculator->isSpellActive($this->attacker->refresh(), 'bloodrage'));

        $this->attacker->update(['military_unit1' => 10000]);
        $this->assertTrue($this->aiService->attemptInvasion($this->attacker, $this->attacker->ai_config));
        $this->assertTrue($spellCalculator->isSpellActive($this->attacker->refresh(), 'bloodrage'));
    }

    public function testVampireCastsFeastOfBloodAndSendsBloodreavers(): void
    {
        $vampire = Race::where('name', 'Vampire')->firstOrFail();
        $attacker = $this->createBot($vampire, 1000, [
            'military_unit3' => 8000,
            'military_unit4' => 10000,
        ]);
        $attacker->update([
            'ai_enabled' => true,
            'ai_config' => $this->aiHelper->generateAttackerConfig($vampire),
        ]);

        $this->assertTrue($this->aiService->attemptInvasion($attacker, $attacker->ai_config));

        $invasion = GameEvent::where('type', 'invasion')
            ->where('source_id', $attacker->id)
            ->first();
        $this->assertNotNull($invasion);
        $this->assertTrue($invasion->data['result']['success']);
        $this->assertEquals([4], array_keys(array_filter($invasion->data['attacker']['unitsSent'])));
        $this->assertTrue($this->app->make(SpellCalculator::class)->isSpellActive($attacker->refresh(), 'feast_of_blood'));
        $this->assertEquals(8000, $attacker->military_unit3);
    }

    public function testAttackerSkipsTargetsItCannotBreak(): void
    {
        $this->target->update(['military_unit2' => 50000]);

        $this->assertFalse($this->aiService->attemptInvasion($this->attacker, $this->attacker->ai_config));
        $this->assertEquals(0, GameEvent::where('type', 'invasion')->where('source_id', $this->attacker->id)->count());
    }

    public function testAttackerSkipsTargetsBelowTheRangeBand(): void
    {
        $this->target->update(['land_plain' => $this->target->land_plain - 40]);
        $this->assertFalse($this->aiService->attemptInvasion($this->attacker, $this->dueConfig()));
        $this->assertEquals(0, GameEvent::where('type', 'invasion')->where('source_id', $this->attacker->id)->count());

        $this->target->update(['land_plain' => $this->target->land_plain + 40]);
        $this->assertTrue($this->aiService->attemptInvasion($this->attacker->refresh(), $this->attacker->ai_config));
    }

    public function testAttackerSkipsTargetsAboveTheFallbackRange(): void
    {
        $this->target->update(['land_plain' => $this->target->land_plain + 240]);

        $this->assertFalse($this->aiService->attemptInvasion($this->attacker, $this->dueConfig()));
        $this->assertEquals(0, GameEvent::where('type', 'invasion')->where('source_id', $this->attacker->id)->count());
    }

    public function testTargetsAboveTheRangeBandAreOnlyUsedWhenTheBandIsEmpty(): void
    {
        $this->target->update(['land_plain' => $this->target->land_plain + 170]);
        $smallerTarget = $this->createBot($this->target->race, 880, ['military_unit2' => 2000]);

        $this->assertEquals([$smallerTarget->id, $this->target->id], $this->aiService->getTargetCandidates($this->attacker)->pluck('id')->all());

        $bandTarget = $this->createBot($this->target->race, 780, ['military_unit2' => 2000]);
        $this->assertEquals([$bandTarget->id], $this->aiService->getTargetCandidates($this->attacker)->pluck('id')->all());
    }

    public function testAttackerSkipsTargetSearchWithoutEnoughOffense(): void
    {
        $this->attacker->update(['military_unit1' => 100]);

        $this->assertFalse($this->aiService->attemptInvasion($this->attacker, $this->attacker->ai_config));
    }

    public function testInvasionPreCheckIsSkippedOnDayOne(): void
    {
        $this->target->update(['military_unit2' => 0]);
        $this->attacker->update(['military_unit1' => 2000]);

        $this->assertFalse($this->aiService->attemptInvasion($this->attacker, $this->attacker->ai_config));

        $this->round->update(['start_date' => now()->subHours(1)->startOfHour()]);

        $this->assertTrue($this->aiService->attemptInvasion($this->attacker->refresh()->load('round'), $this->attacker->ai_config));
    }

    public function testAttackerWaitsForReturningUnits(): void
    {
        $this->queueService->queueResources('invasion', $this->attacker, ['military_unit1' => 100], 6);

        $this->assertFalse($this->aiService->attemptInvasion($this->attacker->refresh(), $this->attacker->ai_config));
        $this->assertEquals(0, GameEvent::where('type', 'invasion')->where('source_id', $this->attacker->id)->count());
    }

    public function testAttackerNeverTargetsHumans(): void
    {
        $this->target->update(['user_id' => $this->createUser()->id]);

        $this->assertFalse($this->aiService->attemptInvasion($this->attacker, $this->attacker->ai_config));
        $this->assertEquals(0, GameEvent::where('type', 'invasion')->where('source_id', $this->attacker->id)->count());
    }

    public function testInvasionMinuteAvoidsTickAndHourlyRun(): void
    {
        $allowedMinutes = collect(AIService::INVASION_MINUTES);
        $hour = now()->startOfHour();

        $minutes = collect(range(0, 47))->map(fn (int $hours) => $this->aiService->getInvasionMinute($this->attacker, $hour->copy()->addHours($hours)));

        $this->assertTrue($minutes->every(fn (int $minute) => $allowedMinutes->contains($minute)));
        $this->assertGreaterThan(1, $minutes->unique()->count());
        $this->assertEquals($minutes[0], $this->aiService->getInvasionMinute($this->attacker, $hour->copy()->addMinutes(59)));
    }

    public function testScheduledInvasionsOnlyRunAtTheAttackersMinute(): void
    {
        $hour = now()->startOfHour();
        $minute = $this->aiService->getInvasionMinute($this->attacker, $hour);
        $otherMinute = $minute === 5 ? 10 : 5;

        $this->aiService->executeRoundInvasions($this->round, $hour->copy()->setMinute($otherMinute));
        $this->aiService->executeRoundInvasions($this->round, $hour->copy()->setMinute($minute + 1));
        $this->assertEquals(0, GameEvent::where('type', 'invasion')->where('source_id', $this->attacker->id)->count());

        $this->aiService->executeRoundInvasions($this->round, $hour->copy()->setMinute($minute));
        $this->assertEquals(1, GameEvent::where('type', 'invasion')->where('source_id', $this->attacker->id)->count());
    }

    public function testHourlyAttackerActionsDoNotInvade(): void
    {
        $this->aiService->performActions($this->attacker);

        $this->assertEquals(0, GameEvent::where('type', 'invasion')->where('source_id', $this->attacker->id)->count());
    }

    public function testExplorerBotsDoNotInvade(): void
    {
        $this->attacker->update(['ai_config' => $this->aiHelper->generateConfig($this->attacker->race)]);

        $this->aiService->performActions($this->attacker->refresh());

        $this->assertEquals(0, GameEvent::where('type', 'invasion')->where('source_id', $this->attacker->id)->count());
    }

    public function testConsecutiveInvasionsDoNotShareResults(): void
    {
        $invadeActionService = $this->app->make(InvadeActionService::class);
        $secondAttacker = $this->createBot($this->attacker->race, 1000, [
            'military_unit1' => 10000,
            'military_unit3' => 8000,
            'resource_boats' => 1000,
        ]);
        $secondTarget = $this->createBot($this->target->race, 780, ['military_unit2' => 2000]);

        $invadeActionService->invade($this->attacker, $this->target, [1 => 5000], false);
        $invadeActionService->invade($secondAttacker, $secondTarget, [1 => 5000], false);

        $events = GameEvent::where('type', 'invasion')
            ->whereIn('source_id', [$this->attacker->id, $secondAttacker->id])
            ->get();
        $this->assertCount(2, $events);
        foreach ($events as $event) {
            $this->assertEquals($event->data['defender']['landLost'], array_sum($event->data['attacker']['landConquered']));
        }
        $this->assertEquals(
            array_sum($events->firstWhere('source_id', $secondAttacker->id)->data['attacker']['landConquered']),
            $secondTarget->refresh()->stat_total_land_lost
        );
    }

    public function testRealmmatesCanOnlyInvadeEachOtherInGraveyard(): void
    {
        $invadeActionService = $this->app->make(InvadeActionService::class);
        $invadeActionService->invade($this->attacker, $this->target, [1 => 5000], false);

        $this->assertEquals(1, GameEvent::where('type', 'invasion')->where('source_id', $this->attacker->id)->count());
    }

    /**
     * Returns the attacker's config with its scheduled attack already due.
     */
    protected function dueConfig(): array
    {
        $config = $this->attacker->ai_config;
        $config['next_attack_at'] = now()->subMinute()->timestamp;
        $this->attacker->update(['ai_config' => $config]);

        return $config;
    }

    public function testAttackerSkirmishesWhenDueAndUnableToBreak(): void
    {
        $this->target->update(['military_unit2' => 50000]);
        $targetLand = $this->app->make(LandCalculator::class)->getTotalLand($this->target);

        $this->assertTrue($this->aiService->attemptInvasion($this->attacker, $this->dueConfig()));

        $invasion = GameEvent::where('type', 'invasion')->where('source_id', $this->attacker->id)->firstOrFail();
        $this->assertTrue($invasion->data['result']['success']);
        $this->assertTrue($invasion->data['result']['skirmish']);
        $this->assertLessThan($invasion->data['defender']['dp'], $invasion->data['attacker']['op']);
        $this->assertEquals($targetLand - $invasion->data['defender']['landLost'], $this->app->make(LandCalculator::class)->getTotalLand($this->target->refresh()));

        $config = $this->attacker->refresh()->ai_config;
        $this->assertEqualsWithDelta(now()->timestamp, $config['last_attack_at'], 5);
        $this->assertGreaterThanOrEqual(now()->addHours(AIService::ATTACK_INTERVAL_MIN_HOURS)->subMinute()->timestamp, $config['next_attack_at']);
        $this->assertLessThanOrEqual(now()->addHours(AIService::ATTACK_INTERVAL_MAX_HOURS)->addMinute()->timestamp, $config['next_attack_at']);
    }

    public function testAttackerDoesNotSkirmishBeforeItIsDue(): void
    {
        $this->target->update(['military_unit2' => 50000]);

        $this->assertFalse($this->aiService->attemptInvasion($this->attacker, $this->attacker->ai_config));

        $this->assertEquals(0, GameEvent::where('type', 'invasion')->where('source_id', $this->attacker->id)->count());
        $this->assertGreaterThan(now()->timestamp, $this->attacker->refresh()->ai_config['next_attack_at']);
    }

    public function testDueAttackerBreaksTargetsItCanInsteadOfSkirmishing(): void
    {
        $this->assertTrue($this->aiService->attemptInvasion($this->attacker, $this->dueConfig()));

        $invasion = GameEvent::where('type', 'invasion')->where('source_id', $this->attacker->id)->firstOrFail();
        $this->assertArrayNotHasKey('skirmish', $invasion->data['result']);
        $this->assertGreaterThan($invasion->data['defender']['dp'], $invasion->data['attacker']['op']);
    }

    public function testNaturalHitsScheduleTheNextAttack(): void
    {
        $this->assertTrue($this->aiService->attemptInvasion($this->attacker, $this->attacker->ai_config));

        $config = $this->attacker->refresh()->ai_config;
        $this->assertEqualsWithDelta(now()->timestamp, $config['last_attack_at'], 5);
        $this->assertGreaterThanOrEqual(now()->addHours(AIService::ATTACK_INTERVAL_MIN_HOURS)->subMinute()->timestamp, $config['next_attack_at']);
    }

    public function testBlockedDueAttackerKeepsItsSchedule(): void
    {
        $config = $this->dueConfig();
        $this->queueService->queueResources('invasion', $this->attacker, ['military_unit1' => 100], 6);

        $this->assertFalse($this->aiService->attemptInvasion($this->attacker->refresh(), $config));
        $this->assertEquals($config['next_attack_at'], $this->attacker->refresh()->ai_config['next_attack_at']);
    }

    public function testMissingScheduleIsAnchoredToSpawn(): void
    {
        $config = $this->aiService->ensureAttackSchedule($this->attacker, $this->attacker->ai_config);

        $this->assertArrayNotHasKey('last_attack_at', $config);
        $this->assertGreaterThanOrEqual($this->attacker->created_at->copy()->addHours(AIService::ATTACK_INTERVAL_MIN_HOURS)->timestamp, $config['next_attack_at']);
        $this->assertLessThanOrEqual($this->attacker->created_at->copy()->addHours(AIService::ATTACK_INTERVAL_MAX_HOURS)->timestamp, $config['next_attack_at']);
        $this->assertEquals($config, $this->attacker->refresh()->ai_config);
        $this->assertEquals($config, $this->aiService->ensureAttackSchedule($this->attacker, $config));
    }

    public function testMissingScheduleOfStalledAttackerIsSpreadOverTheNextInterval(): void
    {
        $invasion = GameEvent::create([
            'round_id' => $this->round->id,
            'source_type' => Dominion::class,
            'source_id' => $this->attacker->id,
            'target_type' => Dominion::class,
            'target_id' => $this->target->id,
            'type' => 'invasion',
            'data' => [],
        ]);
        $invasion->created_at = now()->subHours(100);
        $invasion->save();

        $config = $this->aiService->ensureAttackSchedule($this->attacker, $this->attacker->ai_config);

        $this->assertEqualsWithDelta(now()->subHours(100)->timestamp, $config['last_attack_at'], 5);
        $this->assertGreaterThanOrEqual(now()->timestamp, $config['next_attack_at']);
        $this->assertLessThanOrEqual(now()->addHours(AIService::ATTACK_INTERVAL_MIN_HOURS)->timestamp, $config['next_attack_at']);
    }

    public function testAttackIntervalStaysInBoundsAndSwingsBackFromTheLastGap(): void
    {
        mt_srand(1);
        $afterShortGap = collect(range(1, 500))->map(fn () => $this->aiService->rollAttackInterval(AIService::ATTACK_INTERVAL_MIN_HOURS));
        $afterLongGap = collect(range(1, 500))->map(fn () => $this->aiService->rollAttackInterval(AIService::ATTACK_INTERVAL_MAX_HOURS + 100));
        $withoutGap = collect(range(1, 500))->map(fn () => $this->aiService->rollAttackInterval());
        mt_srand();

        $midpoint = (AIService::ATTACK_INTERVAL_MIN_HOURS + AIService::ATTACK_INTERVAL_MAX_HOURS) / 2;
        foreach ([$afterShortGap, $afterLongGap, $withoutGap] as $intervals) {
            $this->assertGreaterThanOrEqual(AIService::ATTACK_INTERVAL_MIN_HOURS, $intervals->min());
            $this->assertLessThanOrEqual(AIService::ATTACK_INTERVAL_MAX_HOURS, $intervals->max());
        }
        $this->assertGreaterThan($midpoint + 2, $afterShortGap->avg());
        $this->assertLessThan($midpoint - 2, $afterLongGap->avg());
        $this->assertEqualsWithDelta($midpoint, $withoutGap->avg(), 2);
    }

    public function testTargetCandidatesPreferBotsNotInvadedRecently(): void
    {
        $freshTarget = $this->createBot($this->target->race, 780, ['military_unit2' => 2000]);
        $invader = $this->createBot($this->target->race, 1000);
        GameEvent::create([
            'round_id' => $this->round->id,
            'source_type' => Dominion::class,
            'source_id' => $invader->id,
            'target_type' => Dominion::class,
            'target_id' => $this->target->id,
            'type' => 'invasion',
            'data' => ['result' => ['success' => true, 'overwhelmed' => false]],
            'created_at' => now()->subHours(5),
        ]);

        for ($run = 0; $run < 5; $run++) {
            $candidates = $this->aiService->getTargetCandidates($this->attacker->refresh());
            $this->assertEquals([$freshTarget->id, $this->target->id], $candidates->pluck('id')->all());
        }
    }

    public function testBotInvasionsReduceLandLostButNotLandGained(): void
    {
        $fullLandLost = $this->militaryCalculator->getLandLost($this->attacker, $this->target);

        $this->app->make(InvadeActionService::class)->invade($this->attacker, $this->target, [1 => 5000], false);

        $invasion = GameEvent::where('type', 'invasion')->where('source_id', $this->attacker->id)->firstOrFail();
        $expectedLandLost = (int) round($fullLandLost * MilitaryCalculator::BOT_INVASION_LAND_LOSS_RATIO);
        $this->assertEquals($expectedLandLost, $invasion->data['defender']['landLost']);
        $this->assertEquals($expectedLandLost, array_sum($invasion->data['attacker']['landConquered']));
        $this->assertEqualsWithDelta($fullLandLost * (1 + MilitaryCalculator::LAND_GEN_RATIO), $invasion->data['attacker']['landGained'], 7);
    }

    public function testOnlyBotsInTheGraveyardAreBotInvasions(): void
    {
        $invadeActionService = $this->app->make(InvadeActionService::class);
        $this->assertTrue($invadeActionService->isBotInvasion($this->attacker, $this->target));

        $this->target->user_id = $this->createUser()->id;
        $this->assertFalse($invadeActionService->isBotInvasion($this->attacker, $this->target));
        $this->assertFalse($invadeActionService->isBotInvasion($this->target, $this->attacker));

        $this->target->user_id = null;
        $this->target->realm_id = $this->createRealm($this->round, 'neutral')->id;
        $this->assertFalse($invadeActionService->isBotInvasion($this->attacker, $this->target->load('realm')));
    }

    public function testInvasionsOutsideBotInvasionsKeepNormalLandLoss(): void
    {
        $this->target->update(['realm_id' => $this->createRealm($this->round, 'neutral')->id]);
        $fullLandLost = $this->militaryCalculator->getLandLost($this->attacker, $this->target);

        $this->app->make(InvadeActionService::class)->invade($this->attacker, $this->target->refresh(), [1 => 5000], false);

        $invasion = GameEvent::where('type', 'invasion')->where('source_id', $this->attacker->id)->firstOrFail();
        $this->assertEquals($fullLandLost, $invasion->data['defender']['landLost']);
        $this->assertEquals($fullLandLost, array_sum($invasion->data['attacker']['landGenerated']));
    }

    public function testSkirmishesAreOnlyAllowedBetweenBots(): void
    {
        $this->target->update(['realm_id' => $this->createRealm($this->round, 'neutral')->id]);

        $this->expectException(GameException::class);
        $this->app->make(InvadeActionService::class)->invade($this->attacker, $this->target->refresh(), [1 => 5000], false, 0, true);
    }

    public function testSkirmishesWinWithNormalCasualties(): void
    {
        $this->target->update(['military_unit2' => 50000]);

        $this->app->make(InvadeActionService::class)->invade($this->attacker, $this->target->refresh(), [1 => 5000], false, 0, true);

        $invasion = GameEvent::where('type', 'invasion')->where('source_id', $this->attacker->id)->firstOrFail();
        $this->assertTrue($invasion->data['result']['success']);
        $this->assertFalse($invasion->data['result']['overwhelmed']);
        $this->assertGreaterThan(0, $invasion->data['attacker']['unitsLost'][1]);
        $this->assertLessThanOrEqual((int) ceil(5000 * 0.085), $invasion->data['attacker']['unitsLost'][1]);
        $this->assertGreaterThan(0, array_sum($invasion->data['attacker']['landConquered']));
    }
}
