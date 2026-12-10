<?php

namespace OpenDominion\Tests\Unit\Services\Action;

use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use LogicException;
use Notification;
use OpenDominion\Calculators\Dominion\HeroCalculator;
use OpenDominion\Exceptions\GameException;
use OpenDominion\Helpers\NotificationHelper;
use OpenDominion\Helpers\ValuablesHelper;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\DominionSpell;
use OpenDominion\Models\Hero;
use OpenDominion\Models\Race;
use OpenDominion\Models\Round;
use OpenDominion\Models\Spell;
use OpenDominion\Models\Valuable;
use OpenDominion\Models\ValuablesTracking;
use OpenDominion\Notifications\WebNotification;
use OpenDominion\Services\Dominion\Actions\EspionageActionService;
use OpenDominion\Tests\AbstractBrowserKitTestCase;

class EspionageActionServiceTest extends AbstractBrowserKitTestCase
{
    use DatabaseTransactions;

    /** @var EspionageActionService */
    protected $espionageActionService;

    /** @var Round */
    protected $round;

    /** @var Dominion */
    protected $dominion;

    /** @var Dominion */
    protected $target;

    protected function setUp(): void
    {
        parent::setUp();

        $user = $this->createAndImpersonateUser();
        $this->round = $this->createRound('-4 days midnight');

        $this->dominion = $this->createDominionWithLegacyStats($user, $this->round, Race::where('name', 'Halfling')->firstOrFail());
        $this->dominion->protection_ticks_remaining = 0;
        $this->dominion->land_plain = 10000;

        $targetUser = $this->createUser();
        $this->target = $this->createDominionWithLegacyStats($targetUser, $this->round, Race::where('name', 'Nomad')->firstOrFail());
        $this->target->protection_ticks_remaining = 0;
        $this->target->land_plain = 10000;

        $this->espionageActionService = $this->app->make(EspionageActionService::class);

        global $mockRandomChance;
        $mockRandomChance = false;
    }

    public function testPerformOperation_SameSpa_LoseQuarterPercent()
    {
        // Arrange
        $this->dominion->military_spies = 5000;
        $this->target->military_spies = 5000;

        // Act
        $this->espionageActionService->performOperation($this->dominion, 'barracks_spy', $this->target);

        // Assert
        $this->assertEquals(4988, $this->dominion->military_spies);
    }

    public function testPerformOperation_MuchLowerSpa_LoseMaxOnePercent()
    {
        // Arrange
        $this->dominion->military_spies = 5000;
        $this->target->military_spies = 50000;

        // Act
        $this->espionageActionService->performOperation($this->dominion, 'barracks_spy', $this->target);

        // Assert
        $this->assertEquals(4950, $this->dominion->military_spies);
    }

    public function testPerformOperation_MuchHigherSpa_LoseQuarterPercent()
    {
        // Arrange
        $this->dominion->military_spies = 5000;
        $this->target->military_spies = 500;

        // Act
        $this->espionageActionService->performOperation($this->dominion, 'barracks_spy', $this->target);

        // Assert
        $this->assertEquals(4988, $this->dominion->military_spies);
    }

    public function testPerformOperation_SameSpa_LoseMilitary()
    {
        // Arrange
        $this->dominion->military_unit3 = 20000;
        $this->target->military_spies = 3000;

        // Act
        $this->espionageActionService->performOperation($this->dominion, 'barracks_spy', $this->target);

        // Assert
        $this->assertEquals(19997, $this->dominion->military_unit3);
    }

    public function testFailedOperation_DemonTarget_CharmsAllSpiesLost()
    {
        // Arrange
        $demon = $this->createSuccubusOnlyDemonTarget();
        $this->dominion->military_spies = 5000;
        $demon->military_spies = 50000;

        // Act
        $this->espionageActionService->performOperation($this->dominion, 'barracks_spy', $demon);

        // Assert
        $spiesLost = 5000 - $this->dominion->military_spies;
        $this->assertGreaterThan(1, $spiesLost);
        $this->assertEquals(50000 + $spiesLost, $demon->military_spies);
        $this->assertEquals($spiesLost, $demon->stat_spies_charmed);
    }

