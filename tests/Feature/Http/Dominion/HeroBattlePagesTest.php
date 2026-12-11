<?php

namespace OpenDominion\Tests\Feature\Http\Dominion;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use OpenDominion\HeroCombat\Content\Effects\Techniques\Backstab;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\Hero;
use OpenDominion\Models\HeroBattle;
use OpenDominion\Models\HeroCombatant;
use OpenDominion\Models\Race;
use OpenDominion\Services\Dominion\HeroBattleService;
use OpenDominion\Tests\AbstractTestCase;
use OpenDominion\Tests\Traits\EnablesFullHeroProgression;

class HeroBattlePagesTest extends AbstractTestCase
{
    use DatabaseTransactions;
    use EnablesFullHeroProgression;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enableFullHeroProgression();
    }

    protected function heroDominion(): Dominion
    {
        $user = $this->createAndImpersonateUser();
        $round = $this->createRound('-7 days');
        $dominion = $this->createDominionWithLegacyStats($user, $round, Race::where('name', 'Human')->firstOrFail());
        Hero::factory()->create([
            'dominion_id' => $dominion->id,
            'name' => 'Page Hero',
            'class' => 'vanguard',
            'skills' => ['blacksmith' => 4],
            'experience' => $this->xpForLevel(4) + 250,
        ]);
        $this->selectDominion($dominion->fresh());

        return $dominion->fresh();
    }

    /**
     * Locks in one hero's order through the route.
     */
    protected function lockIn(HeroBattle $battle, HeroCombatant $combatant, string $action, ?int $target = null): void
    {
        $this->post(route('dominion.heroes.battles.orders'), [
            'battle' => $battle->id,
            'orders' => [$combatant->id => ['action' => $action, 'target' => $target]],
        ])->assertRedirect(route('dominion.heroes.battles'));
    }

    public function testPracticePageListsRegisteredEncounters(): void
    {
        $this->heroDominion();

        $this->get(route('dominion.heroes.battles.practice'))
            ->assertOk()
            ->assertSee('Admiral Varos')
            ->assertSee('Eliza, the Heart of Ice')
            ->assertSee('The Lich King');
    }

    public function testActiveBattlePageShowsSidesEffectsAndActions(): void
    {
        $dominion = $this->heroDominion();
        $battle = app(HeroBattleService::class)->createEncounterBattle('lich_king', [$dominion], 'practice');
        $player = $battle->combatants()->where('dominion_id', $dominion->id)->firstOrFail();
        $player->update(['automated' => false]);

        $this->get(route('dominion.heroes.battles'))
            ->assertOk()
            ->assertSee('Your side')
            ->assertSee('Opponents')
            ->assertSee('Tome of Power')
            ->assertSee('Enrage')
            ->assertSee('Power Source')
            ->assertSee('data-action="attack"', false)
            ->assertSee('data-action="recover"', false)
            ->assertSeeInOrder(['Your side', 'Opponents', 'Turn 1 orders', 'Lock in turn 1'])
            ->assertDontSee('Queued:');
    }

    public function testActiveBattlesSpanThePageAboveHistoryAndInformation(): void
    {
        $this->heroDominion();

        $content = $this->get(route('dominion.heroes.battles'))->assertOk()->getContent();

        $active = strpos($content, 'Active Battles</span>');
        $previous = strpos($content, 'Previous Battles</span>');
        $information = strpos($content, '<span class="card-title">How Hero Battles Work</span>');

        $this->assertNotFalse($active);
        $this->assertLessThan($previous, $active);
        $this->assertLessThan($information, $previous);
        $this->assertLessThan($active, strpos($content, '<div class="col-12">'), 'Active Battles has the whole row');
    }

    public function testBattleButtonsStayInTheActiveBattlesHeader(): void
    {
        $this->heroDominion();

        $content = $this->get(route('dominion.heroes.battles'))->assertOk()->getContent();

        $header = substr($content, strpos($content, 'Active Battles</span>'));
        $header = substr($header, 0, strpos($header, 'class="card-body"'));

        $this->assertStringContainsString(route('dominion.heroes.battles.practice'), $header);
        $this->assertStringContainsString(route('dominion.heroes.battles.queue'), $header);
    }

    public function testBattleButtonsAreHiddenDuringABattle(): void
    {
        $dominion = $this->heroDominion();
        app(HeroBattleService::class)->createEncounterBattle('heart_of_ice', [$dominion], 'practice');

        $this->get(route('dominion.heroes.battles'))
            ->assertOk()
            ->assertDontSee(route('dominion.heroes.battles.practice'), false)
            ->assertDontSee(route('dominion.heroes.battles.queue'), false);
    }

    public function testBattlePageShowsTheHerosTechniques(): void
    {
        $dominion = $this->heroDominion();
        $dominion->hero->update(['experience' => $this->xpForLevel(7), 'loadout' => ['technique' => 'shield_bash']]);
        app(HeroBattleService::class)->createEncounterBattle('heart_of_ice', [$dominion->fresh()], 'practice');

        $this->get(route('dominion.heroes.battles'))
            ->assertOk()
            ->assertSee('Shield Bash');
    }

    public function testEquippedClassAbilitiesJoinTheHerosActions(): void
    {
        $dominion = $this->heroDominion();
        $dominion->hero->update([
            'experience' => $this->xpForLevel(5),
            'skills' => ['blacksmith' => 4, 'infiltrator' => 5],
            'loadout' => ['ability' => 'shadow_strike'],
        ]);
        $battle = app(HeroBattleService::class)->createEncounterBattle('heart_of_ice', [$dominion->fresh()], 'practice');
        $player = $battle->combatants()->where('dominion_id', $dominion->id)->firstOrFail();

        $this->assertContains('shadow_strike', $player->abilities);
        $this->get(route('dominion.heroes.battles'))
            ->assertOk()
            ->assertSee('Shadow Strike')
            ->assertSee('data-action="shadow_strike"', false);
    }

    public function testCoopBattleQueuesAheadAndOffersToGuardTheAlly(): void
    {
        $dominion = $this->heroDominion();
        $ally = $this->createDominionWithLegacyStats($this->createUser(), $dominion->round, Race::where('name', 'Human')->firstOrFail());
        Hero::factory()->create([
            'dominion_id' => $ally->id,
            'name' => 'Ally Hero',
            'experience' => $this->xpForLevel(4) + 250,
        ]);
        $battle = app(HeroBattleService::class)->createEncounterBattle('grand_magister', [$dominion, $ally->refresh()], 'practice');
        $battle->combatants()->whereNotNull('hero_id')->update(['automated' => false]);
        $player = $battle->combatants()->where('dominion_id', $dominion->id)->firstOrFail();

        $this->get(route('dominion.heroes.battles'))
            ->assertOk()
            ->assertSee('Queue turn 1')
            ->assertSee('data-waiting-on-you', false)
            ->assertSee('Guard Ally Hero')
            ->assertSee('Heal Ally Hero');

        $this->lockIn($battle, $player, 'defend');
        $this->assertEquals(1, $battle->fresh()->current_turn, 'The turn waits for the other player');

        $this->get(route('dominion.heroes.battles'))
            ->assertOk()
            ->assertSee('Queue turn 2')
            ->assertSee('Queued:')
            ->assertSee('Waiting for Ally Hero')
            ->assertDontSee('data-waiting-on-you', false)
            ->assertSeeInOrder(['Plan', 'T1', 'Defend']);
    }

    public function testHeroOnAutopilotOffersToCancelIt(): void
    {
        $dominion = $this->heroDominion();
        $battle = app(HeroBattleService::class)->createEncounterBattle('heart_of_ice', [$dominion], 'practice');
        $battle->combatants()->where('dominion_id', $dominion->id)->update(['automated' => true]);

        $this->get(route('dominion.heroes.battles'))
            ->assertOk()
            ->assertSee('Page Hero is on autopilot')
            ->assertSee('Cancel autopilot')
            ->assertDontSee('data-action="attack"', false);
    }

    public function testQueueingAnActionThroughTheRouteResolvesTheTurn(): void
    {
        $dominion = $this->heroDominion();
        $battle = app(HeroBattleService::class)->createEncounterBattle('heart_of_ice', [$dominion], 'practice');
        $player = $battle->combatants()->where('dominion_id', $dominion->id)->firstOrFail();

        $this->lockIn($battle, $player, 'defend');

        $this->assertEquals(2, $battle->fresh()->current_turn);

        $this->get(route('dominion.heroes.battles'))
            ->assertOk()
            ->assertSee('takes a defensive stance');
    }

    public function testBattleReportRendersFinishedTeamBattle(): void
    {
        $dominion = $this->heroDominion();
        $battle = app(HeroBattleService::class)->createEncounterBattle('admiral_varos', [$dominion], 'practice');
        $battle->combatants()->update(['automated' => true]);
        app(HeroBattleService::class)->processTurn($battle->fresh());

        $this->get(route('dominion.heroes.battles.report', ['battle' => $battle->id]))
            ->assertOk()
            ->assertSee('Admiral Varos')
            ->assertSee("Turn {$battle->fresh()->current_turn} results")
            ->assertSee('Earlier turns');
    }

    public function testBattlePageSummarisesTheLastTurnFromTheViewersSide(): void
    {
        $dominion = $this->heroDominion();
        $battle = app(HeroBattleService::class)->createEncounterBattle('heart_of_ice', [$dominion], 'practice');
        $player = $battle->combatants()->where('dominion_id', $dominion->id)->firstOrFail();

        $this->lockIn($battle, $player, 'defend');

        $content = $this->get(route('dominion.heroes.battles'))->assertOk()->getContent();

        $this->assertStringContainsString('Turn 1 results', $content);
        $this->assertStringContainsString('<span class="turn-name-ally">Page Hero</span>: Defend', $content);
        $this->assertMatchesRegularExpression('/<span class="turn-name-enemy">[^<]+<\/span>: /', $content);
        $this->assertStringContainsString('<span class="turn-name-ally">Page Hero</span> takes a defensive stance.', $content);
        $this->assertStringNotContainsString('<div class="turn-phase-name">Defeats</div>', $content, 'Nobody fell on turn 1');
    }

    /**
     * Splits the heroes page header into its Dominion and Hero Battle sections.
     *
     * @return array{dominion: string, heroBattle: string}
     */
    protected function heroSections(string $content): array
    {
        $dominionStart = strpos($content, 'ra-tower"></i> Dominion Bonuses');
        $heroBattleStart = strpos($content, 'ra-axe"></i> Hero Battles');
        $upgradesStart = strpos($content, 'id="hero-upgrades"');
        $this->assertNotFalse($dominionStart);
        $this->assertNotFalse($heroBattleStart);
        $this->assertNotFalse($upgradesStart);

        return [
            'dominion' => substr($content, $dominionStart, $heroBattleStart - $dominionStart),
            'heroBattle' => substr($content, $heroBattleStart, $upgradesStart - $heroBattleStart),
        ];
    }

    /**
     * The loadout form's table row for one option.
     */
    protected function loadoutRow(string $loadout, string $key): string
    {
        $start = strpos($loadout, "id=\"loadout_{$key}\"");
        $this->assertNotFalse($start, "{$key} is in the loadout form");

        return substr($loadout, $start, strpos($loadout, '</tr>', $start) - $start);
    }

    public function testHeroesPageShowsTheHeroBannerWithLevelProgress(): void
    {
        $this->heroDominion();

        $this->get(route('dominion.heroes'))
            ->assertOk()
            ->assertSee('Page Hero')
            ->assertSee('Level 4 ' . app(\OpenDominion\Helpers\HeroHelper::class)->getClassDisplayName('vanguard'))
            ->assertSee(number_format($this->xpForLevel(4) + 250) . ' / ' . number_format($this->xpForLevel(5)) . ' XP · ' . number_format($this->xpForLevel(5) - $this->xpForLevel(4) - 250) . ' to level 5');
    }

    public function testHeroesPageSplitsUpgradesFromTheLoadout(): void
    {
        $dominion = $this->heroDominion();
        $dominion->hero->update(['experience' => $this->xpForLevel(5), 'loadout' => ['technique' => 'backstab']]);

        $sections = $this->heroSections($this->get(route('dominion.heroes'))->assertOk()->getContent());

        $this->assertStringNotContainsString('data-upgrade-level="1"', $sections['dominion'], 'No doctrine slot');
        $this->assertStringContainsString('Lv 2 · Item or Magic', $sections['dominion']);
        $this->assertStringContainsString('Choose upgrade', $sections['dominion']);
        $this->assertStringContainsString('<a href="#hero-upgrades" class="hero-tile hero-tile-open" data-upgrade-level="2">', $sections['dominion']);
        $this->assertStringContainsString('Reach level 6', $sections['dominion']);
        $this->assertStringNotContainsString('Technique', $sections['dominion']);

        $this->assertStringContainsString('Backstab', $sections['heroBattle']);
        $this->assertStringContainsString('against a target that was Focused at the start of the turn', $sections['heroBattle']);
        $this->assertStringContainsString('<a href="#hero-loadout" class="hero-tile hero-tile-open" data-loadout-slot="ability">', $sections['heroBattle']);
        $this->assertStringContainsString('<a href="#hero-loadout" class="hero-tile hero-tile-open" data-loadout-slot="gear">', $sections['heroBattle'], 'The first gear slot is open');
        $this->assertSame(1, substr_count($sections['heroBattle'], 'Reach level 7'), 'The second gear slot opens later');
        $this->assertStringNotContainsString('Choose upgrade', $sections['heroBattle']);
    }

    public function testHeroesPageShowsRatingAndGearStatChanges(): void
    {
        $dominion = $this->heroDominion();
        $dominion->hero->forceFill(['experience' => $this->xpForLevel(9), 'loadout' => ['gear' => ['greatsword']], 'combat_rating' => 1043, 'stat_combat_wins' => 7, 'stat_combat_losses' => 4, 'stat_combat_draws' => 1])->save();

        $heroBattle = $this->heroSections($this->get(route('dominion.heroes'))->assertOk()->getContent())['heroBattle'];

        $this->assertMatchesRegularExpression('/Rating<\/div>\s*<div class="hero-stat-value">1043<\/div>\s*<div class="hero-stat-change">7-4-1<\/div>/', $heroBattle);
        $this->assertMatchesRegularExpression('/Attack<\/div>\s*<div class="hero-stat-value">42<\/div>\s*<div class="hero-stat-change text-green">\+2<\/div>/', $heroBattle);
        $this->assertMatchesRegularExpression('/Evasion<\/div>\s*<div class="hero-stat-value">0<\/div>\s*<div class="hero-stat-change text-red">-10<\/div>/', $heroBattle);
        $this->assertMatchesRegularExpression('/Defense<\/div>\s*<div class="hero-stat-value">20<\/div>\s*<div class="hero-stat-change"><\/div>/', $heroBattle);
    }

    public function testHeroesPageListsRankedSkillsBeforeUnrankedOnes(): void
    {
        $dominion = $this->heroDominion();
        $dominion->hero->update(['skills' => ['blacksmith' => 2, 'architect' => 1]]);

        $dominionSection = $this->heroSections($this->get(route('dominion.heroes'))->assertOk()->getContent())['dominion'];
        $unrankedStart = strpos($dominionSection, 'id="hero-unranked-skills"');
        $this->assertNotFalse($unrankedStart);
        $ranked = substr($dominionSection, 0, $unrankedStart);
        $unranked = substr($dominionSection, $unrankedStart);

        $this->assertStringContainsString('data-skill="blacksmith" data-rank="2"', $ranked);
        $this->assertStringContainsString('data-skill="architect" data-rank="1"', $ranked);
        $this->assertStringContainsString('data-skill="farmer" data-rank="0"', $unranked);
        $this->assertStringNotContainsString('data-skill="farmer"', $ranked);
        $this->assertStringNotContainsString('data-skill="steward"', $dominionSection, 'Disabled skills that were never ranked are hidden');

        $enabledCount = app(\OpenDominion\Helpers\HeroHelper::class)->getEnabledSkills()->count();
        $this->assertSame($enabledCount - 2, substr_count($unranked, 'data-skill="'));
        $this->assertStringContainsString(route('dominion.heroes.skills'), $ranked);
    }

    public function testRankingUpASkillThroughTheRoute(): void
    {
        $dominion = $this->heroDominion();
        $dominion->hero->update(['skills' => ['blacksmith' => 3]]);

        $this->post(route('dominion.heroes.skills'), ['skill' => 'farmer'])
            ->assertRedirect(route('dominion.heroes'));

        $this->assertEquals(1, $dominion->hero->fresh()->skills['farmer']);
    }

    public function testRankingUpWithoutRenownShowsAnError(): void
    {
        $dominion = $this->heroDominion();

        $this->from(route('dominion.heroes'))
            ->post(route('dominion.heroes.skills'), ['skill' => 'farmer'])
            ->assertRedirect(route('dominion.heroes'))
            ->assertSessionHasErrors();

        $this->assertArrayNotHasKey('farmer', $dominion->hero->fresh()->skills);
    }

    public function testHeroesPageHidesTheShrineBonusWithoutShrines(): void
    {
        $this->heroDominion();

        $this->get(route('dominion.heroes'))
            ->assertOk()
            ->assertDontSee('Your hero bonuses are being increased by')
            ->assertDontSee('Before your hero bonus increase');
    }

    public function testHeroesPageShowsTheShrineBonusWithShrines(): void
    {
        $dominion = $this->heroDominion();
        $dominion->update(['building_shrine' => 5]);

        $dominionSection = $this->heroSections($this->get(route('dominion.heroes'))->assertOk()->getContent())['dominion'];
        $this->assertMatchesRegularExpression('/Your hero bonuses are being increased by \d+\.\d{2}%/', $dominionSection);
        $this->assertMatchesRegularExpression('/-\d+\.\d{2}% military training cost<\/span>\s*<span class="hero-class-note"[^>]*>\(-0\.80%\)<\/span>/', $dominionSection);
    }

    public function testUpgradeAndLoadoutFormsAreSeparate(): void
    {
        $this->heroDominion();

        $content = $this->get(route('dominion.heroes'))
            ->assertOk()
            ->assertDontSee('<th>Effect</th>', false)
            ->assertDontSee('Combat Upgrades')
            ->getContent();

        $upgradesStart = strpos($content, 'id="hero-upgrades"');
        $upgrades = substr($content, $upgradesStart, strpos($content, '</form>', $upgradesStart) - $upgradesStart);
        $loadoutStart = strpos($content, 'id="hero-loadout"');
        $loadout = substr($content, $loadoutStart, strpos($content, '</form>', $loadoutStart) - $loadoutStart);

        $this->assertLessThan($loadoutStart, $upgradesStart, 'Combat Loadout sits beneath Hero Upgrades');
        $this->assertStringContainsString('ra-tower me-1"></i> Hero Upgrades', $upgrades);
        $this->assertStringNotContainsString('Experience gains from invasion and exploration are doubled', $upgrades, 'Doctrines are inactive');
        $this->assertStringContainsString('Failed spy ops no longer reveal your identity', $upgrades);
        $this->assertStringContainsString('-1 wizard strength cost of self spells', $upgrades);
        $this->assertStringNotContainsString('Backstab', $upgrades);
        $this->assertStringNotContainsString('Greatsword', $upgrades);

        $this->assertStringContainsString('ra-axe me-1"></i> Combat Loadout', $loadout);
        $this->assertStringContainsString('fa-info-circle', $this->loadoutRow($loadout, 'backstab'));
        $this->assertStringContainsString('+2 Attack, -10 Evasion', $loadout);
        $this->assertStringContainsString('Being attacked while Defending Staggers the attacker', $loadout);
        $this->assertStringContainsString('fa-info-circle', $this->loadoutRow($loadout, 'shadow_strike'), 'Reviewed abilities keep their rules in a tooltip');
        $this->assertStringNotContainsString('wizard strength', $loadout);
    }

    public function testChosenTilesKeepTheFullDescriptionInATooltip(): void
    {
        $dominion = $this->heroDominion();
        $dominion->hero->update(['experience' => $this->xpForLevel(6), 'loadout' => ['technique' => 'backstab']]);
        \OpenDominion\Models\HeroHeroUpgrade::create([
            'hero_id' => $dominion->hero->id,
            'hero_upgrade_id' => \OpenDominion\Models\HeroUpgrade::where('key', 'evocation')->firstOrFail()->id,
        ]);

        $sections = $this->heroSections($this->get(route('dominion.heroes'))->assertOk()->getContent());

        $this->assertStringContainsString('<div class="hero-tile" title="+10% fireball damage" data-bs-toggle="tooltip" tabindex="0" data-upgrade="evocation">', $sections['dominion']);
        $this->assertStringContainsString('<div class="hero-tile" title="Your attacks deal +' . Backstab::BONUS_DAMAGE . ' damage', $sections['heroBattle']);
    }

    public function testHeroStatsSitBeneathTheLoadoutTiles(): void
    {
        $this->heroDominion();

        $heroBattle = $this->heroSections($this->get(route('dominion.heroes'))->assertOk()->getContent())['heroBattle'];

        $this->assertLessThan(strpos($heroBattle, 'class="hero-stats"'), strpos($heroBattle, 'class="hero-tiles"'));
    }

    public function testLoadoutFormShowsWhatIsEquippedAndWhatIsLocked(): void
    {
        $dominion = $this->heroDominion();
        $dominion->hero->update(['experience' => $this->xpForLevel(3), 'loadout' => ['technique' => 'backstab']]);

        $content = $this->get(route('dominion.heroes'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/id="loadout_backstab"\s+value="backstab"\s+checked/', $content);
        $this->assertMatchesRegularExpression('/id="loadout_riposte"\s+value="riposte"\s+disabled data-locked/', $content);
        $this->assertMatchesRegularExpression('/name="gear\[\]"\s+id="loadout_greatsword"\s+value="greatsword"\s*>/', $content);
        $this->assertStringContainsString('<small class="text-muted">Requires level 7</small>', $content);
    }

    public function testClassOptionsKeepTheirRequirementOnceMet(): void
    {
        $dominion = $this->heroDominion();
        $dominion->hero->update(['experience' => $this->xpForLevel(5), 'skills' => ['blacksmith' => 5]]);
        $heroHelper = app(\OpenDominion\Helpers\HeroHelper::class);
        $registry = app(\OpenDominion\HeroCombat\Registry\CombatRegistry::class);

        $content = $this->get(route('dominion.heroes'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/id="loadout_forge"\s+value="forge"\s*>/', $content, 'Forge is available');
        $this->assertStringContainsString($heroHelper->getLoadoutOptionRequirement($registry->loadoutOption('forge')), $this->loadoutRow($content, 'forge'));
        $this->assertStringNotContainsString('text-muted', $this->loadoutRow($content, 'backstab'), 'A met level requirement is hidden');
    }

    public function testEmptySlotTilesOnlyHighlightOptionsTheHeroCanEquip(): void
    {
        $dominion = $this->heroDominion();
        $dominion->hero->update(['experience' => $this->xpForLevel(5), 'skills' => ['blacksmith' => 5]]);

        $content = $this->get(route('dominion.heroes'))->assertOk()->getContent();

        $this->assertSame(3, preg_match_all('/<tr class="hero-loadout-option[^"]*" data-slot="ability" data-available>/', $content), 'The Blacksmith signature, Blade Flurry and Whirlwind');
        $this->assertSame(5, preg_match_all('/<tr class="hero-loadout-option[^"]*" data-slot="technique" data-available>/', $content), 'Technique I only');
        $this->assertSame(6, preg_match_all('/<tr class="hero-loadout-option[^"]*" data-slot="gear" data-available>/', $content));
        $this->assertStringContainsString('.hero-loadout-option[data-available][data-slot=', $content);
    }

    public function testSavingTheLoadoutThroughTheRoute(): void
    {
        $dominion = $this->heroDominion();
        $dominion->hero->update(['experience' => $this->xpForLevel(12)]);

        $this->post(route('dominion.heroes.loadout'), [
            'technique' => 'riposte',
            'ability' => '',
            'gear' => ['greatsword', 'hooded_cloak'],
        ])->assertRedirect(route('dominion.heroes'));

        $this->assertEquals(
            ['technique' => 'riposte', 'ability' => null, 'gear' => ['greatsword', 'hooded_cloak']],
            $dominion->hero->fresh()->loadout
        );
    }

    public function testSavingAnInvalidLoadoutShowsAnError(): void
    {
        $dominion = $this->heroDominion();

        $this->from(route('dominion.heroes'))
            ->post(route('dominion.heroes.loadout'), ['technique' => 'riposte'])
            ->assertRedirect(route('dominion.heroes'))
            ->assertSessionHasErrors();

        $this->assertNull($dominion->hero->fresh()->loadout);
    }

    public function testSidebarBadgeCountsUpgradesAndEmptyLoadoutSlots(): void
    {
        $dominion = $this->heroDominion();
        $dominion->hero->update(['experience' => $this->xpForLevel(3)]);

        $this->assertMatchesRegularExpression(
            '/Heroes\s*<span class="badge text-bg-primary">3<\/span>/',
            $this->get(route('dominion.heroes'))->assertOk()->getContent(),
            'Level 2 upgrade, the technique slot and the first gear slot'
        );
    }

    public function testSidebarBadgeCountsEverySpendableSkillPoint(): void
    {
        $dominion = $this->heroDominion();
        $dominion->hero->update(['experience' => $this->xpForLevel(3), 'renown' => 3000, 'skills' => [], 'loadout' => ['technique' => 'backstab', 'gear' => ['greatsword']]]);

        $this->assertMatchesRegularExpression(
            '/Heroes\s*<span class="badge text-bg-primary">4<\/span>/',
            $this->get(route('dominion.heroes'))->assertOk()->getContent(),
            'The level 2 upgrade, and 3 skill points to spend'
        );
    }

    /**
     * @return array<string, array{int, array<string, int>, int, string, string, bool}>
     */
    public static function rankUpStatuses(): array
    {
        return [
            'enough skill points' => [3, ['blacksmith' => 1], 0, 'farmer', 'available', false],
            'not enough skill points stays clickable' => [3, ['blacksmith' => 3], 500, 'farmer', 'points', false],
            'shrine skill points make it affordable' => [3, ['blacksmith' => 3], 1000, 'farmer', 'available', false],
            'rank at the hero level' => [3, ['blacksmith' => 3], 5000, 'blacksmith', 'level-cap', true],
            'highest rank' => [10, ['blacksmith' => 10], 0, 'blacksmith', 'max-rank', true],
        ];
    }

    /**
     * @param array<string, int> $skills
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('rankUpStatuses')]
    public function testHeroesPageShowsWhetherEachSkillCanRankUp(int $level, array $skills, int $shrineRenown, string $skill, string $status, bool $disabled): void
    {
        $dominion = $this->heroDominion();
        $levelRenown = $level * \OpenDominion\Calculators\Dominion\HeroCalculator::RENOWN_PER_LEVEL;
        $dominion->hero->update(['experience' => $this->xpForLevel($level), 'skills' => $skills, 'renown' => $levelRenown + $shrineRenown]);

        $page = new \Symfony\Component\DomCrawler\Crawler($this->get(route('dominion.heroes'))->assertOk()->getContent());

        $button = $page->filter(sprintf('[data-skill="%s"] button[data-rank-up-status]', $skill));
        $this->assertEquals($status, $button->attr('data-rank-up-status'));
        $this->assertSame($disabled, $button->attr('disabled') !== null);
        $this->assertEquals('Rank up', trim($button->text()));
    }

    public function testStatisticsAdvisorShowsSkillPointsPerLevelWithShrines(): void
    {
        $dominion = $this->heroDominion();
        $dominion->update(['building_shrine' => 50]);
        $heroCalculator = app(\OpenDominion\Calculators\Dominion\HeroCalculator::class);
        $expected = $heroCalculator->renownToSkillPoints($heroCalculator->getLevelUpRenown($dominion->fresh()));

        $page = new \Symfony\Component\DomCrawler\Crawler($this->get(route('dominion.advisors.statistics'))->assertOk()->getContent());

        $this->assertGreaterThan(1, $expected);
        $this->assertEquals(app(\OpenDominion\Helpers\HeroHelper::class)->formatSkillPoints($expected), $page->filter('[data-stat="hero-skill-points"] strong')->text());
    }

    public function testHeroesPageShowsTheShrineSkillPointBonusWithoutLeakingBladeDirectives(): void
    {
        $dominion = $this->heroDominion();
        $dominion->update(['building_shrine' => 50]);
        $expected = app(\OpenDominion\Calculators\Dominion\HeroCalculator::class)->getShrineMultiplierBonus($dominion->fresh());

        $content = $this->get(route('dominion.heroes'))->assertOk()->getContent();
        $bonus = (new \Symfony\Component\DomCrawler\Crawler($content))->filter('[data-skill-points] [data-shrine-skill-point-bonus]');

        $this->assertStringNotContainsString('@if', $content);
        $this->assertStringNotContainsString('@endif', $content);
        $this->assertCount(1, $bonus);
        $this->assertEqualsWithDelta($expected * 100, (float) $bonus->attr('data-shrine-skill-point-bonus'), 0.0001);
    }

    public function testHeroesPageHidesTheShrineSkillPointBonusWithoutShrines(): void
    {
        $dominion = $this->heroDominion();
        $dominion->update(['building_shrine' => 0]);

        $page = new \Symfony\Component\DomCrawler\Crawler($this->get(route('dominion.heroes'))->assertOk()->getContent());

        $this->assertCount(1, $page->filter('[data-skill-points]'));
        $this->assertCount(0, $page->filter('[data-shrine-skill-point-bonus]'));
    }

    /**
     * @return array<string, array{int, int, int|null}>
     */
    public static function skillPointDisplays(): array
    {
        return [
            'a partial point shows whole points and progress' => [2400, 2, 40],
            'whole points show no progress' => [3000, 3, null],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('skillPointDisplays')]
    public function testHeroesPageShowsWholeSkillPointsAndProgressTowardTheNext(int $shrineRenown, int $wholePoints, ?int $progress): void
    {
        $dominion = $this->heroDominion();
        $dominion->hero->update(['renown' => 4000 + $shrineRenown]);

        $page = new \Symfony\Component\DomCrawler\Crawler($this->get(route('dominion.heroes'))->assertOk()->getContent());

        $skillPoints = $page->filter('[data-skill-points]');
        $this->assertEquals($wholePoints, $skillPoints->attr('data-skill-points'));
        $this->assertEquals((string) $wholePoints, $skillPoints->filter('b')->text());
        $progressBar = $skillPoints->filter('[data-skill-point-progress]');
        if ($progress === null) {
            $this->assertCount(0, $progressBar);
        } else {
            $this->assertEquals($progress, $progressBar->attr('data-skill-point-progress'));
        }
    }

    public function testHeroesPageLinksToTheClassChangePage(): void
    {
        $this->heroDominion();

        $page = new \Symfony\Component\DomCrawler\Crawler($this->get(route('dominion.heroes'))->assertOk()->getContent());

        $this->assertEquals(route('dominion.heroes.class'), $page->filter('#hero-class-change a')->attr('href'));
        $this->assertCount(0, $page->filter('#hero-class-change form'), 'The change itself happens on the class page');
        $this->assertCount(0, $page->filter('.hero-banner a[href="' . route('dominion.heroes.class') . '"]'), 'The banner has no class change button');
        $this->assertCount(1, $page->filter('.col-md-3 .card #hero-class-change'), 'Class change sits in the Information panel');
        $this->assertCount(2, $page->filter('.col-md-3 > .card'), 'Information and Levels, with no separate class panel');
        $this->assertEquals('4', $page->filter('#hero-levels tr.table-active')->attr('data-level'));
        $this->assertCount(2, $page->filter('#hero-levels thead th'), 'Level and XP only');
    }

    public function testSidebarBadgeSkipsFilledLoadoutSlots(): void
    {
        $dominion = $this->heroDominion();
        $dominion->hero->update(['experience' => $this->xpForLevel(3), 'loadout' => ['technique' => 'backstab']]);

        $this->assertMatchesRegularExpression(
            '/Heroes\s*<span class="badge text-bg-primary">2<\/span>/',
            $this->get(route('dominion.heroes'))->assertOk()->getContent()
        );
    }

    public function testScribesListCombatLoadoutOptions(): void
    {
        $this->createAndImpersonateUser();

        $this->get(route('scribes.heroes'))
            ->assertOk()
            ->assertSee('Combat Loadout')
            ->assertSee('Vestments of Renewal')
            ->assertSee(str_replace('Requires ', '', app(\OpenDominion\Helpers\HeroHelper::class)->getLoadoutOptionRequirement(app(\OpenDominion\HeroCombat\Registry\CombatRegistry::class)->loadoutOption('shadow_strike'))));
    }

    public function testScribesClassTablePutsXpUnitsUnderTheirSourceAndHasNoTournamentColumn(): void
    {
        $this->createAndImpersonateUser();

        $table = (new \Symfony\Component\DomCrawler\Crawler($this->get(route('scribes.heroes'))->assertOk()->getContent()))->filter('#hero-classes');
        $headerCount = $table->filter('thead th')->count();

        $this->assertCount(4, $table->filter('thead th small'), 'Invasion, exploration, espionage and magic each carry a unit line');
        $this->assertEquals(9, $headerCount);
        foreach ($table->filter('tbody tr') as $row) {
            $this->assertCount($headerCount, (new \Symfony\Component\DomCrawler\Crawler($row))->filter('td'));
        }
        foreach (['vanguard', 'shadow', 'champion'] as $basicClass) {
            $this->assertEquals('--', trim($table->filter("tr[data-class=\"{$basicClass}\"] td")->last()->text()), "{$basicClass} has no requirement");
        }
        $this->assertNotEquals('--', trim($table->filter('tr[data-class="scion"] td')->last()->text()));
    }

    public function testScribesSkillRanksStopAtTheMaxRankAndLevelsListOnlyXp(): void
    {
        $this->createAndImpersonateUser();
        $heroCalculator = app(\OpenDominion\Calculators\Dominion\HeroCalculator::class);
        $enabledSkillCount = count(app(\OpenDominion\Helpers\HeroHelper::class)->getEnabledSkills());
        $page = new \Symfony\Component\DomCrawler\Crawler($this->get(route('scribes.heroes'))->assertOk()->getContent());

        $ranks = $page->filter('#hero-skill-ranks');
        $this->assertCount(1 + $enabledSkillCount, $ranks->filter('thead th'));
        $this->assertCount(\OpenDominion\Calculators\Dominion\HeroCalculator::MAX_SKILL_RANK, $ranks->filter('tbody tr'));
        $this->assertEquals(\OpenDominion\Calculators\Dominion\HeroCalculator::MAX_SKILL_RANK, (int) $ranks->filter('tbody tr')->last()->attr('data-rank'));

        $levelCount = $heroCalculator->getExperienceLevels()->where('level', '>', 0)->count();

        $verticalLevels = $page->filter('#hero-levels-vertical');
        $this->assertCount(2, $verticalLevels->filter('thead th'));
        $this->assertCount($levelCount, $verticalLevels->filter('tbody tr'));

        $horizontalLevels = $page->filter('#hero-levels-horizontal');
        $this->assertCount(2, $horizontalLevels->filter('tbody tr'));
        foreach ($horizontalLevels->filter('tbody tr') as $row) {
            $this->assertCount($levelCount, (new \Symfony\Component\DomCrawler\Crawler($row))->filter('td'));
        }
    }
}
