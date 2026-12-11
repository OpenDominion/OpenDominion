<?php

namespace OpenDominion\Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use OpenDominion\Calculators\Dominion\HeroCalculator;
use OpenDominion\Helpers\HeroHelper;
use OpenDominion\Mappers\Dominion\InfoMapper;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\Hero;
use OpenDominion\Models\HeroHeroUpgrade;
use OpenDominion\Models\HeroUpgrade;
use OpenDominion\Models\Race;
use OpenDominion\Models\Round;
use OpenDominion\Services\Dominion\Actions\ExploreActionService;
use OpenDominion\Tests\AbstractTestCase;

class HeroClassesTest extends AbstractTestCase
{
    use DatabaseTransactions;

    protected Round $round;

    protected Dominion $dominion;

    protected function setUp(): void
    {
        parent::setUp();

        $user = $this->createAndImpersonateUser();
        $this->round = $this->createRound('-7 days');
        $this->dominion = $this->createDominionWithLegacyStats($user, $this->round, Race::where('name', 'Human')->firstOrFail());
        $this->dominion->protection_ticks_remaining = 0;
        $this->dominion->resource_platinum = 1000000;
        $this->dominion->military_draftees = 10000;
        $this->dominion->military_unit2 = 10000;
        $this->dominion->morale = 100;
        $this->dominion->save();
    }

    protected function giveHero(string $class, int $level = 0): Hero
    {
        $hero = Hero::factory()->ownedBy($this->dominion)->ofClass($class)->atLevel($level)->create();
        $this->dominion->load('hero');

        return $hero;
    }