    public function testFailedOperation_DemonTargetBothInBlackGuard_CharmsOnlySpiesNotRequeued()
    {
        // Arrange
        $demon = $this->createSuccubusOnlyDemonTarget();
        $this->dominion->military_spies = 5000;
        $demon->military_spies = 50000;
        $this->dominion->black_guard_active_at = now()->subHour();
        $demon->black_guard_active_at = now()->subHour();

        // Act
        $this->espionageActionService->performOperation($this->dominion, 'barracks_spy', $demon);

        // Assert
        $spiesLost = 5000 - $this->dominion->military_spies;
        $spiesRequeued = (int) floor(0.75 * $spiesLost);
        $this->assertGreaterThan(1, $spiesLost);
        $this->assertEquals($spiesRequeued, $this->dominion->queues()->where('resource', 'military_spies')->sum('amount'));
        $this->assertEquals(50000 + $spiesLost - $spiesRequeued, $demon->military_spies);
        $this->assertLessThanOrEqual(
            5000 + 50000,
            $this->dominion->military_spies + $spiesRequeued + $demon->military_spies,
            'Failed ops between Black Guard members must not create spies'
        );
    }

    public function testFailedOperation_DemonTarget_DoesNotCharmAssassinsReturnedAsSpies()
    {
        // Arrange
        $demon = $this->createSuccubusOnlyDemonTarget();
        $this->dominion->military_spies = 0;
        $this->dominion->military_assassins = 5000;
        $demon->military_spies = 50000;

        // Act
        $this->espionageActionService->performOperation($this->dominion, 'barracks_spy', $demon);

        // Assert
        $assassinsLost = 5000 - $this->dominion->military_assassins;
        $spiesReturned = (int) floor(0.50 * $assassinsLost);
        $this->assertGreaterThan(1, $assassinsLost);
        $this->assertEquals($spiesReturned, $this->dominion->queues()->where('resource', 'military_spies')->sum('amount'));
        $this->assertEquals(50000 + $assassinsLost - $spiesReturned, $demon->military_spies);
    }

    /**
     * Creates a Demon target whose entire army is Succubi (100% charm rate).
     *
     * @return Dominion
     */
    protected function createSuccubusOnlyDemonTarget(): Dominion
    {
        $demon = $this->createDominionWithLegacyStats($this->createUser(), $this->round, Race::where('key', 'demon')->firstOrFail());
        $demon->protection_ticks_remaining = 0;
        $demon->land_plain = 10000;
        $demon->military_unit1 = 0;
        $demon->military_unit2 = 0;
        $demon->military_unit3 = 1000;
        $demon->military_unit4 = 0;
        $demon->racial_value = 0;
        $demon->stat_spies_charmed = 0;

        return $demon;
    }

    public function testStealPlatinum_TargetFullyProtectedByProduction_StealsZero()
    {
        global $mockRandomChance;
        $mockRandomChance = true;

        // Arrange: target's platinum production exceeds its stockpile, so the
        // protected floor covers the whole stockpile and nothing can be taken.
        $this->dominion->military_spies = 100000;
        $this->target->military_spies = 0;
        $this->target->resource_platinum = 1000;       // tiny stockpile
        $this->target->building_alchemy = 1000;        // 1000 * 45 = 45000 raw production

        $platinumBefore = $this->dominion->resource_platinum;

        // Act
        $result = $this->espionageActionService->performOperation($this->dominion, 'steal_platinum', $this->target);

        // Assert
        $this->assertTrue($result['success']);
        $this->assertEquals($platinumBefore, $this->dominion->resource_platinum);
        $this->assertEquals(1000, $this->target->resource_platinum);
    }

