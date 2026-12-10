<?php

namespace OpenDominion\Tests\Unit\Services\Action;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use LogicException;
use OpenDominion\Calculators\Dominion\HeroCalculator;
use OpenDominion\Exceptions\GameException;
use OpenDominion\Helpers\HeroHelper;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\DominionTech;
use OpenDominion\Models\Hero;
use OpenDominion\Models\HeroHeroUpgrade;
use OpenDominion\Models\HeroUpgrade;
use OpenDominion\Models\Race;
use OpenDominion\Models\Round;
use OpenDominion\Models\Tech;
use OpenDominion\Services\Dominion\Actions\HeroActionService;
use OpenDominion\Services\Dominion\HistoryService;
use OpenDominion\Tests\AbstractBrowserKitTestCase;

class HeroActionServiceTest extends AbstractBrowserKitTestCase
{
    use DatabaseTransactions;

    /** @var HeroActionService */
    protected $heroActionService;

    /** @var HeroCalculator */
    protected $heroCalculator;

    /** @var Round */
    protected $round;

    /** @var Dominion */
    protected $dominion;

    protected function setUp(): void
    {
        parent::setUp();

        $user = $this->createAndImpersonateUser();
        $this->round = $this->createRound('-3 days midnight');
        $this->dominion = $this->createDominionWithLegacyStats($user, $this->round, Race::where('name', 'Human')->firstOrFail());

        $this->heroActionService = $this->app->make(HeroActionService::class);
        $this->heroCalculator = $this->app->make(HeroCalculator::class);
    }

    public function testCreate_AsAChampion(): void
    {
        $this->heroActionService->create($this->dominion, 'Test Hero', 'champion');

        $this->assertEquals('champion', $this->dominion->refresh()->hero->class);
    }

