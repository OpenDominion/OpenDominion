<?php

namespace OpenDominion\Tests\Feature\Http\Dominion;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use OpenDominion\Calculators\Dominion\HeroCalculator;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\Hero;
use OpenDominion\Models\HeroHeroUpgrade;
use OpenDominion\Models\HeroUpgrade;
use OpenDominion\Models\Race;
use OpenDominion\Models\User;
use OpenDominion\Services\Dominion\Actions\HeroActionService;
use OpenDominion\Tests\AbstractTestCase;
use OpenDominion\Tests\Traits\EnablesFullHeroProgression;
use Symfony\Component\DomCrawler\Crawler;

class HeroClassPageTest extends AbstractTestCase
{
    use DatabaseTransactions;
    use EnablesFullHeroProgression;

    protected User $user;

    protected Dominion $dominion;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enableFullHeroProgression();

        $this->user = $this->createAndImpersonateUser();
        $this->dominion = $this->createDominionWithLegacyStats($this->user, $this->createRound('-7 days'), Race::where('name', 'Human')->firstOrFail());
        $this->selectDominion($this->dominion);
    }

    /**
     * @param array<string, int> $skills
     * @param string[] $upgradeKeys
     */
    protected function giveHero(string $class, int $level, array $skills = [], array $upgradeKeys = []): Hero
    {
        $hero = Hero::factory()->ownedBy($this->dominion)->ofClass($class)->atLevel($level)->withSkills($skills)->create();
        foreach ($upgradeKeys as $key) {
            HeroHeroUpgrade::create(['hero_id' => $hero->id, 'hero_upgrade_id' => HeroUpgrade::where('key', $key)->firstOrFail()->id]);
        }
        $this->dominion->load('hero');

        return $hero;
    }

    protected function page(?string $class = null): Crawler
    {
        $response = $this->get(route('dominion.heroes.class', $class ? ['class' => $class] : []))->assertOk();

        return new Crawler($response->getContent());
    }

    protected function preview(Crawler $page, string $class): Crawler
    {
        return $page->filter(sprintf('[data-class-preview="%s"]', $class));
    }

    protected function previewStat(Crawler $preview, string $stat): string
    {
        return trim($preview->filter(sprintf('[data-preview-stat="%s"] .hero-stat-value', $stat))->text());
    }

    public function testWithoutAHeroThePageRedirectsToHeroes(): void
    {
        $this->get(route('dominion.heroes.class'))->assertRedirect(route('dominion.heroes'));
    }

    public function testOffersEachAvailableClassWithItsOwnPreview(): void
    {
        $this->giveHero('vanguard', 4);

        $page = $this->page();

        $this->assertEquals(['shadow', 'champion'], $page->filter('#hero-class-select option')->each(fn (Crawler $option) => $option->attr('value')));
        $this->assertCount(2, $page->filter('[data-class-preview]'));
        $this->assertFalse(str_contains($this->preview($page, 'shadow')->attr('class'), 'd-none'));
        $this->assertCount(1, $page->filter('form#hero-class-form[method="post"]'));
    }

    public function testTheQueryStringPicksThePreviewShownFirst(): void
    {
        $this->giveHero('vanguard', 4);
        $this->dominion->stat_total_land_conquered = 500;
        $this->dominion->save();

        $page = $this->page('scion');

        $this->assertEquals('scion', $page->filter('#hero-class-select option[selected]')->attr('value'));
        $this->assertFalse(str_contains($this->preview($page, 'scion')->attr('class'), 'd-none'));
        $this->assertTrue(str_contains($this->preview($page, 'shadow')->attr('class'), 'd-none'));
    }

    public function testPreviewKeepsTheLevelAndUpgradesAndShowsRefundsAndTheLoss(): void
    {
        $this->giveHero('shadow', 8, ['alchemist' => 5, 'farmer' => 3], ['illusion', 'divination', 'evocation']);

        $preview = $this->preview($this->page(), 'vanguard');

        $this->assertEquals('8', $this->previewStat($preview, 'level'));
        $this->assertEquals('8', $this->previewStat($preview, 'max-rank'));
        $this->assertEquals('6', $this->previewStat($preview, 'skill-points'), '8 points refunded, then 25% lost');
        $this->assertEquals(['alchemist', 'farmer'], $preview->filter('[data-preview-refunds] tr[data-skill]')->each(fn (Crawler $row) => $row->attr('data-skill')));
        $this->assertEquals(2, $preview->filter('[data-preview-lost-skill-points]')->attr('data-preview-lost-skill-points'));
        $this->assertEquals(3, $preview->filter('[data-preview-kept-upgrades]')->attr('data-preview-kept-upgrades'));
        $this->assertCount(0, $preview->filter('[data-preview-cannot-invade]'));
    }

    public function testPreviewShowsTheLossEvenWithNoRanksToRefund(): void
    {
        $this->giveHero('shadow', 4);

        $preview = $this->preview($this->page(), 'vanguard');

        $this->assertCount(0, $preview->filter('[data-preview-refunds]'));
        $this->assertEquals(1, $preview->filter('[data-preview-lost-skill-points]')->attr('data-preview-lost-skill-points'));
    }

    public function testPreviewListsSignaturesTheRefundedRanksLose(): void
    {
        $hero = $this->giveHero('vanguard', 6, ['farmer' => 5]);
        $hero->loadout = ['technique' => 'hardiness'];
        $hero->save();

        $preview = $this->preview($this->page(), 'shadow');

        $this->assertEquals(['hardiness'], $preview->filter('[data-preview-unequipped] li')->each(fn (Crawler $item) => $item->attr('data-option')));
    }

    public function testScionPreviewWarnsThatItCannotInvadeAndGrantsDisarmament(): void
    {
        $this->giveHero('vanguard', 4);
        $this->dominion->stat_total_land_conquered = 500;
        $this->dominion->save();

        $preview = $this->preview($this->page('scion'), 'scion');

        $this->assertCount(1, $preview->filter('[data-preview-cannot-invade]'));
        $this->assertCount(1, $preview->filter('[data-preview-granted] .hero-tile'));
    }

    public function testOnlyTheScionPreviewOffersRevisedStrategy(): void
    {
        $this->giveHero('vanguard', 4);
        $this->dominion->stat_total_land_conquered = 500;
        $this->dominion->save();

        $page = $this->page('scion');
        $option = $this->preview($page, 'scion')->filter('[data-optional-upgrade="revised_strategy"]');

        $this->assertCount(1, $option);
        $this->assertEquals('upgrades[scion][]', $option->filter('input[type="checkbox"]')->attr('name'));
        $this->assertEquals('hero-class-form', $option->filter('input[type="checkbox"]')->attr('form'));
        $this->assertCount(1, $option->filter('[data-tech-refund]'));
        $this->assertCount(0, $this->preview($page, 'shadow')->filter('[data-preview-optional]'));
        $this->assertCount(0, $page->filter('[data-optional-upgrade="martyrdom"]'), 'Martyrdom is disabled');
    }

    public function testCheckingRevisedStrategyTakesItWithTheChange(): void
    {
        $hero = $this->giveHero('vanguard', 4);
        $this->dominion->stat_total_land_conquered = 500;
        $this->dominion->save();

        $this->post(route('dominion.heroes.class'), [
            'class' => 'scion',
            'upgrades' => ['scion' => ['revised_strategy'], 'shadow' => ['ignored']],
        ])->assertRedirect(route('dominion.heroes'));

        $this->assertEqualsCanonicalizing(['disarmament', 'revised_strategy'], $hero->refresh()->upgrades->pluck('key')->all());
        $heroesPage = new Crawler($this->get(route('dominion.heroes'))->assertOk()->getContent());
        $this->assertCount(1, $heroesPage->filter('.hero-tile[data-upgrade="revised_strategy"]'), 'Shown with the directives');
    }

    public function testLeavingRevisedStrategyUncheckedSkipsIt(): void
    {
        $hero = $this->giveHero('vanguard', 4);
        $this->dominion->stat_total_land_conquered = 500;
        $this->dominion->save();

        $this->post(route('dominion.heroes.class'), ['class' => 'scion'])->assertRedirect(route('dominion.heroes'));

        $this->assertEquals(['disarmament'], $hero->refresh()->upgrades->pluck('key')->all());
    }

    public function testScionIsListedWithItsProgressUntilTheRequirementIsMet(): void
    {
        $this->giveHero('vanguard', 4);
        $this->dominion->stat_total_land_conquered = 120;
        $this->dominion->save();

        $page = $this->page();

        $this->assertCount(0, $this->preview($page, 'scion'));
        $this->assertEquals('blocked', $page->filter('#hero-class-statuses tr[data-class="scion"]')->attr('data-class-status'));
        $this->assertEquals('current', $page->filter('#hero-class-statuses tr[data-class="vanguard"]')->attr('data-class-status'));
        $this->assertEquals('available', $page->filter('#hero-class-statuses tr[data-class="shadow"]')->attr('data-class-status'));
    }

    public function testBeforeTheRoundStartsTheChangeCostsNothing(): void
    {
        $dominion = $this->createDominionWithLegacyStats($this->user, $this->createRound('+1 day', '+48 days'), Race::where('name', 'Human')->firstOrFail());
        Hero::factory()->ownedBy($dominion)->ofClass('vanguard')->atLevel(2)->create();
        $this->selectDominion($dominion);

        $preview = $this->preview($this->page(), 'shadow');

        $this->assertEquals('2', $this->previewStat($preview, 'level'));
        $this->assertCount(0, $preview->filter('[data-preview-refunds]'));
    }

    public function testOnceUsedThePageOffersNoForm(): void
    {
        $this->giveHero('vanguard', 6);
        $this->post(route('dominion.heroes.class'), ['class' => 'shadow'])->assertRedirect(route('dominion.heroes'));

        $page = $this->page();

        $this->assertCount(1, $page->filter('[data-class-change-unavailable]'));
        $this->assertCount(0, $page->filter('#hero-class-form'));
    }

    public function testAFailedChangeReturnsToThePage(): void
    {
        $this->giveHero('vanguard', 4);

        $this->from(route('dominion.heroes.class'))
            ->post(route('dominion.heroes.class'), ['class' => 'scion'])
            ->assertRedirect(route('dominion.heroes.class'))
            ->assertSessionHasErrors();

        $this->assertEquals('vanguard', $this->dominion->hero->refresh()->class);
    }

    public function testThePreviewMatchesWhatTheChangeDoes(): void
    {
        $hero = $this->giveHero('shadow', 9, ['alchemist' => 6, 'farmer' => 2], ['illusion', 'divination', 'evocation']);
        $hero->loadout = ['gear' => ['greatsword']];
        $hero->renown = 9000 + 750;
        $hero->save();
        $this->dominion->stat_total_land_conquered = 600;
        $this->dominion->save();

        $heroCalculator = app(HeroCalculator::class);
        $hero->refresh()->setRelation('dominion', $this->dominion->refresh());
        $preview = $heroCalculator->getClassChangePreview($hero, 'scion');

        app(HeroActionService::class)->changeClass($this->dominion->refresh(), 'scion');

        $after = $hero->refresh();
        $after->setRelation('dominion', $this->dominion->refresh());
        $this->assertEquals($preview['level'], $heroCalculator->getHeroLevel($after));
        $this->assertEquals($preview['experience'], $after->experience);
        $this->assertEquals($preview['availableRenown'], $heroCalculator->getAvailableRenown($after));
        $this->assertEquals($preview['maxSkillRank'], $heroCalculator->getMaxSkillRank($after));
        $this->assertEqualsCanonicalizing(
            $preview['keptUpgrades']->concat($preview['grantedUpgrades'])->pluck('key')->all(),
            $after->upgrades->pluck('key')->all()
        );
        $equipped = collect($heroCalculator->getLoadout($after))->flatten()->pluck('key')->all();
        foreach ($preview['unequippedLoadout'] as $option) {
            $this->assertNotContains($option->key, $equipped);
        }
    }
}