    public function testStealMana_AttackerWithZeroProduction_UsesPerAcreFloor()
    {
        global $mockRandomChance;
        $mockRandomChance = true;

        // Arrange: attacker has no towers/wizard guilds, target sits on a large
        // unprotected mana pile. The per-acre floor (2/acre) should be the
        // binding self_production cap, not zero.
        $this->dominion->military_spies = 100000;
        $this->dominion->building_tower = 0;
        $this->dominion->building_wizard_guild = 0;
        $this->target->military_spies = 0;
        $this->target->building_tower = 0;             // no protection
        $this->target->building_wizard_guild = 0;
        $this->target->resource_mana = 100000000;      // huge so target_amount isn't binding

        // Act
        $result = $this->espionageActionService->performOperation($this->dominion, 'steal_mana', $this->target);

        // Assert
        $this->assertTrue($result['success']);
        $this->assertGreaterThan(0, $this->dominion->resource_mana);
    }

    public function testStealPlatinum_SmallerTarget_AppliesSizePenalty()
    {
        global $mockRandomChance;
        $mockRandomChance = true;

        // Arrange: shrink target so range ≈ 75%. With curve max(r^4.5, 0.01),
        // 0.75^4.5 ≈ 0.274, so the smaller-target take should be roughly 27%
        // of the same-size take (allowing some rounding slack).
        $this->dominion->military_spies = 100000;
        $this->target->military_spies = 0;
        $this->target->resource_platinum = 100000000;  // huge so target_amount isn't binding
        $this->target->building_alchemy = 0;            // no protection
        $this->target->peasants = 0;                    // no peasant protection

        // Same-size baseline
        $sameSizePlatinumBefore = $this->dominion->resource_platinum;
        $this->espionageActionService->performOperation($this->dominion, 'steal_platinum', $this->target);
        $sameSizeStolen = $this->dominion->resource_platinum - $sameSizePlatinumBefore;
        $this->assertGreaterThan(0, $sameSizeStolen);

        // Reset attacker spy strength so we can perform another op
        $this->dominion->spy_strength = 100;

        // Shrink target to ~75% range
        $shrinkBy = $this->totalLand($this->target) - (int) round($this->totalLand($this->dominion) * 0.75);
        $this->target->land_plain -= $shrinkBy;

        $smallerPlatinumBefore = $this->dominion->resource_platinum;
        $this->espionageActionService->performOperation($this->dominion, 'steal_platinum', $this->target);
        $smallerStolen = $this->dominion->resource_platinum - $smallerPlatinumBefore;

        // Expect ~27% (0.75^4.5), allow a 5pp window.
        $ratio = $smallerStolen / $sameSizeStolen;
        $this->assertGreaterThan(0.22, $ratio);
        $this->assertLessThan(0.32, $ratio);
    }

    public function testStealPlatinum_TargetOutOfRange_StillThrows()
    {
        // Arrange: shrink target far below the non-guard range floor (40%).
        $this->dominion->military_spies = 100000;
        $shrinkBy = $this->totalLand($this->target) - (int) round($this->totalLand($this->dominion) * 0.30);
        $this->target->land_plain -= $shrinkBy;

        // Assert: isInRange still blocks below MINIMUM_RANGE = 0.4.
        $this->expectException(GameException::class);
        $this->espionageActionService->performOperation($this->dominion, 'steal_platinum', $this->target);
    }

    public function testStealPlatinum_BotTarget_Throws()
    {
        $this->dominion->military_spies = 100000;
        $this->target->user_id = null;
        $this->target->save();

        $this->expectException(GameException::class);
        $this->expectExceptionMessage('cannot perform resource theft on bots');
        $this->espionageActionService->performOperation($this->dominion, 'steal_platinum', $this->target);
    }

    public function testStealPlatinum_DuringEarlyRound_Throws()
    {
        // Move the round start inside the 3-day theft window.
        $this->round->start_date = Carbon::parse('-1 day midnight');
        $this->round->save();
        $this->dominion->military_spies = 100000;

        $this->expectException(GameException::class);
        $this->expectExceptionMessage('first three days of the round');
        $this->espionageActionService->performOperation($this->dominion, 'steal_platinum', $this->target);
    }

