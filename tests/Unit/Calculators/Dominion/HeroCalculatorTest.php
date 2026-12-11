<?php

namespace OpenDominion\Tests\Unit\Calculators\Dominion;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use OpenDominion\Calculators\Dominion\HeroCalculator;
use OpenDominion\Calculators\Dominion\PrestigeCalculator;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\Hero;
use OpenDominion\Models\HeroHeroUpgrade;
use OpenDominion\Models\HeroUpgrade;
use OpenDominion\Models\Race;
use OpenDominion\Models\Round;
use OpenDominion\Tests\AbstractBrowserKitTestCase;

class HeroCalculatorTest extends AbstractBrowserKitTestCase
{
    use DatabaseTransactions;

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

        $this->heroCalculator = $this->app->make(HeroCalculator::class);
    }

    public function testGetPassiveBonus_IsCoefficientTimesRank()
    {
        $hero = $this->heroWithSkills(4, ['alchemist' => 4]);

        // Alchemist coefficient is 0.3
        $this->assertEqualsWithDelta(1.2, $this->heroCalculator->getPassiveBonus($hero, 'platinum_production'), 0.0001);
    }

    public function testGetPassiveBonus_EverySkillGivesItsFullBonus()
    {
        $hero = $this->heroWithSkills(5, ['engineer' => 4, 'alchemist' => 5, 'farmer' => 3]);

        $this->assertEqualsWithDelta(2.0, $this->heroCalculator->getPassiveBonus($hero, 'invest_bonus'), 0.0001);
        $this->assertEqualsWithDelta(1.5, $this->heroCalculator->getPassiveBonus($hero, 'platinum_production'), 0.0001);
        $this->assertEqualsWithDelta(4.5, $this->heroCalculator->getPassiveBonus($hero, 'food_production'), 0.0001);
    }

    public function testGetPassiveBonus_UnrankedSkillGivesNothing()
    {
        $hero = $this->heroWithSkills(6, ['blacksmith' => 3]);

        $this->assertEquals(0, $this->heroCalculator->getPassiveBonus($hero, 'platinum_production'));
    }

    public function testGetPassiveBonus_IgnoresTheLegacyActiveSkill()
    {
        $hero = $this->heroAtExperience($this->xpForLevel(4), 'alchemist');

        $this->assertEquals(0, $this->heroCalculator->getPassiveBonus($hero, 'platinum_production'));
    }

    public function testGetHeroPerkMultiplier_UsesRankedSkills()
    {
        $this->heroWithSkills(4, ['alchemist' => 4]);
        $this->dominion->load('hero');

        $this->assertEqualsWithDelta(0.012, $this->heroCalculator->getHeroPerkMultiplier($this->dominion, 'platinum_production'), 0.0001);
    }

    public function testPrivateerRaisesPrestigeGainsOnlyAgainstPirates()
    {
        $this->heroWithSkills(3, ['privateer' => 3]);
        $this->dominion->load('hero');
        $pirateTarget = $this->createDominion($this->createUser(), $this->round, Race::where('key', 'pirate')->firstOrFail());
        $humanTarget = $this->createDominion($this->createUser(), $this->round, Race::where('name', 'Human')->firstOrFail());
        $prestigeCalculator = $this->app->make(PrestigeCalculator::class);

        $againstPirate = $prestigeCalculator->getPrestigeGainMultiplier($this->dominion, $pirateTarget);
        $againstHuman = $prestigeCalculator->getPrestigeGainMultiplier($this->dominion, $humanTarget);

        $this->assertEqualsWithDelta(0.03, $this->heroCalculator->getHeroPerkMultiplier($this->dominion, 'prestige_gains_vs_pirate'), 0.0001);
        $this->assertEqualsWithDelta(0.03, $againstPirate - $againstHuman, 0.0001);
    }

    public function testAvailableRenownIsWhatWasEarnedLessRanksBought()
    {
        $hero = $this->heroWithSkills(4, ['alchemist' => 2, 'farmer' => 1]);
        $hero->renown = 4250;

        $this->assertEquals(3000, $this->heroCalculator->getSpentRenown($hero));
        $this->assertEquals(1250, $this->heroCalculator->getAvailableRenown($hero));
    }

    public function testAHeroMadeAtALevelHasThatLevelsRenown()
    {
        $this->assertEquals(4000, $this->heroWithSkills(4)->renown);
    }

    public function testMaxSkillRankFollowsLevelUpToTen()
    {
        $this->assertEquals(0, $this->heroCalculator->getMaxSkillRank($this->heroWithSkills(0)));
        $this->assertEquals(4, $this->heroCalculator->getMaxSkillRank($this->heroWithSkills(4)));

        $maxLevel = $this->heroCalculator->getExperienceLevels()->max('level');
        $this->assertGreaterThan(HeroCalculator::MAX_SKILL_RANK, $maxLevel);
        $this->assertEquals(HeroCalculator::MAX_SKILL_RANK, $this->heroCalculator->getMaxSkillRank($this->heroWithSkills($maxLevel)));
    }

    public function testCanRankUpSkill()
    {
        $hero = $this->heroWithSkills(2, ['alchemist' => 2]);

        $this->assertFalse($this->heroCalculator->canRankUpSkill($hero, 'alchemist'), 'At the rank cap for level 2');
        $this->assertFalse($this->heroCalculator->canRankUpSkill($hero, 'farmer'), 'No Renown left');
        $this->assertEquals(0, $this->heroCalculator->getAffordableRankUpCount($hero));

        $hero->renown += 1000;

        $this->assertTrue($this->heroCalculator->canRankUpSkill($hero, 'farmer'));
        $this->assertFalse($this->heroCalculator->canRankUpSkill($hero, 'steward'), 'Disabled');
        $this->assertFalse($this->heroCalculator->canRankUpSkill($hero, 'scholar'), 'Not a skill');
        $this->assertEquals(1, $this->heroCalculator->getAffordableRankUpCount($hero));
    }

    public function testAffordableRankUpCountIsOnePerWholeSkillPoint()
    {
        $hero = $this->heroWithSkills(4);

        $this->assertEquals(4, $this->heroCalculator->getAffordableRankUpCount($hero), 'Four levels, nothing spent');

        $hero->skills = ['alchemist' => 1, 'farmer' => 1];
        $hero->renown += 400;
        $this->assertEquals(2, $this->heroCalculator->getAffordableRankUpCount($hero), 'A partial point buys nothing');
    }

    public function testAffordableRankUpCountStopsAtTheRankCap()
    {
        $enabledSkills = app(\OpenDominion\Helpers\HeroHelper::class)->getEnabledSkills()->keys();
        $hero = $this->heroWithSkills(1, [$enabledSkills->first() => 1]);
        $hero->renown += 50000;

        $this->assertEquals($enabledSkills->count() - 1, $this->heroCalculator->getAffordableRankUpCount($hero), 'Every other enabled skill can reach rank 1');

        $hero->skills = $enabledSkills->mapWithKeys(fn ($skill) => [$skill => 1])->all();
        $this->assertEquals(0, $this->heroCalculator->getAffordableRankUpCount($hero), 'Every enabled skill is at the level 1 cap');
    }

    /**
     * @return array<string, array{float, int}>
     */
    public static function levelUpRenownByShrines(): array
    {
        return [
            'no shrines' => [0, 1000],
            '2.5% shrines' => [0.025, 2000],
            '5% shrines' => [0.05, 3000],
            '20% shrines are capped' => [0.2, 3000],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('levelUpRenownByShrines')]
    public function testLevelUpRenownGrowsWithShrinesUpToTheCap(float $shrineRatio, int $expected)
    {
        $this->withShrineRatio($shrineRatio);

        $this->assertEquals($expected, $this->heroCalculator->getLevelUpRenown($this->dominion));
    }

    public function testRenownConvertsToSkillPoints()
    {
        $this->assertEquals(1, $this->heroCalculator->renownToSkillPoints(HeroCalculator::RENOWN_PER_RANK));
        $this->assertEqualsWithDelta(2.4, $this->heroCalculator->renownToSkillPoints(2400), 0.0001);
        $this->assertEquals(0, $this->heroCalculator->renownToSkillPoints(0));
    }

    public function testLevelUpRenownCountsEveryLevelGained()
    {
        $this->withShrineRatio(0.05);

        $this->assertEquals(9000, $this->heroCalculator->getLevelUpRenown($this->dominion, 3));
    }

    /**
     * Sets the dominion's shrines to this share of its land, rounding to land that gives it exactly.
     */
    protected function withShrineRatio(float $ratio): void
    {
        $this->dominion->building_shrine = 0;
        $this->dominion->land_plain = 0;
        $totalLand = app(\OpenDominion\Calculators\Dominion\LandCalculator::class)->getTotalLand($this->dominion);
        $this->dominion->land_plain = 1000 - $totalLand;
        $this->dominion->building_shrine = (int) round(1000 * $ratio);
    }

    public function testCalculatePassiveBonus_DifferentLevels()
    {
        // Test that passive bonus scales correctly with level using alchemist (coefficient 0.3)
        $testCases = [
            ['level' => 0, 'expected' => 0],
            ['level' => 1, 'expected' => 0.3],
            ['level' => 5, 'expected' => 1.5],
            ['level' => 10, 'expected' => 3],
        ];

        foreach ($testCases as $testCase) {
            $bonus = $this->heroCalculator->calculatePassiveBonus('platinum_production', $testCase['level']);
            $this->assertEquals($testCase['expected'], $bonus, "Level {$testCase['level']} should give {$testCase['expected']}% bonus");
        }
    }

    public function testGetExperienceLevel_CorrectLevelCalculation()
    {
        $testCases = [
            ['xp' => 0, 'expectedLevel' => 0],
            ['xp' => $this->xpForLevel(1) - 1, 'expectedLevel' => 0],
            ['xp' => $this->xpForLevel(1), 'expectedLevel' => 1],
            ['xp' => $this->xpForLevel(2) - 1, 'expectedLevel' => 1],
            ['xp' => $this->xpForLevel(2), 'expectedLevel' => 2],
            ['xp' => intdiv($this->xpForLevel(4) + $this->xpForLevel(5), 2), 'expectedLevel' => 4],
            ['xp' => $this->xpForLevel(6), 'expectedLevel' => 6],
            ['xp' => $this->xpForLevel(12), 'expectedLevel' => 12],
            ['xp' => $this->xpForLevel(12) + 5000, 'expectedLevel' => 12],
        ];

        foreach ($testCases as $testCase) {
            $level = $this->heroCalculator->getExperienceLevel($testCase['xp']);
            $this->assertEquals($testCase['expectedLevel'], $level, "XP {$testCase['xp']} should be level {$testCase['expectedLevel']}");
        }
    }

    public function testGetCurrentLevelXP_ReturnsCorrectMinimum()
    {
        $testCases = [
            ['xp' => $this->xpForLevel(1) - 1, 'expectedMinimum' => 0],
            ['xp' => $this->xpForLevel(1) + 50, 'expectedMinimum' => $this->xpForLevel(1)],
            ['xp' => $this->xpForLevel(4) + 50, 'expectedMinimum' => $this->xpForLevel(4)],
            ['xp' => $this->xpForLevel(6), 'expectedMinimum' => $this->xpForLevel(6)],
            ['xp' => $this->xpForLevel(12) + 5000, 'expectedMinimum' => $this->xpForLevel(12)],
        ];

        foreach ($testCases as $testCase) {
            // Arrange
            $hero = Hero::factory()->create([
                'dominion_id' => $this->dominion->id,
                'name' => 'Test Hero',
                'experience' => $testCase['xp'],
            ]);

            // Act
            $minimumXp = $this->heroCalculator->getCurrentLevelXP($hero);

            // Assert
            $this->assertEquals(
                $testCase['expectedMinimum'],
                $minimumXp,
                "Hero with {$testCase['xp']} XP should have minimum of {$testCase['expectedMinimum']} for current level"
            );
        }
    }

    public function testRawExperienceComesFromTheClassCoefficient()
    {
        $this->heroOfClass('vanguard');

        $this->assertEquals(10.0, $this->heroCalculator->getRawExperienceGain($this->dominion, 5, 'invasion'));
        $this->assertEquals(8.0, $this->heroCalculator->getRawExperienceGain($this->dominion, 5, 'exploration'));
        $this->assertEquals(0, $this->heroCalculator->getRawExperienceGain($this->dominion, 5, 'spy'), 'Vanguards earn nothing from ops');
        $this->assertEquals(0, $this->heroCalculator->getRawExperienceGain($this->dominion, 5, 'magic'));
        $this->assertEquals(0, $this->heroCalculator->getRawExperienceGain($this->dominion, 5, 'wonder'), 'No class earns from wonders');
    }

    public function testShadowsEarnFullyFromOpsAndLessFromLand()
    {
        $this->heroOfClass('shadow');

        $this->assertEquals(5.0, $this->heroCalculator->getRawExperienceGain($this->dominion, 5, 'spy'));
        $this->assertEquals(10.0, $this->heroCalculator->getRawExperienceGain($this->dominion, 5, 'magic'));
        $this->assertEquals(5.0, $this->heroCalculator->getRawExperienceGain($this->dominion, 5, 'invasion'));
        $this->assertEquals(4.0, $this->heroCalculator->getRawExperienceGain($this->dominion, 5, 'exploration'));
    }

    public function testScionsEarnFromExplorationAndOpsButNotInvasion()
    {
        $this->heroOfClass('scion');

        $this->assertEquals(8.0, $this->heroCalculator->getRawExperienceGain($this->dominion, 5, 'exploration'));
        $this->assertEquals(5.0, $this->heroCalculator->getRawExperienceGain($this->dominion, 5, 'spy'));
        $this->assertEquals(10.0, $this->heroCalculator->getRawExperienceGain($this->dominion, 5, 'magic'));
        $this->assertEquals(0, $this->heroCalculator->getRawExperienceGain($this->dominion, 5, 'invasion'));
        $this->assertEquals(0, $this->heroCalculator->getRawExperienceGain($this->dominion, 5, 'raid'));
    }

    public function testDoctrinesNoLongerChangeExperience()
    {
        $hero = $this->heroOfClass('vanguard');
        $this->unlock($hero, 'lead_from_the_front');
        $this->dominion->load('hero');

        $this->assertEquals(10.0, $this->heroCalculator->getRawExperienceGain($this->dominion, 5, 'invasion'));
    }

    public function testNoExperienceWithoutAHero()
    {
        $this->assertEquals(0, $this->heroCalculator->getRawExperienceGain($this->dominion, 5, 'invasion'));
        $this->assertEquals(0, $this->heroCalculator->getDailyOpsXpCap(null));
    }

    public function testDailyOpsCapComesFromTheClass()
    {
        $this->assertEquals(120, $this->heroCalculator->getDailyOpsXpCap($this->heroOfClass('shadow')));
        $this->assertEquals(120, $this->heroCalculator->getDailyOpsXpCap(Hero::factory()->ofClass('scion')->make()));
        $this->assertEquals(0, $this->heroCalculator->getDailyOpsXpCap(Hero::factory()->ofClass('vanguard')->make()), 'Vanguards earn nothing from ops');
        $this->assertEquals(30, $this->heroCalculator->getDailyOpsXpCap(Hero::factory()->ofClass('champion')->make()));
        $this->assertEquals(0, $this->heroCalculator->getDailyOpsXpCap(Hero::factory()->ofClass('scholar')->make()), 'A removed class earns nothing');
    }

    public function testOnlyChampionsEarnBattleAndTournamentExperience()
    {
        $champion = Hero::factory()->ofClass('champion')->make();

        $this->assertEquals(70, $this->heroCalculator->getDailyBattleExperience($champion));
        $this->assertEquals(500, $this->heroCalculator->getTournamentWinExperience($champion));
        foreach (['vanguard', 'shadow', 'scion'] as $class) {
            $hero = Hero::factory()->ofClass($class)->make();
            $this->assertEquals(0, $this->heroCalculator->getDailyBattleExperience($hero), $class);
            $this->assertEquals(0, $this->heroCalculator->getTournamentWinExperience($hero), $class);
        }
        $this->assertEquals(0, $this->heroCalculator->getDailyBattleExperience(null));
    }

    public function testShrinesNoLongerBoostExperience()
    {
        $this->heroOfClass('vanguard');

        $this->dominion->building_shrine = 0;
        $withoutShrines = $this->heroCalculator->getExperienceMultiplier($this->dominion);
        $this->dominion->building_shrine = 10000;

        $this->assertEquals($withoutShrines, $this->heroCalculator->getExperienceMultiplier($this->dominion));
    }

    public function testGetExperienceGain_EqualsRawTimesMultiplier()
    {
        $this->heroOfClass('scion');

        foreach (['spy', 'magic', 'invasion', 'exploration'] as $source) {
            $raw = $this->heroCalculator->getRawExperienceGain($this->dominion, 5, $source);
            $multiplier = $this->heroCalculator->getExperienceMultiplier($this->dominion);
            $gain = $this->heroCalculator->getExperienceGain($this->dominion, 5, $source);
            $this->assertEqualsWithDelta($raw * $multiplier, $gain, 0.0001, "source={$source}");
        }
    }

    public function testGetNextLevelXP_ReturnsCorrectNextLevel()
    {
        $testCases = [
            ['xp' => $this->xpForLevel(1) - 1, 'expectedNext' => $this->xpForLevel(1)],
            ['xp' => $this->xpForLevel(1) + 50, 'expectedNext' => $this->xpForLevel(2)],
            ['xp' => $this->xpForLevel(3) + 50, 'expectedNext' => $this->xpForLevel(4)],
            ['xp' => $this->xpForLevel(5) + 50, 'expectedNext' => $this->xpForLevel(6)],
            ['xp' => $this->xpForLevel(12) + 5000, 'expectedNext' => 99999],
        ];

        foreach ($testCases as $testCase) {
            // Arrange
            $hero = Hero::factory()->create([
                'dominion_id' => $this->dominion->id,
                'name' => 'Test Hero',
                'experience' => $testCase['xp'],
            ]);

            // Act
            $nextLevelXp = $this->heroCalculator->getNextLevelXP($hero);

            // Assert
            $this->assertEquals(
                $testCase['expectedNext'],
                $nextLevelXp,
                "Hero with {$testCase['xp']} XP should need {$testCase['expectedNext']} XP for next level"
            );
        }
    }

    protected function heroAtExperience(float $experience, string $class = 'vanguard'): Hero
    {
        return Hero::factory()->create([
            'dominion_id' => $this->dominion->id,
            'name' => 'Test Hero',
            'class' => $class,
            'experience' => $experience,
        ]);
    }

    protected function heroOfClass(string $class): Hero
    {
        $hero = Hero::factory()->ownedBy($this->dominion)->ofClass($class)->create();
        $this->dominion->load('hero');

        return $hero;
    }

    protected function unlock(Hero $hero, string $key): void
    {
        HeroHeroUpgrade::create([
            'hero_id' => $hero->id,
            'hero_upgrade_id' => HeroUpgrade::where('key', $key)->firstOrFail()->id,
        ]);
        $hero->load('upgrades');
    }

    public function testUpgradeSlotsOnlyCoverDominionUpgrades()
    {
        $hero = $this->heroAtExperience($this->xpForLevel(12)); // Level 12

        $this->assertEquals([2, 4, 6], array_keys($this->heroCalculator->getUpgradeSlots($hero)), 'The level 1 doctrine slot is gone');
    }

    public function testOldDoctrinePicksDoNotShowAsASlot()
    {
        $hero = $this->heroAtExperience($this->xpForLevel(12));
        $this->unlock($hero, 'lead_from_the_front');

        $this->assertEquals([2, 4, 6], array_keys($this->heroCalculator->getUpgradeSlots($hero)));
        $this->assertFalse($this->heroCalculator->canUnlockUpgrade($hero, HeroUpgrade::where('key', 'lead_from_the_shadows')->firstOrFail()), 'Doctrines are inactive');
    }

    public function testLevelZeroClassUpgradesAreNeverSlots()
    {
        $hero = $this->heroAtExperience(0, 'scion');

        $this->assertArrayNotHasKey(0, $this->heroCalculator->getUpgradeSlots($hero));
        $this->assertEquals(0, $this->heroCalculator->getUnlockableUpgradeCount($hero));
        $this->assertFalse($this->heroCalculator->canUnlockUpgrade($hero, HeroUpgrade::where('key', 'revised_strategy')->firstOrFail()), 'Only offered with the class change');
    }

    public function testUnlockableCountGrowsWithLevel()
    {
        $this->assertEquals(0, $this->heroCalculator->getUnlockableUpgradeCount($this->heroAtExperience(0)));
        $this->assertEquals(0, $this->heroCalculator->getUnlockableUpgradeCount($this->heroAtExperience($this->xpForLevel(1))), 'Level 1');
        $this->assertEquals(1, $this->heroCalculator->getUnlockableUpgradeCount($this->heroAtExperience($this->xpForLevel(3))), 'Level 3: 2');
        $this->assertEquals(3, $this->heroCalculator->getUnlockableUpgradeCount($this->heroAtExperience($this->xpForLevel(9))), 'Level 9: 2, 4, 6');
    }

    public function testOnePickPerLevel()
    {
        $hero = $this->heroAtExperience($this->xpForLevel(3)); // Level 3
        $illusion = HeroUpgrade::where('key', 'illusion')->firstOrFail();
        $spyglass = HeroUpgrade::where('key', 'spyglass')->firstOrFail();
        $divination = HeroUpgrade::where('key', 'divination')->firstOrFail();

        $this->assertTrue($this->heroCalculator->canUnlockUpgrade($hero, $illusion));
        $this->assertFalse($this->heroCalculator->canUnlockUpgrade($hero, $divination), 'Needs level 4');

        $this->unlock($hero, 'illusion');

        $this->assertFalse($this->heroCalculator->canUnlockUpgrade($hero, $spyglass), 'Only one pick at level 2');
        $this->assertSame('illusion', $this->heroCalculator->getUpgradeSlots($hero)[2]->key);
    }

    public function testUpgradesDoNotGrantCombatStats()
    {
        $hero = $this->heroAtExperience($this->xpForLevel(6)); // Level 6
        $base = $this->heroCalculator->getBaseCombatStats(6);

        $this->unlock($hero, 'lead_from_the_front');
        $this->unlock($hero, 'evocation');

        $this->assertEquals($base, $this->heroCalculator->getHeroCombatStats($hero));
    }

    public function testCombatLevelIsTheHeroLevel()
    {
        $hero = $this->heroWithSkills(3, ['farmer' => 3]);

        $this->assertEquals(3, $this->heroCalculator->getCombatLevel($hero));
    }

    /**
     * @param array<string, int> $skills
     */
    protected function heroWithSkills(int $level, array $skills = []): Hero
    {
        $hero = Hero::factory()->ownedBy($this->dominion)->atLevel($level)->withSkills($skills)->create();
        $hero->setRelation('dominion', $this->dominion);

        return $hero;
    }
}