    public function testCreate_PicksABasicClass(): void
    {
        $this->heroActionService->create($this->dominion, 'Test Hero', 'shadow');

        $hero = $this->dominion->refresh()->hero;
        $this->assertEquals('shadow', $hero->class);
        $this->assertSame([], $hero->skills);
        $this->assertNull($hero->class_changed_at);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unavailableStartingClasses(): array
    {
        return [
            'advanced' => ['scion'],
            'disabled advanced' => ['scholar'],
            'a skill' => ['farmer'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unavailableStartingClasses')]
    public function testCreate_RejectsClassesThatCannotStart(string $class): void
    {
        $this->expectException(LogicException::class);

        $this->heroActionService->create($this->dominion, 'Test Hero', $class);
    }

    public function testChangeClass_BeforeRoundStart_IsFreeAndRepeatable(): void
    {
        $dominion = $this->dominionInFutureRound();
        Hero::factory()->ownedBy($dominion)->ofClass('vanguard')->create(['renown' => 1500]);
        $dominion->load('hero');

        $this->heroActionService->changeClass($dominion, 'shadow');
        $this->heroActionService->changeClass($dominion->refresh(), 'vanguard');

        $hero = $dominion->refresh()->hero;
        $this->assertEquals('vanguard', $hero->class);
        $this->assertNull($hero->class_changed_at);
        $this->assertEquals(1500, $hero->renown, 'No Renown is lost');
    }

    public function testChangeClass_BeforeRoundStart_CannotBecomeScion(): void
    {
        $dominion = $this->dominionInFutureRound();
        $dominion->stat_total_land_conquered = 1000;
        $dominion->save();
        Hero::factory()->ownedBy($dominion)->ofClass('vanguard')->create();
        $dominion->load('hero');

        $this->expectException(GameException::class);
        $this->heroActionService->changeClass($dominion, 'scion');
    }

    public function testChangeClass_AfterRoundStart_KeepsTheLevelButLosesProgress(): void
    {
        $hero = $this->createHero(9);
        $hero->update(['experience' => 5500]);

        $this->heroActionService->changeClass($this->dominion->refresh(), 'shadow');

        $hero->refresh();
        $this->assertEquals('shadow', $hero->class);
        $this->assertEquals(9, $this->heroCalculator->getHeroLevel($hero));
        $this->assertEquals($this->heroCalculator->getExperienceLevels()->firstWhere('level', 9)['xp'], $hero->experience, 'Progress toward level 10 is lost');
        $this->assertNotNull($hero->class_changed_at);
    }

    public function testChangeClass_RefundsEveryRankThenLosesAQuarterOfAllRenown(): void
    {
        $hero = $this->createHero(8, ['alchemist' => 5, 'farmer' => 3]);
        $hero->update(['renown' => 8000 + 6000]);

        $this->heroActionService->changeClass($this->dominion->refresh(), 'shadow');

        $hero->refresh()->setRelation('dominion', $this->dominion->refresh());
        $this->assertSame([], $hero->skills);
        $this->assertEquals(10500, $hero->renown, 'Level and shrine Renown alike lose 25%');
        $this->assertEquals(10500, $this->heroCalculator->getAvailableRenown($hero));
    }

    public function testChangeClass_RenownLossRoundsDown(): void
    {
        $hero = $this->createHero(1);
        $hero->update(['renown' => 1001]);

        $this->heroActionService->changeClass($this->dominion->refresh(), 'shadow');

        $this->assertEquals(750, $hero->refresh()->renown);
    }

    public function testChangeClass_KeepsEveryUpgradePick(): void
    {
        $hero = $this->createHero(8);
        $this->unlockUpgrades($hero, ['illusion' => 2, 'divination' => 4, 'evocation' => 6]);

        $this->heroActionService->changeClass($this->dominion->refresh(), 'shadow');

        $this->assertEqualsCanonicalizing(['illusion', 'divination', 'evocation'], $hero->refresh()->upgrades->pluck('key')->all());
    }

    public function testChangeClass_OnlyOncePerRound(): void
    {
        $this->createHero(8);
        $this->heroActionService->changeClass($this->dominion, 'shadow');

        $this->expectException(GameException::class);
        $this->heroActionService->changeClass($this->dominion->refresh(), 'vanguard');
    }

    public function testChangeClass_ToTheSameClassFails(): void
    {
        $this->createHero(4);

        $this->expectException(GameException::class);
        $this->heroActionService->changeClass($this->dominion, 'vanguard');
    }

    public function testChangeClass_ToADisabledClassFails(): void
    {
        $this->createHero(4);

        $this->expectException(GameException::class);
        $this->heroActionService->changeClass($this->dominion, 'scholar');
    }

    public function testChangeClass_ToChampion(): void
    {
        $this->createHero(6);

        $this->heroActionService->changeClass($this->dominion->refresh(), 'champion');

        $this->assertEquals('champion', $this->dominion->refresh()->hero->class);
    }

    public function testChangeClass_Scion_RequiresFiveHundredAcresConquered(): void
    {
        $this->createHero(4);
        $this->dominion->stat_attacking_success = 50;
        $this->dominion->stat_total_land_conquered = 499;
        $this->dominion->save();

        $this->expectException(GameException::class);
        $this->heroActionService->changeClass($this->dominion->refresh(), 'scion');
    }

    public function testChangeClass_Scion_GrantsDisarmamentAndKeepsPicks(): void
    {
        $hero = $this->createHero(8);
        $this->unlockUpgrades($hero, ['illusion' => 2, 'evocation' => 6]);
        $this->dominion->stat_total_land_conquered = 500;
        $this->dominion->save();

        $this->heroActionService->changeClass($this->dominion->refresh(), 'scion');

        $hero->refresh();
        $this->assertEquals('scion', $hero->class);
        $this->assertEqualsCanonicalizing(['illusion', 'evocation', 'disarmament'], $hero->upgrades->pluck('key')->all(), 'Revised Strategy only if chosen');
        $this->assertArrayNotHasKey(0, $this->heroCalculator->getUpgradeSlots($hero), 'No level 0 slot to pick from later');
    }

    public function testChangeClass_ToScionWithRevisedStrategy_ResetsPurchasedTechsAndRefundsResearch(): void
    {
        $this->createHero(4);
        $this->dominion->stat_total_land_conquered = 500;
        $this->dominion->resource_tech = 0;
        $this->dominion->save();
        $techs = Tech::query()->orderBy('id')->take(7)->get();
        foreach ($techs->take(6) as $tech) {
            DominionTech::create(['dominion_id' => $this->dominion->id, 'tech_id' => $tech->id]);
        }
        DominionTech::create(['dominion_id' => $this->dominion->id, 'tech_id' => $techs->last()->id, 'source_type' => Round::class, 'source_id' => $this->round->id]);
        $dominion = $this->dominion->refresh();
        $expectedRefund = $this->heroCalculator->getTechRefund($dominion, HeroUpgrade::where('key', 'revised_strategy')->firstOrFail());

        $this->heroActionService->changeClass($dominion, 'scion', ['revised_strategy']);

        $dominion->refresh();
        $this->assertGreaterThan(0, $expectedRefund);
        $this->assertEquals($expectedRefund, $dominion->resource_tech);
        $this->assertEquals([$techs->last()->id], $dominion->techs->pluck('id')->all(), 'Techs from other sources stay');
        $this->assertEqualsCanonicalizing(['disarmament', 'revised_strategy'], $dominion->hero->upgrades->pluck('key')->all());
    }

    public function testChangeClass_WithoutRevisedStrategy_KeepsTechs(): void
    {
        $this->createHero(4);
        $this->dominion->stat_total_land_conquered = 500;
        $this->dominion->save();
        $tech = Tech::query()->orderBy('id')->firstOrFail();
        DominionTech::create(['dominion_id' => $this->dominion->id, 'tech_id' => $tech->id]);

        $this->heroActionService->changeClass($this->dominion->refresh(), 'scion');

        $this->assertEquals([$tech->id], $this->dominion->refresh()->techs->pluck('id')->all());
    }

    /**
     * @return array<string, array{string, string[]}>
     */
    public static function upgradesNotOffered(): array
    {
        return [
            'revised strategy with another class' => ['shadow', ['revised_strategy']],
            'disabled martyrdom' => ['scion', ['martyrdom']],
            'an ordinary upgrade' => ['scion', ['illusion']],
        ];
    }

    /**
     * @param string[] $upgradeKeys
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('upgradesNotOffered')]
    public function testChangeClass_RejectsUpgradesNotOfferedWithTheChange(string $class, array $upgradeKeys): void
    {
        $hero = $this->createHero(4);
        $this->dominion->stat_total_land_conquered = 500;
        $this->dominion->save();

        try {
            $this->heroActionService->changeClass($this->dominion->refresh(), $class, $upgradeKeys);
            $this->fail('Expected a GameException');
        } catch (GameException) {
            $this->assertEquals('vanguard', $hero->refresh()->class, 'Nothing changes');
        }
    }

    public function testRevisedStrategyCannotBeUnlockedInASlot(): void
    {
        $this->createHero(4)->update(['class' => 'scion']);
        $this->dominion->load('hero');

        $this->expectException(GameException::class);
        $this->heroActionService->unlock($this->dominion, 'revised_strategy');
    }

    public function testChangeClass_ScionIsFinal(): void
    {
        $this->createHero(4);
        $this->dominion->stat_total_land_conquered = 500;
        $this->dominion->save();
        $this->heroActionService->changeClass($this->dominion->refresh(), 'scion');

        $hero = $this->dominion->refresh()->hero;
        $this->assertTrue($this->heroCalculator->getAvailableClassChanges($hero->setRelation('dominion', $this->dominion))->isEmpty());

        $this->expectException(GameException::class);
        $this->heroActionService->changeClass($this->dominion, 'shadow');
    }

    public function testChangeClass_KeepsTheScionLevelZeroPick(): void
    {
        $hero = $this->createHero(4);
        $hero->update(['class' => 'scion']);
        $this->unlockUpgrades($hero, ['revised_strategy' => 0]);
        $hero->update(['class' => 'vanguard']);
        $this->dominion->load('hero');

        $this->heroActionService->changeClass($this->dominion, 'shadow');

        $this->assertContains('revised_strategy', $hero->refresh()->upgrades->pluck('key')->all());
    }

    public function testRankUpSkill_SpendsLevelRenown(): void
    {
        $hero = $this->createHero(2);

        $this->heroActionService->rankUpSkill($this->dominion, 'alchemist');

        $hero->refresh()->setRelation('dominion', $this->dominion->refresh());
        $this->assertEquals(['alchemist' => 1], $hero->skills);
        $this->assertEquals(1000, $this->heroCalculator->getAvailableRenown($hero));
    }

    public function testRankUpSkill_RaisesAnExistingRank(): void
    {
        $hero = $this->createHero(3, ['alchemist' => 1]);

        $this->heroActionService->rankUpSkill($this->dominion, 'alchemist');

        $this->assertEquals(2, $hero->refresh()->skills['alchemist']);
    }

    public function testRankUpSkill_RecordsAHistoryEvent(): void
    {
        $this->createHero(1);

        $this->heroActionService->rankUpSkill($this->dominion, 'farmer');

        $history = $this->dominion->history()->where('event', HistoryService::EVENT_ACTION_HERO)->latest('id')->first();
        $this->assertNotNull($history);
        $this->assertEquals('farmer', $history->delta['action']);
    }

    public function testRankUpSkill_CanSpendShrineRenown(): void
    {
        $hero = $this->createHero(1, ['alchemist' => 1]);
        $hero->update(['renown' => 2000]);

        $this->heroActionService->rankUpSkill($this->dominion->refresh(), 'farmer');

        $this->assertEquals(['alchemist' => 1, 'farmer' => 1], $this->sorted($hero->refresh()->skills));
    }

    public function testRankUpSkill_FailsWithoutEnoughRenown(): void
    {
        $hero = $this->createHero(2, ['alchemist' => 1, 'farmer' => 1]);

        $this->assertRankUpFails('blacksmith');
        $this->assertEquals(['alchemist' => 1, 'farmer' => 1], $this->sorted($hero->refresh()->skills));
    }

    public function testRankUpSkill_RankCannotPassHeroLevel(): void
    {
        $hero = $this->createHero(1, ['alchemist' => 1]);
        $hero->update(['renown' => 6000]);
        $this->dominion->load('hero');

        $this->assertRankUpFails('alchemist');
    }

    public function testRankUpSkill_StopsAtMaxRank(): void
    {
        $maxLevel = $this->heroCalculator->getExperienceLevels()->max('level');
        $this->createHero($maxLevel, ['alchemist' => HeroCalculator::MAX_SKILL_RANK]);

        $this->assertRankUpFails('alchemist');
    }

    public function testRankUpSkill_RejectsDisabledSkills(): void
    {
        $this->createHero(2);

        $this->assertRankUpFails('steward');
    }

    public function testRankUpSkill_RejectsUnknownSkills(): void
    {
        $this->createHero(2);

        $this->assertRankUpFails('juggler');
    }

    public function testRankUpSkill_RequiresAHero(): void
    {
        $this->assertRankUpFails('alchemist');
    }

    public function testScionRequirementIsDisplayedInAcres(): void
    {
        $heroHelper = app(HeroHelper::class);
        $scion = $heroHelper->getClasses()->get('scion');

        $this->assertEquals('stat_total_land_conquered', $scion['requirement_stat']);
        $this->assertEquals(500, $scion['requirement_value']);
        $this->assertEquals('500 acres conquered', $heroHelper->getRequirementDisplay($scion));
    }

    protected function dominionInFutureRound(): Dominion
    {
        return $this->createDominionWithLegacyStats(
            $this->createUser(),
            $this->createRound('+1 day', '+48 days'),
            Race::where('name', 'Human')->firstOrFail()
        );
    }

    /**
     * @param array<string, int> $upgrades upgrade key => expected level
     */
    protected function unlockUpgrades(Hero $hero, array $upgrades): void
    {
        foreach ($upgrades as $key => $level) {
            $upgrade = HeroUpgrade::where('key', $key)->firstOrFail();
            $this->assertEquals($level, $upgrade->level, "{$key} is not a level {$level} upgrade");
            HeroHeroUpgrade::create(['hero_id' => $hero->id, 'hero_upgrade_id' => $upgrade->id]);
        }
        $hero->load('upgrades');
        $this->dominion->load('hero');
    }

    /**
     * @param array<string, int> $skills
     */
    protected function createHero(int $level, array $skills = []): Hero
    {
        $hero = Hero::factory()
            ->ownedBy($this->dominion)
            ->atLevel($level)
            ->withSkills($skills)
            ->create();

        $this->dominion->load('hero');

        return $hero;
    }

    protected function assertRankUpFails(string $skill): void
    {
        try {
            $this->heroActionService->rankUpSkill($this->dominion, $skill);
        } catch (GameException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail(sprintf('Ranking up %s should have failed.', $skill));
    }

    /**
     * @param array<string, int> $skills
     * @return array<string, int>
     */
    protected function sorted(array $skills): array
    {
        ksort($skills);

        return $skills;
    }
}