    public function testStealPlatinum_AttackerWithZeroSpies_Throws()
    {
        $this->dominion->military_spies = 0;

        $this->expectException(GameException::class);
        $this->expectExceptionMessage('spy force is too weak');
        $this->espionageActionService->performOperation($this->dominion, 'steal_platinum', $this->target);
    }

    public function testStealPlatinum_LargerTarget_NoBonusFromSizeClamp()
    {
        global $mockRandomChance;
        $mockRandomChance = true;

        // Same baseline setup as the size-penalty test.
        $this->dominion->military_spies = 100000;
        $this->target->military_spies = 0;
        $this->target->resource_platinum = 100000000;
        $this->target->building_alchemy = 0;
        $this->target->peasants = 0;

        // Same-size baseline.
        $sameSizeBefore = $this->dominion->resource_platinum;
        $this->espionageActionService->performOperation($this->dominion, 'steal_platinum', $this->target);
        $sameSizeStolen = $this->dominion->resource_platinum - $sameSizeBefore;

        // Reset spy strength and grow the target to ~150% of attacker.
        $this->dominion->spy_strength = 100;
        $this->target->land_plain += (int) round($this->totalLand($this->dominion) * 0.5);

        $largerBefore = $this->dominion->resource_platinum;
        $this->espionageActionService->performOperation($this->dominion, 'steal_platinum', $this->target);
        $largerStolen = $this->dominion->resource_platinum - $largerBefore;

        // sizePenalty clamps to 1.0 for relativeSize >= 1, so the larger-target
        // take should match the same-size take (allow 1% rounding slack).
        $this->assertGreaterThan(0, $sameSizeStolen);
        $this->assertEqualsWithDelta(1.0, $largerStolen / $sameSizeStolen, 0.01);
    }

    public function testStealPlatinum_FoolsGold_StealsZero()
    {
        global $mockRandomChance;
        $mockRandomChance = true;

        // Activate Fool's Gold on the target. Don't refresh() the target —
        // that would discard the in-memory land_plain override from setUp and
        // put the dominion out of range.
        DominionSpell::create([
            'dominion_id' => $this->target->id,
            'spell_id'    => Spell::where('key', 'fools_gold')->firstOrFail()->id,
            'duration'    => 12,
        ]);

        $this->dominion->military_spies = 100000;
        $this->target->resource_platinum = 100000000;
        $this->target->building_alchemy = 0;
        $platinumBefore = $this->dominion->resource_platinum;

        $result = $this->espionageActionService->performOperation($this->dominion, 'steal_platinum', $this->target);

        $this->assertTrue($result['success']);
        $this->assertEquals($platinumBefore, $this->dominion->resource_platinum);
    }

    public function testStealPlatinum_FailedOperation_NoTransferAndSpiesLost()
    {
        // mockRandomChance defaults to false in setUp -> operation fails.
        $this->dominion->military_spies = 5000;
        $this->target->military_spies = 50000; // huge SPA disadvantage forces failure
        $this->target->resource_platinum = 100000000;
        $platinumBefore = $this->dominion->resource_platinum;
        $spiesBefore = $this->dominion->military_spies;

        $result = $this->espionageActionService->performOperation($this->dominion, 'steal_platinum', $this->target);

        $this->assertFalse($result['success']);
        $this->assertEquals($platinumBefore, $this->dominion->resource_platinum);
        $this->assertLessThan($spiesBefore, $this->dominion->military_spies);
    }

