<?php

namespace OpenDominion\Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use OpenDominion\Calculators\Dominion\HeroCalculator;
use OpenDominion\Calculators\Dominion\LandCalculator;
use OpenDominion\Factories\DominionFactory;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\Hero;
use OpenDominion\Models\Round;
use OpenDominion\Notifications\WebNotification;
use OpenDominion\Services\Dominion\TickService;
use OpenDominion\Tests\AbstractBrowserKitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class HeroShrineRenownTest extends AbstractBrowserKitTestCase
{
    use DatabaseTransactions;

    protected Round $round;

    protected Dominion $dominion;

    protected HeroCalculator $heroCalculator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->round = $this->createRound('-7 days');
        $this->dominion = $this->createDominionWithLegacyStats($this->createUser(), $this->round);
        $this->heroCalculator = app(HeroCalculator::class);
    }

    /**
     * Sets shrines to exactly this share of 1,000 acres and gives the dominion a hero at the level.
     */
    protected function heroWithShrines(float $ratio, int $level = 0): Hero
    {
        $this->setShrines($ratio);

        return Hero::factory()->ownedBy($this->dominion)->atLevel($level)->create()->refresh();
    }

    protected function setShrines(float $ratio): void
    {
        $this->dominion->land_plain = 0;
        $this->dominion->land_plain = 1000 - app(LandCalculator::class)->getTotalLand($this->dominion);
        $this->dominion->building_shrine = (int) round(1000 * $ratio);
        $this->dominion->save();
    }

    protected function gainLevels(Hero $hero, int $level): Hero
    {
        $hero->setRelation('dominion', $this->dominion);
        $hero->experience = $this->heroCalculator->getExperienceLevels()->firstWhere('level', $level)['xp'];
        $hero->save();

        return $hero->refresh();
    }

    /**
     * @return array<string, array{float, int}>
     */
    public static function shrineBonuses(): array
    {
        return [
            'no shrines' => [0, 0],
            '2.5% shrines' => [0.025, 1000],
            '5% shrines' => [0.05, 2000],
            'over 5% is capped' => [0.2, 2000],
        ];
    }

    #[DataProvider('shrineBonuses')]
    public function testLevelUpStoresTheShrineBonus(float $ratio, int $expected): void
    {
        $hero = $this->gainLevels($this->heroWithShrines($ratio), 1);

        $this->assertEquals($expected, $hero->shrine_renown);
        $this->assertEquals(HeroCalculator::RENOWN_PER_LEVEL + $expected, $this->heroCalculator->getAvailableRenown($hero));
    }

    public function testEveryLevelGainedEarnsTheBonus(): void
    {
        $hero = $this->gainLevels($this->heroWithShrines(0.05, 1), 4);

        $this->assertEquals(3 * 2000, $hero->shrine_renown);
    }

    public function testExperienceWithoutALevelUpEarnsNothing(): void
    {
        $hero = $this->heroWithShrines(0.05, 1);

        $hero->experience += 100;
        $hero->save();

        $this->assertEquals(0, $hero->refresh()->shrine_renown);
    }

    public function testTheBonusIsFixedWhenTheLevelIsGained(): void
    {
        $hero = $this->gainLevels($this->heroWithShrines(0.05), 1);

        $this->setShrines(0);
        $hero = $this->gainLevels($hero, 2);

        $this->assertEquals(2000, $hero->shrine_renown, 'Razing shrines keeps the bonus already earned and adds none');
    }

    public function testLevelUpNotificationIncludesTheShrineBonus(): void
    {
        $this->gainLevels($this->heroWithShrines(0.05), 1);

        Notification::assertSentTo($this->dominion, WebNotification::class, function (WebNotification $notification) {
            $data = $notification->toArray($this->dominion)['data'];

            return $data['level'] == 1 && $data['renown'] == 3000;
        });
    }

    public function testTicksDoNotAddRenown(): void
    {
        $hero = $this->heroWithShrines(0.05, 2);
        $before = $this->heroCalculator->getAvailableRenown($hero);

        app(TickService::class)->precalculateTick($this->dominion->refresh());
        app(TickService::class)->performTick($this->round);

        $hero->refresh();
        $this->assertEquals(0, $hero->shrine_renown);
        $this->assertEquals($before, $this->heroCalculator->getAvailableRenown($hero));
    }

    public function testRestartingTheDominionClearsShrineRenownWithTheHero(): void
    {
        $this->gainLevels($this->heroWithShrines(0.05), 1);

        app(DominionFactory::class)->restart($this->dominion->refresh(), $this->dominion->race, null, null, 'normal');

        $this->assertNull($this->dominion->fresh()->hero);
        $this->assertEquals(0, Hero::query()->where('dominion_id', $this->dominion->id)->sum('shrine_renown'));
    }
}
