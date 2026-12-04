<?php

namespace OpenDominion\Tests\Feature;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use OpenDominion\Calculators\Dominion\HeroCalculator;
use OpenDominion\Calculators\Dominion\LandCalculator;
use OpenDominion\Exceptions\GameException;
use OpenDominion\Factories\DominionFactory;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\Hero;
use OpenDominion\Models\Round;
use OpenDominion\Notifications\WebNotification;
use OpenDominion\Services\Dominion\TickService;
use OpenDominion\Tests\AbstractBrowserKitTestCase;

class HeroRenownTickTest extends AbstractBrowserKitTestCase
{
    use DatabaseTransactions;

    protected Round $round;

    protected Dominion $dominion;

    protected function setUp(): void
    {
        parent::setUp();

        $this->round = $this->createRound('-7 days');
        $this->dominion = $this->createDominionWithLegacyStats($this->createUser(), $this->round);
    }

    /**
     * Builds shrines on this share of the dominion's land and recalculates its next tick.
     */
    protected function withShrines(float $ratio, bool $withHero = true, int $level = 0, array $skills = []): void
    {
        if ($withHero) {
            Hero::factory()->ownedBy($this->dominion)->atLevel($level)->withSkills($skills)->create();
        }

        $totalLand = app(LandCalculator::class)->getTotalLand($this->dominion);
        $this->dominion->building_shrine = (int) ceil($totalLand * $ratio);
        $this->dominion->save();

        app(TickService::class)->precalculateTick($this->dominion->refresh());
    }

    public function testShrinesAccrueRenownOnTheDominion(): void
    {
        $this->withShrines(HeroCalculator::SHRINE_RENOWN_MAX_RATIO);

        app(TickService::class)->performTick($this->round);

        $this->assertEquals(HeroCalculator::SHRINE_RENOWN_PER_HOUR, $this->dominion->fresh()->hero_renown);
    }

    public function testTickLoadsEachHeroOnce(): void
    {
        $heroQueries = 0;
        DB::listen(function (QueryExecuted $query) use (&$heroQueries) {
            if (preg_match('/from [`"]?heroes[`"]?\s/i', $query->sql)) {
                $heroQueries++;
            }
        });

        app(TickService::class)->performTick($this->round);

        $this->assertSame(1, $heroQueries);
    }

    public function testRenownAccrualScalesWithShrines(): void
    {
        $this->withShrines(HeroCalculator::SHRINE_RENOWN_MAX_RATIO / 2);
        $expected = app(HeroCalculator::class)->getShrineRenownPerHour($this->dominion);

        app(TickService::class)->performTick($this->round);

        $this->assertGreaterThan(0, $expected);
        $this->assertLessThan(HeroCalculator::SHRINE_RENOWN_PER_HOUR, $expected);
        $this->assertEqualsWithDelta($expected, $this->dominion->fresh()->hero_renown, 0.0001);
    }

    public function testRenownAccrualIsCapped(): void
    {
        $this->withShrines(0.2);

        app(TickService::class)->performTick($this->round);

        $this->assertEquals(HeroCalculator::SHRINE_RENOWN_PER_HOUR, $this->dominion->fresh()->hero_renown);
    }

    public function testNoRenownWithoutShrines(): void
    {
        $this->withShrines(0);

        app(TickService::class)->performTick($this->round);

        $this->assertEquals(0, $this->dominion->fresh()->hero_renown);
    }

    public function testNoRenownWithoutAHero(): void
    {
        $this->withShrines(HeroCalculator::SHRINE_RENOWN_MAX_RATIO, false);

        app(TickService::class)->performTick($this->round);

        $this->assertEquals(0, $this->dominion->fresh()->hero_renown);
    }

    public function testRenownKeepsAccruingAcrossTicks(): void
    {
        $this->withShrines(HeroCalculator::SHRINE_RENOWN_MAX_RATIO);
        $tickService = app(TickService::class);

        $tickService->performTick($this->round);
        $tickService->performTick($this->round);

        $this->assertEquals(2 * HeroCalculator::SHRINE_RENOWN_PER_HOUR, $this->dominion->fresh()->hero_renown);
    }