    public function testStealLumber_LargeStockpile_ProtectionDoesNotReducePercentage()
    {
        global $mockRandomChance;
        $mockRandomChance = true;

        // Make sure target_amount is the binding constraint by giving the
        // attacker plenty of lumber production (so maxDominion is huge) and
        // setting the target stockpile high enough that 5% << everything else.
        $this->dominion->military_spies = 100000;
        $this->dominion->building_lumberyard = 20000;
        $this->target->military_spies = 0;
        $this->target->building_lumberyard = 0;
        $this->target->building_forest_haven = 0;
        $this->target->resource_lumber = 10000000;

        // Baseline: zero protection -> maxTarget = 10,000,000 * 5% = 500,000
        $unprotectedBefore = $this->dominion->resource_lumber;
        $this->espionageActionService->performOperation($this->dominion, 'steal_lumber', $this->target);
        $unprotectedStolen = $this->dominion->resource_lumber - $unprotectedBefore;

        // Protected: 100 target lumberyards -> 5,000 raw production. The
        // percentage still applies to the full stockpile, and the floor
        // (5,000 left behind) is nowhere near binding.
        $this->dominion->spy_strength = 100;
        $this->target->resource_lumber = 10000000;
        $this->target->building_lumberyard = 100;

        $protectedBefore = $this->dominion->resource_lumber;
        $this->espionageActionService->performOperation($this->dominion, 'steal_lumber', $this->target);
        $protectedStolen = $this->dominion->resource_lumber - $protectedBefore;

        $this->assertGreaterThan(0, $unprotectedStolen);
        $this->assertEquals($unprotectedStolen, $protectedStolen);
    }

    public function testStealLumber_PartialProtection_LeavesProductionAsFloor()
    {
        global $mockRandomChance;
        $mockRandomChance = true;

        // Target has 100,000 lumber and 1,950 lumberyards -> 97,500 hourly
        // production. 5% of the full stockpile is 5,000, but the target must
        // keep at least 97,500, so only 2,500 can be taken.
        $this->dominion->military_spies = 100000;
        $this->dominion->building_lumberyard = 20000;
        $this->target->military_spies = 0;
        $this->target->building_lumberyard = 1950;
        $this->target->building_forest_haven = 0;
        $this->target->resource_lumber = 100000;

        $lumberBefore = $this->dominion->resource_lumber;
        $this->espionageActionService->performOperation($this->dominion, 'steal_lumber', $this->target);
        $stolen = $this->dominion->resource_lumber - $lumberBefore;

        $this->assertEquals(2500, $stolen);
        $this->assertEquals(97500, $this->target->resource_lumber);
    }

    public function testStealOre_OneHourOfModifiedProduction_StealsZero()
    {
        global $mockRandomChance;
        $mockRandomChance = true;

        // 1,000 ore mines -> 60,000 raw, 66,000 with Mining Strength. The whole
        // stockpile is exactly one hour of modified production.
        $this->dominion->military_spies = 100000;
        $this->target->military_spies = 0;
        $this->target->building_ore_mine = 1000;
        $this->target->resource_ore = 66000;
        $this->castSpell($this->target, 'mining_strength');

        $oreBefore = $this->dominion->resource_ore;

        $result = $this->espionageActionService->performOperation($this->dominion, 'steal_ore', $this->target);

        $this->assertTrue($result['success']);
        $this->assertEquals($oreBefore, $this->dominion->resource_ore);
        $this->assertEquals(66000, $this->target->resource_ore);
    }

    public function testStealOre_JustOverOneHourOfModifiedProduction_LeavesModifiedProductionAsFloor()
    {
        global $mockRandomChance;
        $mockRandomChance = true;

        // 5% of 68,000 is 3,400, but only 2,000 sits above the 66,000 floor.
        $this->dominion->military_spies = 100000;
        $this->target->military_spies = 0;
        $this->target->building_ore_mine = 1000;
        $this->target->resource_ore = 68000;
        $this->castSpell($this->target, 'mining_strength');

        $oreBefore = $this->dominion->resource_ore;

        $this->espionageActionService->performOperation($this->dominion, 'steal_ore', $this->target);

        $this->assertEquals(2000, $this->dominion->resource_ore - $oreBefore);
        $this->assertEquals(66000, $this->target->resource_ore);
    }

