<?php

namespace OpenDominion\Tests\Unit\Helpers;

use OpenDominion\Helpers\HeroHelper;
use OpenDominion\HeroCombat\Content\Loadouts\LoadoutSlot;
use OpenDominion\HeroCombat\Registry\CombatRegistry;
use OpenDominion\Models\Hero;
use OpenDominion\Tests\AbstractBrowserKitTestCase;
use OpenDominion\Tests\Traits\EnablesFullHeroProgression;

class HeroHelperTest extends AbstractBrowserKitTestCase
{
    use EnablesFullHeroProgression;

    /** @var HeroHelper */
    protected $heroHelper;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enableFullHeroProgression();

        $this->heroHelper = $this->app->make(HeroHelper::class);
    }

    public function testUpgradeTypesAreGroupedBySlotLevel(): void
    {
        $types = $this->heroHelper->getUpgradeTypesByLevel('vanguard');

        $this->assertEquals([2, 4, 6], array_keys($types));
        $this->assertEquals(['item', 'magic'], $types[2]);
        $this->assertArrayHasKey(0, $this->heroHelper->getUpgradeTypesByLevel('scion'), 'The Scion level 0 pick');
    }

    public function testClassExperienceSourcesAreListed(): void
    {
        $classes = $this->heroHelper->getClasses();

        $this->assertStringContainsString('exploration', $this->heroHelper->getClassExperienceSourcesDisplay($classes['scion']));
        $this->assertStringNotContainsString('invasion', $this->heroHelper->getClassExperienceSourcesDisplay($classes['scion']));
    }

    public function testOnlyEnabledClassesAreOffered(): void
    {
        $this->assertEquals(['vanguard', 'shadow', 'champion', 'scion'], $this->heroHelper->getEnabledClasses()->keys()->all());
        $this->assertEquals(['vanguard', 'shadow', 'champion'], $this->heroHelper->getBasicClasses()->keys()->all(), 'Scion is never a starting class');
    }

    public function testChampionEarnsFromBattlesAndTournaments(): void
    {
        $champion = $this->heroHelper->getClasses()['champion'];

        $this->assertGreaterThan(0, $champion['daily_battle_xp']);
        $this->assertGreaterThan($champion['daily_battle_xp'], $champion['tournament_win_xp']);
        $this->assertStringContainsString('PvP battles and tournaments', $this->heroHelper->getClassExperienceSourcesDisplay($champion));
        $this->assertCount(count($champion['xp']) + 2, $this->heroHelper->getClassExperienceRates($champion));
    }

    public function testRemovedClassesStillDisplay(): void
    {
        $this->assertArrayNotHasKey('scholar', $this->heroHelper->getClasses()->all());
        $this->assertNotEmpty($this->heroHelper->getClassDisplayName('scholar'));
        $this->assertNotEmpty($this->heroHelper->getClassIcon('scholar'));
    }

    public function testEachBasicClassEarnsFullyFromItsSpecialtyAndLessFromTheRest(): void
    {
        $classes = $this->heroHelper->getClasses();

        foreach (['shadow', 'champion'] as $key) {
            $this->assertEquals(['invasion', 'exploration', 'spy', 'magic'], array_keys($classes[$key]['xp']), $key);
        }
        $this->assertEquals(['invasion', 'exploration'], array_keys($classes['vanguard']['xp']), 'Vanguards earn nothing from ops');
        $this->assertArrayNotHasKey('ops_xp_cap', $classes['vanguard']);
        $this->assertGreaterThan($classes['shadow']['xp']['invasion'], $classes['vanguard']['xp']['invasion']);
        $this->assertGreaterThan($classes['champion']['xp']['magic'], $classes['shadow']['xp']['magic']);
        $this->assertGreaterThan($classes['champion']['ops_xp_cap'], $classes['shadow']['ops_xp_cap']);
    }

    public function testScionTakesTheBestOfVanguardAndShadowExceptInvasion(): void
    {
        $classes = $this->heroHelper->getClasses();

        $this->assertArrayNotHasKey('invasion', $classes['scion']['xp'], 'Scions give up invading');
        $this->assertEquals($classes['vanguard']['xp']['exploration'], $classes['scion']['xp']['exploration']);
        $this->assertEquals($classes['shadow']['xp']['spy'], $classes['scion']['xp']['spy']);
        $this->assertEquals($classes['shadow']['xp']['magic'], $classes['scion']['xp']['magic']);
        $this->assertEquals($classes['shadow']['ops_xp_cap'], $classes['scion']['ops_xp_cap']);
        $this->assertEquals(500, $classes['scion']['requirement_value']);
    }

    public function testDirectivesDoNotAppearAsSlotTypes(): void
    {
        $types = $this->heroHelper->getUpgradeTypesByLevel('scion');

        foreach ($types as $levelTypes) {
            $this->assertNotContains('directive', $levelTypes);
        }
    }

    public function testLoadoutOptionNamesComeFromTheirDefinition(): void
    {
        $registry = $this->app->make(CombatRegistry::class);

        $this->assertEquals('Backstab', $this->heroHelper->getLoadoutOptionName($registry->loadoutOption('backstab')));
        $this->assertEquals('Shadow Strike', $this->heroHelper->getLoadoutOptionName($registry->loadoutOption('shadow_strike')));
        $this->assertEquals('Swordbreaker Dagger', $this->heroHelper->getLoadoutOptionName($registry->loadoutOption('swordbreaker')));
    }

    public function testLoadoutOptionDescriptionsCoverEffectsAbilitiesAndGear(): void
    {
        $registry = $this->app->make(CombatRegistry::class);

        $this->assertStringContainsString('against a target that was Focused', $this->heroHelper->getLoadoutOptionDescription($registry->loadoutOption('backstab')));
        $this->assertStringContainsString('can\'t be evaded', $this->heroHelper->getLoadoutOptionDescription($registry->loadoutOption('shadow_strike')));
        $this->assertEquals('+2 Attack, -10 Evasion', $this->heroHelper->getLoadoutOptionDescription($registry->loadoutOption('greatsword')));
    }

    public function testLoadoutSummaryNamesTheTechniqueAndAbilityButNotGear(): void
    {
        $hero = new Hero([
            'skills' => ['blacksmith' => 5],
            'experience' => 5000,
            'loadout' => ['technique' => 'backstab', 'ability' => 'forge', 'gear' => ['greatsword']],
        ]);

        $this->assertEquals('Backstab, Forge', $this->heroHelper->getLoadoutSummary($hero));
    }

    public function testLoadoutSummaryLeavesOutEmptySlotsAndUnusableOptions(): void
    {
        $hero = new Hero(['experience' => 5000]);
        $this->assertSame('', $this->heroHelper->getLoadoutSummary($hero));

        $hero->loadout = ['technique' => 'backstab', 'ability' => 'shadow_strike'];
        $this->assertEquals('Backstab', $this->heroHelper->getLoadoutSummary($hero));
    }

    public function testLoadoutRequirementsNameTheClassForSignatures(): void
    {
        $registry = $this->app->make(CombatRegistry::class);

        $this->assertEquals('Requires Infiltrator rank 5', $this->heroHelper->getLoadoutOptionRequirement($registry->loadoutOption('shadow_strike')));
        $this->assertEquals('Requires the Scholar class and level 5', $this->heroHelper->getLoadoutOptionRequirement($registry->loadoutOption('combat_analysis')));
        $this->assertEquals('Requires level 7', $this->heroHelper->getLoadoutOptionRequirement($registry->loadoutOption('riposte')));
        $this->assertEquals('Requires level 5', $this->heroHelper->getLoadoutOptionRequirement($registry->loadoutOption('whirlwind')), 'Open to every class');
    }

    public function testReviewedAbilitiesAndTechniquesKeepTheirRulesInATooltip(): void
    {
        $registry = $this->app->make(CombatRegistry::class);

        foreach (['fortify', 'caltrops', 'shadow_strike', 'blade_flurry', 'whirlwind', 'volatile_mixture', 'forge', 'combat_analysis', 'mending', 'channeling', 'hardiness', 'backstab', 'feint', 'second_wind', 'restoration', 'shield_bash', 'riposte', 'spellbrand', 'battle_fury'] as $key) {
            $this->assertNotNull($this->heroHelper->getLoadoutOptionRulesTooltip($registry->loadoutOption($key)), "{$key} has been reviewed");
        }

        $this->assertNull($this->heroHelper->getLoadoutOptionRulesTooltip($registry->loadoutOption('greatsword')), 'Gear has no notes');
    }

    public function testLoadoutSlotRequirementsUseTheLowestOptionLevel(): void
    {
        $this->assertEquals('Reach level 3', $this->heroHelper->getLoadoutSlotRequirement(LoadoutSlot::Technique));
        $this->assertEquals('Reach level 5', $this->heroHelper->getLoadoutSlotRequirement(LoadoutSlot::Ability));
        $this->assertEquals('Reach level 3', $this->heroHelper->getLoadoutSlotRequirement(LoadoutSlot::Gear));
    }

    /**
     * @return array<string, array{float, string}>
     */
    public static function skillPointFormats(): array
    {
        return [
            'whole' => [3, '3'],
            'one decimal' => [1.4, '1.4'],
            'rounded down, never up' => [1.948, '1.9'],
            'just under a whole point' => [2.99, '2.9'],
            'zero' => [0, '0'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('skillPointFormats')]
    public function testFormatSkillPoints(float $points, string $expected): void
    {
        $this->assertSame($expected, $this->heroHelper->formatSkillPoints($points));
    }
}