    /**
     * @return array<string, array{string, float}>
     */
    public static function explorationExperience(): array
    {
        return [
            'vanguard' => ['vanguard', 1.6],
            'scion' => ['scion', 1.6],
            'shadow' => ['shadow', 0.8],
            'champion' => ['champion', 0.8],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('explorationExperience')]
    public function testExplorationExperienceDependsOnTheClass(string $class, float $perAcre): void
    {
        $hero = $this->giveHero($class);
        $multiplier = app(HeroCalculator::class)->getExperienceMultiplier($this->dominion);

        app(ExploreActionService::class)->explore($this->dominion, ['land_plain' => 10]);

        $this->assertEqualsWithDelta(10 * $perAcre * $multiplier, $hero->refresh()->experience, 0.0001);
    }

    public function testCreatingAHeroThroughTheRoute(): void
    {
        $this->selectDominion($this->dominion);

        $this->post(route('dominion.heroes.create'), ['name' => 'Ironside', 'class' => 'vanguard'])
            ->assertRedirect(route('dominion.heroes'));

        $this->assertEquals('vanguard', $this->dominion->refresh()->hero->class);
    }

    public function testHeroCreationPageListsSkillBonusesOutsideTheForm(): void
    {
        $this->selectDominion($this->dominion);

        $page = new \Symfony\Component\DomCrawler\Crawler($this->get(route('dominion.heroes'))->assertOk()->getContent());
        $createForm = $page->filter('form[action="' . route('dominion.heroes.create') . '"]');

        $this->assertCount(1, $createForm);
        $this->assertCount(0, $createForm->filter('#hero-skill-bonuses'));
        $this->assertCount(HeroCalculator::MAX_SKILL_RANK, $page->filter('#hero-skill-bonuses tbody tr'));
        $this->assertCount(1 + count(app(HeroHelper::class)->getEnabledSkills()), $page->filter('#hero-skill-bonuses thead th'));
    }

    public function testChangingClassThroughTheRoute(): void
    {
        $this->giveHero('vanguard', 6);
        $this->selectDominion($this->dominion);

        $this->post(route('dominion.heroes.class'), ['class' => 'shadow'])
            ->assertRedirect(route('dominion.heroes'));

        $hero = $this->dominion->refresh()->hero;
        $this->assertEquals('shadow', $hero->class);
        $this->assertEquals(6, app(HeroCalculator::class)->getHeroLevel($hero));
        $this->assertEquals(4500, $hero->renown, 'A quarter of its 6,000 Renown is lost');
    }

    public function testHeroesPageOffersTheClassChangeOnce(): void
    {
        $this->giveHero('vanguard', 6);
        $this->selectDominion($this->dominion);

        $this->get(route('dominion.heroes'))->assertOk()->assertSee(route('dominion.heroes.class'), false);

        $this->post(route('dominion.heroes.class'), ['class' => 'shadow']);

        $this->get(route('dominion.heroes'))->assertOk()->assertDontSee(route('dominion.heroes.class'), false);
    }

    public function testInvadePageIsBlockedForScions(): void
    {
        $this->giveScion();
        $this->selectDominion($this->dominion);

        $this->get(route('dominion.invade'))
            ->assertOk()
            ->assertSee('id="invade-blocked"', false)
            ->assertDontSee('id="invade_form"', false);
    }

    public function testInvadePageIsOpenForOtherClasses(): void
    {
        $this->giveHero('vanguard');
        $this->selectDominion($this->dominion);

        $this->get(route('dominion.invade'))
            ->assertOk()
            ->assertDontSee('id="invade-blocked"', false)
            ->assertSee('id="invade_form"', false);
    }

    public function testDisclosureMapsClassSkillsAndRenown(): void
    {
        $hero = $this->giveHero('shadow', 6);
        $hero->update(['skills' => ['infiltrator' => 5, 'farmer' => 1]]);
        $this->dominion->load('hero');

        $data = app(InfoMapper::class)->mapHeroes($this->dominion)[0];

        $this->assertEquals('shadow', $data['class']);
        $this->assertEquals(6, $data['level']);
        $this->assertEquals(0, $data['renown'], '6,000 from levels, all spent');
        $this->assertEquals(['infiltrator', 'farmer'], array_column($data['skills'], 'key'), 'Highest rank first');
        $this->assertEquals([5, 1], array_column($data['skills'], 'rank'));
        $this->assertArrayNotHasKey('inactive_classes', $data);
    }

    public function testDisclosureRendersBothSnapshotShapes(): void
    {
        $this->giveScion();
        $this->dominion->hero->update(['skills' => ['infiltrator' => 5]]);
        $this->dominion->load('hero');
        $current = app(InfoMapper::class)->mapHeroes($this->dominion)[0];

        $html = $this->renderDisclosure($current);
        $this->assertStringContainsString('data-hero-shape="classes"', $html);
        $this->assertStringContainsString('data-hero-cannot-invade', $html);
        $this->assertStringContainsString('data-skill="infiltrator"', $html);

        $legacy = [
            'name' => 'Old Hero',
            'class' => 'scholar',
            'level' => 9,
            'experience' => 5000,
            'next_level_xp' => 6000,
            'bonus' => 1.35,
            'upgrades' => [],
            'inactive_classes' => [['key' => 'alchemist', 'level' => 4, 'experience' => 1750, 'bonus' => 0.6]],
        ];
        $html = $this->renderDisclosure($legacy);
        $this->assertStringContainsString('data-hero-shape="legacy"', $html);
        $this->assertStringNotContainsString('data-hero-cannot-invade', $html);
    }

    public function testDisclosureShowsWholeSkillPoints(): void
    {
        $this->giveHero('shadow', 6);
        $this->dominion->load('hero');
        $hero = app(InfoMapper::class)->mapHeroes($this->dominion)[0];
        $hero['renown'] = 2700;

        $cell = (new \Symfony\Component\DomCrawler\Crawler($this->renderDisclosure($hero)))->filter('[data-hero-skill-points]');

        $this->assertCount(1, $cell);
        $this->assertEquals('2', trim($cell->text()));
    }

    protected function giveScion(): void
    {
        $hero = $this->giveHero('scion');
        HeroHeroUpgrade::create([
            'hero_id' => $hero->id,
            'hero_upgrade_id' => HeroUpgrade::where('key', 'disarmament')->firstOrFail()->id,
        ]);
        $this->dominion->load('hero');
    }

    protected function renderDisclosure(array $hero): string
    {
        return view('partials.dominion.op-center.hero-disclosure', [
            'hero' => $hero,
            'heroHelper' => app(HeroHelper::class),
        ])->render();
    }
}