    public function testStealOre_TwoHoursOfModifiedProduction_StealsFullAmount()
    {
        global $mockRandomChance;
        $mockRandomChance = true;

        // 132,000 is two hours of modified production, so the floor doesn't
        // bind and the full 5% of the stockpile is taken.
        $this->dominion->military_spies = 100000;
        $this->target->military_spies = 0;
        $this->target->building_ore_mine = 1000;
        $this->target->resource_ore = 132000;
        $this->target->land_plain += $this->totalLand($this->dominion) - $this->totalLand($this->target);
        $this->castSpell($this->target, 'mining_strength');

        $oreBefore = $this->dominion->resource_ore;

        $this->espionageActionService->performOperation($this->dominion, 'steal_ore', $this->target);

        $this->assertEquals(6600, $this->dominion->resource_ore - $oreBefore);
        $this->assertEquals(125400, $this->target->resource_ore);
    }

    public function testStealOre_AttackerProductionModifiers_DoNotRaiseProductionCap()
    {
        global $mockRandomChance;
        $mockRandomChance = true;

        // 2,000 ore mines -> 120,000 raw, 50% of which is the binding cap. The
        // attacker's Mining Strength must not raise it.
        $this->dominion->military_spies = 100000;
        $this->dominion->building_ore_mine = 2000;
        $this->target->military_spies = 0;
        $this->target->building_ore_mine = 0;
        $this->target->resource_ore = 100000000;
        $this->target->land_plain += $this->totalLand($this->dominion) - $this->totalLand($this->target);
        $this->castSpell($this->dominion, 'mining_strength');

        $oreBefore = $this->dominion->resource_ore;

        $this->espionageActionService->performOperation($this->dominion, 'steal_ore', $this->target);

        $this->assertEquals(60000, $this->dominion->resource_ore - $oreBefore);
    }

    public function testStealOre_AttackerProductionExceedsFloor_UsesProductionCap()
    {
        global $mockRandomChance;
        $mockRandomChance = true;

        // Keep attacker at default ~10,150 acres (floor = ~30,450 ore).
        // Compare zero-mine attacker (floor binds) vs heavy-mine attacker
        // (production cap binds) — production should let them steal more.
        $this->dominion->military_spies = 100000;
        $this->target->military_spies = 0;
        $this->target->resource_ore = 100000000;
        $this->target->building_ore_mine = 0; // no target protection

        // Zero ore-mine baseline.
        $this->dominion->building_ore_mine = 0;
        $beforeFloor = $this->dominion->resource_ore;
        $this->espionageActionService->performOperation($this->dominion, 'steal_ore', $this->target);
        $stolenWithFloor = $this->dominion->resource_ore - $beforeFloor;

        // Heavy ore-mine build: 1500 mines × 60 = 90,000 raw, × 0.68 = 61,200
        // production cap, well above the ~30,450 floor.
        $this->dominion->spy_strength = 100;
        $this->dominion->building_ore_mine = 1500;
        $beforeProd = $this->dominion->resource_ore;
        $this->espionageActionService->performOperation($this->dominion, 'steal_ore', $this->target);
        $stolenWithProd = $this->dominion->resource_ore - $beforeProd;

        $this->assertGreaterThan($stolenWithFloor, $stolenWithProd);
    }

    public function testPerformOperation_DailyXp_UnderCap_AwardsFullRawXp()
    {
        global $mockRandomChance;
        $mockRandomChance = true;

        $this->dominion->military_spies = 5000;
        $this->target->military_spies = 5000;

        $hero = Hero::create([
            'dominion_id' => $this->dominion->id,
            'name' => 'Test Hero',
            'class' => 'alchemist',
            'experience' => 0,
            'class_data' => [],
        ]);

        $this->dominion->daily_xp = 0;
        $heroXpBefore = (float) $hero->experience;

        $result = $this->espionageActionService->performOperation($this->dominion, 'barracks_spy', $this->target);

        $this->assertTrue($result['success']);
        $hero->refresh();

        // Halfling default info op: xpValue=2, spy coefficient=0.5, raw=1.0
        $this->assertEqualsWithDelta(1.0, (float) $this->dominion->daily_xp, 0.0001);
        $this->assertGreaterThan($heroXpBefore, (float) $hero->experience);
    }

