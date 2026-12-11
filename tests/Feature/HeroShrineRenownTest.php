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
    public static function levelUpRenownByShrines(): array
    {
        return [
            'no shrines' => [0, 1000],
            '2.5% shrines' => [0.025, 2000],
            '5% shrines' => [0.05, 3000],
            'over 5% is capped' => [0.2, 3000],
        ];
    }

    #[DataProvider('levelUpRenownByShrines')]
    public function testLevelUpAddsItsRenownWithTheShrineBonus(float $ratio, int $expected): void
    {
        $hero = $this->gainLevels($this->heroWithShrines($ratio), 1);

        $this->assertEquals($expected, $hero->renown);
        $this->assertEquals($expected, $this->heroCalculator->getAvailableRenown($hero));
    }

    public function testEveryLevelGainedEarnsRenown(): void
    {
        $hero = $this->gainLevels($this->heroWithShrines(0.05, 1), 4);

        $this->assertEquals(1000 + 3 * 3000, $hero->renown, 'Level 1 from the factory, then three levels at 5% shrines');
    }

    public function testExperienceWithoutALevelUpEarnsNothing(): void
    {
        $hero = $this->heroWithShrines(0.05, 1);

        $hero->experience += 100;
        $hero->save();

        $this->assertEquals(1000, $hero->refresh()->renown);
    }

    public function testTheBonusIsFixedWhenTheLevelIsGained(): void
    {
        $hero = $this->gainLevels($this->heroWithShrines(0.05), 1);

        $this->setShrines(0);
        $hero = $this->gainLevels($hero, 2);

        $this->assertEquals(3000 + 1000, $hero->renown, 'Razing shrines keeps the bonus already earned and adds none');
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

        app(TickService::class)->precalculateTick($this->dominion->refresh());
        app(TickService::class)->performTick($this->round);

        $this->assertEquals(2000, $hero->refresh()->renown);
    }

    public function testRestartingTheDominionClearsRenownWithTheHero(): void
    {
        $this->gainLevels($this->heroWithShrines(0.05), 1);

        app(DominionFactory::class)->restart($this->dominion->refresh(), $this->dominion->race, null, null, 'normal');

        $this->assertNull($this->dominion->fresh()->hero);
        $this->assertEquals(0, Hero::query()->where('dominion_id', $this->dominion->id)->count());
    }
}