    public function testASaveThatSpansATickCannotOverwriteTheAccrual(): void
    {
        $this->withShrines(HeroCalculator::SHRINE_RENOWN_MAX_RATIO);
        $stale = Dominion::findOrFail($this->dominion->id);

        app(TickService::class)->performTick($this->round);

        $stale->resource_platinum += 100;
        try {
            $stale->save();
            $this->fail('A save loaded before the tick should be rejected');
        } catch (GameException) {
            $this->assertEquals(HeroCalculator::SHRINE_RENOWN_PER_HOUR, $this->dominion->fresh()->hero_renown);
        }
    }

    public function testActionSavesAddToTheAccrualRatherThanReplaceIt(): void
    {
        $this->withShrines(HeroCalculator::SHRINE_RENOWN_MAX_RATIO);
        app(TickService::class)->performTick($this->round);
        $loaded = Dominion::findOrFail($this->dominion->id);

        Dominion::query()->whereKey($this->dominion->id)->increment('hero_renown', 5);
        $loaded->resource_platinum += 100;
        $loaded->save();

        $this->assertEquals(HeroCalculator::SHRINE_RENOWN_PER_HOUR + 5, $this->dominion->fresh()->hero_renown);
    }

    public function testProtectionTicksAccrueRenownAndCanBeReverted(): void
    {
        $this->withShrines(HeroCalculator::SHRINE_RENOWN_MAX_RATIO);
        $tickService = app(TickService::class);

        $tickService->performTick($this->round, $this->dominion);
        $this->assertEquals(HeroCalculator::SHRINE_RENOWN_PER_HOUR, $this->dominion->refresh()->hero_renown);

        $tickService->revertTick($this->dominion);
        $this->assertEquals(0, $this->dominion->fresh()->hero_renown);
    }

    public function testNotifiesWhenARankUpBecomesAffordable(): void
    {
        $this->withShrines(HeroCalculator::SHRINE_RENOWN_MAX_RATIO, true, 1, ['alchemist' => 1]);
        $this->dominion->hero_renown = HeroCalculator::RENOWN_PER_RANK - 1;
        $this->dominion->save();

        app(TickService::class)->performTick($this->round);

        Notification::assertSentTo($this->dominion, WebNotification::class, function (WebNotification $notification) {
            return $notification->toArray($this->dominion)['type'] === 'hero_renown';
        });
    }

    public function testDoesNotNotifyAgainOnceAlreadyAffordable(): void
    {
        $this->withShrines(HeroCalculator::SHRINE_RENOWN_MAX_RATIO, true, 1, ['alchemist' => 1]);
        $this->dominion->hero_renown = HeroCalculator::RENOWN_PER_RANK + 100;
        $this->dominion->save();

        app(TickService::class)->performTick($this->round);

        Notification::assertNotSentTo($this->dominion, WebNotification::class, function (WebNotification $notification) {
            return $notification->toArray($this->dominion)['type'] === 'hero_renown';
        });
    }

    public function testDoesNotNotifyWhenNoSkillCanBeRanked(): void
    {
        $this->withShrines(HeroCalculator::SHRINE_RENOWN_MAX_RATIO);
        $this->dominion->hero_renown = HeroCalculator::RENOWN_PER_RANK - 1;
        $this->dominion->save();

        app(TickService::class)->performTick($this->round);

        $this->assertGreaterThanOrEqual(HeroCalculator::RENOWN_PER_RANK, $this->dominion->fresh()->hero_renown);
        Notification::assertNotSentTo($this->dominion, WebNotification::class, function (WebNotification $notification) {
            return $notification->toArray($this->dominion)['type'] === 'hero_renown';
        });
    }

    public function testRestartingTheDominionClearsRenownWithTheHero(): void
    {
        $this->withShrines(HeroCalculator::SHRINE_RENOWN_MAX_RATIO);
        $this->dominion->hero_renown = 500;
        $this->dominion->save();

        app(DominionFactory::class)->restart($this->dominion->refresh(), $this->dominion->race, null, null, 'normal');

        $dominion = $this->dominion->fresh();
        $this->assertNull($dominion->hero);
        $this->assertEquals(0, $dominion->hero_renown);
    }
}