    public function testPerformOperation_DailyXp_CrossesCap_ClampsToCap()
    {
        global $mockRandomChance;
        $mockRandomChance = true;

        $this->dominion->military_spies = 5000;
        $this->target->military_spies = 5000;

        Hero::create([
            'dominion_id' => $this->dominion->id,
            'name' => 'Test Hero',
            'class' => 'alchemist',
            'experience' => 0,
            'class_data' => [],
        ]);

        // raw per op is 1.0; sit 0.5 below the cap so this op crosses it.
        $this->dominion->daily_xp = HeroCalculator::DAILY_OPS_XP_CAP - 0.5;

        $result = $this->espionageActionService->performOperation($this->dominion, 'barracks_spy', $this->target);

        $this->assertTrue($result['success']);
        $this->assertEqualsWithDelta(HeroCalculator::DAILY_OPS_XP_CAP, (float) $this->dominion->daily_xp, 0.0001);
    }

    public function testPerformOperation_DailyXp_AtCap_AwardsZeroXpButOpSucceeds()
    {
        global $mockRandomChance;
        $mockRandomChance = true;

        $this->dominion->military_spies = 5000;
        $this->target->military_spies = 5000;

        $hero = Hero::create([
            'dominion_id' => $this->dominion->id,
            'name' => 'Test Hero',
            'class' => 'alchemist',
            'experience' => 100,
            'class_data' => [],
        ]);

        $this->dominion->daily_xp = HeroCalculator::DAILY_OPS_XP_CAP;
        $statBefore = (int) $this->dominion->stat_espionage_success;
        $spyStrengthBefore = (float) $this->dominion->spy_strength;

        $result = $this->espionageActionService->performOperation($this->dominion, 'barracks_spy', $this->target);

        $this->assertTrue($result['success']);
        $hero->refresh();
        $this->assertEquals(HeroCalculator::DAILY_OPS_XP_CAP, (float) $this->dominion->daily_xp);
        $this->assertEquals(100, (float) $hero->experience);
        $this->assertEquals($statBefore + 1, (int) $this->dominion->stat_espionage_success);
        $this->assertLessThan($spyStrengthBefore, (float) $this->dominion->spy_strength);
    }

    public function testPerformOperation_DailyXp_ShrineBonus_DoesNotAccelerateCap()
    {
        global $mockRandomChance;
        $mockRandomChance = true;

        $this->dominion->military_spies = 5000;
        $this->target->military_spies = 5000;

        Hero::create([
            'dominion_id' => $this->dominion->id,
            'name' => 'Test Hero',
            'class' => 'alchemist',
            'experience' => 0,
            'class_data' => [],
        ]);

        // Stack shrines so getExperienceMultiplier hits its +200% cap. Hero XP
        // should jump, but daily_xp should still advance by raw 1.0.
        $this->dominion->building_shrine = 10000;
        $this->dominion->daily_xp = 0;

        $this->espionageActionService->performOperation($this->dominion, 'barracks_spy', $this->target);

        $this->assertEqualsWithDelta(1.0, (float) $this->dominion->daily_xp, 0.0001);
    }

    public function testLocateValuables_Repelled_NoProgressAndSpiesLost()
    {
        $this->markTestSkipped('Locate Valuables is disabled');

        // mockRandomChance defaults to false in setUp -> the new ratio check fails.
        $this->dominion->military_spies = 5000;
        $this->target->military_spies = 50000; // huge SPA disadvantage forces failure
        $spiesBefore = $this->dominion->military_spies;

        $result = $this->espionageActionService->performOperation($this->dominion, 'locate_valuables', $this->target);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('prevented our Locate Valuables attempt', $result['message']);
        $this->assertLessThan($spiesBefore, $this->dominion->military_spies);
        $this->assertEquals(1, $this->dominion->stat_espionage_failure);

        // Being repelled must not advance discovery progress
        $this->assertEquals(0, ValuablesTracking::where('source_dominion_id', $this->dominion->id)->count());
        $this->assertEquals(0, Valuable::where('source_dominion_id', $this->dominion->id)->count());
    }

    public function testLocateValuables_Repelled_StillCostsSpyStrength()
    {
        $this->markTestSkipped('Locate Valuables is disabled');

        $this->dominion->military_spies = 5000;
        $this->target->military_spies = 50000;
        $strengthBefore = $this->dominion->spy_strength;

        $this->espionageActionService->performOperation($this->dominion, 'locate_valuables', $this->target);

        $this->assertEquals(
            $strengthBefore - ValuablesHelper::SPY_OP_STRENGTH_COST,
            $this->dominion->spy_strength
        );
    }

    public function testLocateValuables_Repelled_NotifiesTarget()
    {
        $this->markTestSkipped('Locate Valuables is disabled');

        $this->dominion->military_spies = 5000;
        $this->target->military_spies = 50000;

        $this->espionageActionService->performOperation($this->dominion, 'locate_valuables', $this->target);

        Notification::assertSentTo($this->target, WebNotification::class);
    }

    public function testLocateValuables_RepelledNotificationRenders()
    {
        // Notification::fake() short-circuits WebNotification::toArray(), so the
        // renderer has to be exercised directly. Without a locate_valuables case
        // this throws LogicException inside the action's DB transaction.
        $message = app(NotificationHelper::class)->getNotificationMessage(
            'irregular_dominion',
            'repelled_spy_op',
            [
                'sourceDominionId' => $this->dominion->id,
                'operationKey' => 'locate_valuables',
                'unitsKilled' => '5 spies',
            ]
        );

        $this->assertStringContainsString('searching our lands for valuables', $message);
    }

    public function testLocateValuables_Successful_CreatesValuable()
    {
        $this->markTestSkipped('Locate Valuables is disabled');

        global $mockRandomChance;
        $mockRandomChance = true;

        $this->dominion->military_spies = 100000;
        $this->target->military_spies = 0;
        $spiesBefore = $this->dominion->military_spies;

        $result = $this->espionageActionService->performOperation($this->dominion, 'locate_valuables', $this->target);

        $this->assertTrue($result['success']);
        $this->assertEquals(1, Valuable::where('source_dominion_id', $this->dominion->id)->count());
        $this->assertEquals($spiesBefore, $this->dominion->military_spies);

        $tracking = ValuablesTracking::where('source_dominion_id', $this->dominion->id)->first();
        $this->assertEquals(0, $tracking->progress);
        $this->assertNotNull($tracking->last_discovered_at);
    }

    public function testLocateValuables_ZeroSpyRatio_ThrowsAndCostsNothing()
    {
        $this->markTestSkipped('Locate Valuables is disabled');

        $this->dominion->military_spies = 0;
        $this->dominion->military_assassins = 0;
        $this->dominion->save();
        $strengthBefore = $this->dominion->spy_strength;

        try {
            $this->espionageActionService->performOperation($this->dominion, 'locate_valuables', $this->target);
            $this->fail('Expected a GameException for a zero spy ratio');
        } catch (GameException $e) {
            $this->assertStringContainsString('spy force is too weak', $e->getMessage());
        }

        $this->assertEquals($strengthBefore, $this->dominion->fresh()->spy_strength);
    }

    public function testLocateValuables_Disabled_Throws()
    {
        $this->dominion->military_spies = 5000;
        $this->target->military_spies = 5000;

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage("Cannot perform unknown operation 'locate_valuables'");

        $this->espionageActionService->performOperation($this->dominion, 'locate_valuables', $this->target);
    }

    /**
     * Helper: activates a spell on a dominion.
     */
    protected function castSpell(Dominion $dominion, string $spellKey): void
    {
        DominionSpell::create([
            'dominion_id' => $dominion->id,
            'spell_id'    => Spell::where('key', $spellKey)->firstOrFail()->id,
            'duration'    => 12,
        ]);
    }

    /**
     * Helper: total land across all land types for a dominion.
     */
    protected function totalLand(Dominion $dominion): int
    {
        return $dominion->land_plain
            + $dominion->land_cavern
            + $dominion->land_hill
            + $dominion->land_mountain
            + $dominion->land_swamp
            + $dominion->land_forest
            + $dominion->land_water;
    }
}
