<?php

namespace OpenDominion\Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use OpenDominion\Calculators\Dominion\RangeCalculator;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\GameEvent;
use OpenDominion\Models\Realm;
use OpenDominion\Models\Round;
use OpenDominion\Models\RoundLeague;
use OpenDominion\Services\GameEventService;
use OpenDominion\Tests\AbstractTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class TownCrierTest extends AbstractTestCase
{
    protected Round $round;
    protected Realm $realm;
    protected Realm $otherRealm;
    protected Dominion $viewer;
    protected Dominion $human;
    protected Dominion $bot;
    protected GameEventService $service;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-10-25 12:00:00'));
        $this->round = $this->createTownCrierRound();
        $this->round->created_at = now()->subDays(5);
        $this->round->save();
        $this->realm = $this->createRealm($this->round);
        $this->otherRealm = $this->createRealm($this->round);
        $this->viewer = $this->createDominion($this->createUser(), $this->round, null, $this->realm);
        $this->human = $this->createDominion($this->createUser(), $this->round, null, $this->otherRealm);
        $this->bot = $this->createDominion($this->createUser(), $this->round, null, $this->otherRealm, ['user_id' => null]);
        $this->service = $this->app->make(GameEventService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    #[DataProvider('unassignedRealmCases')]
    public function testOnlySelfIsVisibleWithoutAnAssignedNumberedRealm(bool $assignmentComplete, int $realmNumber): void
    {
        $this->round->update(['start_date' => now()->addDay(), 'assignment_complete' => $assignmentComplete]);
        $this->realm->update(['number' => $realmNumber]);
        $this->human->update(['realm_id' => $this->realm->id]);
        $this->selectTownCrierViewer();

        $this->get(route('dominion.town-crier', ['dominion' => $this->viewer->id]))
            ->assertOk()->assertSeeText("{$this->viewer->name} (#{$realmNumber})")->assertSeeText('No recent events.');
        $this->get(route('dominion.town-crier', ['dominion' => $this->human->id]))
            ->assertNotFound()->assertDontSeeText($this->human->name);
    }

    public static function unassignedRealmCases(): array
    {
        return [
            'assignment pending' => [false, 1],
            'shared realm zero after assignment' => [true, 0],
        ];
    }

    public function testOnlyMembersOfTheSameRealmAreVisibleBetweenAssignmentAndRoundStart(): void
    {
        $this->round->update(['start_date' => now()->addDay(), 'assignment_complete' => true]);
        $this->otherRealm->update(['number' => 2]);
        $this->human->update(['realm_id' => $this->realm->id]);
        $this->selectTownCrierViewer();

        $this->get(route('dominion.town-crier', ['dominion' => $this->human->id]))
            ->assertOk()->assertSeeText("{$this->human->name} (#1)")->assertSeeText('No recent events.');
        $this->get(route('dominion.town-crier', ['realmNumber' => 1, 'dominion' => $this->bot->id]))
            ->assertNotFound()->assertDontSeeText($this->bot->name);
        $this->get(route('dominion.town-crier', ['realmNumber' => 2]))
            ->assertOk()->assertSeeText("{$this->otherRealm->name} (#2)");
    }

    public function testRoundStartAllowsOtherRealmsAndKeepsDominionFiltersWithinTheRound(): void
    {
        $this->round->update(['start_date' => now()]);
        $this->otherRealm->update(['number' => 2]);
        $otherRound = $this->createTownCrierRound();
        $outsider = $this->createDominion($this->createUser(), $otherRound, null, $this->createRealm($otherRound));
        $this->selectTownCrierViewer();

        $this->get(route('dominion.town-crier', ['dominion' => $this->human->id]))
            ->assertOk()->assertSeeText("{$this->human->name} (#2)")->assertSeeText('No recent events.');
        $this->get(route('dominion.town-crier', ['dominion' => $outsider->id]))
            ->assertNotFound()->assertDontSeeText($outsider->name);
        $this->get(route('dominion.town-crier', ['dominion' => 2147483647]))
            ->assertNotFound();
    }

    protected function selectTownCrierViewer(): void
    {
        $this->withoutVite();
        $this->actingAs($this->viewer->user);
        $this->selectDominion($this->viewer);
    }

    public function testBotAttackScopesAndClassificationOnlyMatchInvasionsFromBots(): void
    {
        $this->human->update(['abandoned_at' => now()->subDay()]);
        $botAttack = $this->createEvent($this->bot, $this->viewer);
        $humanAttackOnBot = $this->createEvent($this->human, $this->bot);
        $raid = $this->createEvent($this->bot, $this->viewer, 'raid_attacked');
        $wonder = $this->createEvent($this->bot, $this->viewer, 'wonder_attacked');
        $abandonment = $this->createEvent($this->bot, null, 'dominion_abandoned');
        $war = $this->createEvent($this->otherRealm, $this->realm, 'war_declared');
        $missingSource = $this->createEvent($this->human, $this->viewer);
        $missingSource->source_id = 2147483647;
        $missingSource->save();

        $visible = [$humanAttackOnBot, $raid, $wonder, $abandonment, $war, $missingSource];
        $this->assertTrue($botAttack->fresh()->isBotAttack());
        $this->assertTrue($botAttack->fresh(['source'])->isBotAttack());
        foreach ($visible as $event) {
            $this->assertFalse($event->fresh()->isBotAttack());
        }

        $events = GameEvent::query()->where('round_id', $this->round->id);
        $this->assertSame([$botAttack->id], (clone $events)->botAttacks()->pluck('id')->all());
        $this->assertEqualsCanonicalizing(
            array_map(fn (GameEvent $event): string => $event->id, $visible),
            (clone $events)->withoutBotAttacks()->pluck('id')->all()
        );
    }

    public function testBotAttacksAreExcludedBeforePagination(): void
    {
        $humanAttack = $this->createEvent($this->human, $this->bot, 'invasion', now()->subHours(2));
        $raid = $this->createEvent($this->bot, $this->viewer, 'raid_attacked', now()->subHours(2));
        $war = $this->createEvent($this->otherRealm, $this->realm, 'war_declared', now()->subHours(2));
        for ($index = 0; $index < 105; $index++) {
            $this->createEvent($this->bot, $this->viewer);
        }

        $result = $this->service->getTownCrier($this->viewer, null, null, 'all_without_bots');

        $this->assertSame(3, $result['gameEvents']->total());
        $this->assertCount(3, $result['gameEvents']);
        $this->assertSame(1, $result['gameEvents']->lastPage());
        $this->assertEqualsCanonicalizing(
            [$humanAttack->id, $raid->id, $war->id],
            $result['gameEvents']->pluck('id')->all()
        );

        $expanded = $this->service->getTownCrier($this->viewer);

        $this->assertSame(108, $expanded['gameEvents']->total());
        $this->assertCount(100, $expanded['gameEvents']);
        $this->assertSame(2, $expanded['gameEvents']->lastPage());
    }

    public function testRealmAndTypeFiltersExcludeFutureAndOtherRoundEvents(): void
    {
        $humanAttack = $this->createEvent($this->human, $this->viewer);
        $this->createEvent($this->bot, $this->viewer);
        $this->createEvent($this->bot, $this->human);
        $this->createEvent($this->viewer, $this->bot, 'wonder_attacked');
        $this->createEvent($this->bot, $this->viewer, 'invasion', now()->addHour());
        $this->createEvent($this->bot, $this->viewer, 'invasion', null, $this->createTownCrierRound());

        $result = $this->service->getTownCrier($this->viewer, $this->realm, null, 'invasions_without_bots');

        $this->assertSame([$humanAttack->id], $result['gameEvents']->pluck('id')->all());
        $this->assertSame([$this->viewer->id], $result['dominionIds']);
    }

    public function testDominionAndTypeFiltersRestrictResultsWithBothVisibilityChoices(): void
    {
        $humanAttack = $this->createEvent($this->human, $this->viewer);
        $botAttack = $this->createEvent($this->bot, $this->viewer);
        $this->createEvent($this->bot, $this->human);
        $this->createEvent($this->human, $this->bot);
        $this->createEvent($this->bot, $this->viewer, 'raid_attacked');

        $result = $this->service->getTownCrier($this->viewer, $this->realm, $this->viewer, 'invasions_without_bots');

        $this->assertSame([$humanAttack->id], $result['gameEvents']->pluck('id')->all());
        $this->assertSame([$this->viewer->id], $result['dominionIds']);

        $expanded = $this->service->getTownCrier($this->viewer, $this->realm, $this->viewer, 'invasions');

        $this->assertEqualsCanonicalizing([$humanAttack->id, $botAttack->id], $expanded['gameEvents']->pluck('id')->all());
    }

    public function testNonInvasionFiltersReturnOnlyMatchingEvents(): void
    {
        $this->createEvent($this->bot, $this->viewer);
        $wonder = $this->createEvent($this->bot, $this->viewer, 'wonder_attacked');
        $raid = $this->createEvent($this->bot, $this->viewer, 'raid_attacked');
        $war = $this->createEvent($this->otherRealm, $this->realm, 'war_declared');

        foreach (['wonders' => $wonder, 'raids' => $raid, 'wars' => $war] as $type => $event) {
            $result = $this->service->getTownCrier($this->viewer, $this->realm, null, $type);

            $this->assertSame([$event->id], $result['gameEvents']->pluck('id')->all());
        }
    }

    public function testClairvoyanceAndExistingDominionHistoryIncludeBotAttacks(): void
    {
        $humanAttack = $this->createEvent($this->human, $this->viewer);
        $botAttack = $this->createEvent($this->bot, $this->viewer);
        $this->createEvent($this->bot, $this->viewer, 'invasion', now()->addMinute());

        foreach ([
            $this->service->getClairvoyance($this->realm, now()),
            $this->service->getGameEventsForDominion($this->viewer, now()),
        ] as $result) {
            $this->assertEqualsCanonicalizing([$humanAttack->id, $botAttack->id], $result['gameEvents']->pluck('id')->all());
        }
    }

    public function testUnreadCountsUseSharedCursorAndCurrentRound(): void
    {
        $this->viewer->update(['town_crier_last_seen' => now()->subHour()]);
        $this->createEvent($this->human, $this->viewer, 'invasion', now()->subMinutes(30));
        $this->createEvent($this->human, $this->viewer, 'invasion', now()->subMinutes(90));
        $this->createEvent($this->bot, $this->viewer, 'invasion', now()->subMinutes(30));
        $this->createEvent($this->bot, $this->viewer, 'invasion', now()->subMinutes(90));
        $this->createEvent($this->bot, $this->viewer, 'raid_attacked', now()->subMinutes(20));
        $missingSource = $this->createEvent($this->human, $this->viewer);
        $missingSource->source_id = 2147483647;
        $missingSource->save();
        $wrongSourceType = $this->createEvent($this->bot, $this->viewer);
        $wrongSourceType->source_type = Realm::class;
        $wrongSourceType->save();
        $otherRound = $this->createTownCrierRound();
        $this->createEvent($this->human, $this->viewer, 'invasion', null, $otherRound);
        $this->createEvent($this->bot, $this->viewer, 'invasion', null, $otherRound);

        $this->viewer->load('round');
        $connection = $this->viewer->getConnection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();
        try {
            $counts = $this->service->getUnreadCounts($this->viewer);
            $queries = $connection->getQueryLog();
        } finally {
            $connection->disableQueryLog();
        }

        $this->assertSame(['events' => 4, 'botAttacks' => 1], $counts);
        $this->assertCount(1, $queries);
    }

    public function testFirstVisitFallsBackToRoundCreationForBothUnreadCategories(): void
    {
        $this->viewer->update(['town_crier_last_seen' => null, 'settings' => null]);
        $this->assertSame(['events' => 0, 'botAttacks' => 0], $this->service->getUnreadCounts($this->viewer));
        $this->createEvent($this->human, $this->viewer);
        $this->createEvent($this->bot, $this->viewer);
        $this->createEvent($this->human, $this->viewer, 'invasion', $this->round->created_at->copy()->subMinute());
        $this->createEvent($this->bot, $this->viewer, 'invasion', $this->round->created_at->copy()->subMinute());

        $this->assertSame(['events' => 1, 'botAttacks' => 1], $this->service->getUnreadCounts($this->viewer));
    }

    public function testInvasionEventsHighlightBotDominionNamesInMagenta(): void
    {
        $invasionData = ['result' => ['success' => true], 'attacker' => ['landConquered' => ['plain' => 10]]];
        $botAttack = $this->createEvent($this->bot, $this->human, 'invasion', null, null, $invasionData);
        $humanAttackOnBot = $this->createEvent($this->human, $this->bot, 'invasion', null, null, ['result' => ['success' => false]]);
        $viewerAttackOnBot = $this->createEvent($this->viewer, $this->bot, 'invasion', null, null, $invasionData);

        $botAttackHtml = $this->renderGameEvent($botAttack);
        $this->assertNameHasClass($botAttackHtml, $this->bot, 'text-magenta');
        $this->assertNameHasClass($botAttackHtml, $this->human, 'text-light-blue');

        $humanAttackOnBotHtml = $this->renderGameEvent($humanAttackOnBot);
        $this->assertNameHasClass($humanAttackOnBotHtml, $this->bot, 'text-magenta');
        $this->assertNameHasClass($humanAttackOnBotHtml, $this->human, 'text-light-blue');

        $viewerAttackOnBotHtml = $this->renderGameEvent($viewerAttackOnBot);
        $this->assertNameHasClass($viewerAttackOnBotHtml, $this->bot, 'text-magenta');
        $this->assertNameHasClass($viewerAttackOnBotHtml, $this->viewer, 'text-green');
    }

    public function testStorylinesAppearRoundWideOnly(): void
    {
        $storyline = $this->service->createStoryline($this->round, 'The blood rain falls.', now()->subMinute());

        foreach (['all', 'all_without_bots'] as $type) {
            $result = $this->service->getTownCrier($this->viewer, null, null, $type);
            $this->assertContains($storyline->id, $result['gameEvents']->pluck('id')->all());
        }

        foreach (['invasions', 'wars', 'wonders', 'raids'] as $type) {
            $result = $this->service->getTownCrier($this->viewer, null, null, $type);
            $this->assertNotContains($storyline->id, $result['gameEvents']->pluck('id')->all());
        }

        $realmResult = $this->service->getTownCrier($this->viewer, $this->realm);
        $this->assertNotContains($storyline->id, $realmResult['gameEvents']->pluck('id')->all());

        $dominionResult = $this->service->getTownCrier($this->viewer, null, $this->viewer);
        $this->assertNotContains($storyline->id, $dominionResult['gameEvents']->pluck('id')->all());
    }

    public function testScheduledStorylinesStayHiddenAndUnreadFreeUntilTheirTime(): void
    {
        $this->viewer->update(['town_crier_last_seen' => now()->subHour()]);
        $storyline = $this->service->createStoryline($this->round, 'Ullyaoth stirs.', now()->addHours(2));
        $this->viewer->load('round');

        $result = $this->service->getTownCrier($this->viewer);
        $this->assertNotContains($storyline->id, $result['gameEvents']->pluck('id')->all());
        $this->assertSame(['events' => 0, 'botAttacks' => 0], $this->service->getUnreadCounts($this->viewer));

        Carbon::setTestNow(now()->addHours(3));

        $result = $this->service->getTownCrier($this->viewer);
        $this->assertContains($storyline->id, $result['gameEvents']->pluck('id')->all());
        $this->assertSame(['events' => 1, 'botAttacks' => 0], $this->service->getUnreadCounts($this->viewer));
    }

    public function testStorylinesRenderTheirTextAsHtml(): void
    {
        $storyline = $this->service->createStoryline($this->round, "The blood rain falls.\nThe <b>dead</b> rise.", now()->subMinute());

        $html = $this->renderGameEvent($storyline->fresh());

        $this->assertStringContainsString('The blood rain falls.<br />The <b>dead</b> rise.', $html);
        $this->assertStringNotContainsString('<em>', $html);
    }

    public function testInvasionLandCountsShowLandGainedOnHover(): void
    {
        $invasionData = [
            'result' => ['success' => true],
            'attacker' => ['landConquered' => ['plain' => 10], 'landGenerated' => ['plain' => 30], 'landGained' => 40],
        ];
        $events = [
            'text-green' => $this->createEvent($this->viewer, $this->bot, 'invasion', null, null, $invasionData),
            'text-red' => $this->createEvent($this->bot, $this->viewer, 'invasion', null, null, $invasionData),
            'text-orange' => $this->createEvent($this->bot, $this->human, 'invasion', null, null, $invasionData),
        ];

        foreach ($events as $class => $event) {
            $this->assertMatchesRegularExpression(
                '/<span class="' . $class . ' fw-bold" data-bs-toggle="tooltip"[^>]*title="[^"]*\\b40\\b[^"]*">10<\/span>/',
                $this->renderGameEvent($event)
            );
        }
    }

    public function testInvasionLandGainedFallsBackToConqueredAndGeneratedLand(): void
    {
        $event = $this->createEvent($this->bot, $this->human, 'invasion', null, null, [
            'result' => ['success' => true],
            'attacker' => ['landConquered' => ['plain' => 10, 'swamp' => 5], 'landGenerated' => ['plain' => 15]],
        ]);

        $this->assertMatchesRegularExpression(
            '/<span class="text-orange fw-bold"[^>]*title="[^"]*\\b30\\b[^"]*">15<\/span>/',
            $this->renderGameEvent($event)
        );
    }

    protected function renderGameEvent(GameEvent $gameEvent): string
    {
        return view('partials.dominion.game-event', [
            'gameEvent' => $gameEvent,
            'selectedDominion' => $this->viewer,
            'dominionIds' => [$this->viewer->id],
            'rangeCalculator' => $this->app->make(RangeCalculator::class),
        ])->render();
    }

    protected function assertNameHasClass(string $html, Dominion $dominion, string $class): void
    {
        $this->assertMatchesRegularExpression(
            '/<span class="' . preg_quote($class, '/') . '"[^>]*>' . preg_quote(e($dominion->name), '/') . '<\/span>/',
            $html
        );
    }

    public function testRecentAttackTimesIncludeEveryAttackTypeFromDominions(): void
    {
        $raider = $this->createDominion($this->createUser(), $this->round, null, $this->otherRealm);
        $wonderAttacker = $this->createDominion($this->createUser(), $this->round, null, $this->realm);
        $this->createEvent($this->human, $this->viewer, 'invasion', now()->subHours(3));
        $this->createEvent($raider, null, 'raid_attacked', now()->subHours(4));
        $this->createEvent($wonderAttacker, null, 'wonder_attacked', now()->subHours(5));
        $this->createEvent($this->bot, null, 'abandoned', now()->subHour());
        $this->createEvent($this->otherRealm, $this->realm, 'war_declared', now()->subHour());

        $recentAttackTimes = $this->service->getRecentAttackTimes($this->round);

        $this->assertEqualsCanonicalizing(
            [$this->human->id, $raider->id, $wonderAttacker->id],
            array_keys($recentAttackTimes)
        );
        $this->assertTrue($recentAttackTimes[$this->human->id]->equalTo(now()->subHours(3)));
        $this->assertTrue($recentAttackTimes[$raider->id]->equalTo(now()->subHours(4)));
        $this->assertTrue($recentAttackTimes[$wonderAttacker->id]->equalTo(now()->subHours(5)));
    }

    public function testRecentAttackTimesUseTheMostRecentAttackWithinTheWindow(): void
    {
        $this->createEvent($this->human, $this->viewer, 'invasion', now()->subHours(11));
        $this->createEvent($this->human, null, 'raid_attacked', now()->subHours(2));
        $this->createEvent($this->human, $this->bot, 'invasion', now()->subHours(6));
        $this->createEvent($this->bot, $this->viewer, 'invasion', now()->subHours(12));
        $this->createEvent($this->bot, $this->viewer, 'invasion', now()->subHours(20));

        $recentAttackTimes = $this->service->getRecentAttackTimes($this->round);

        $this->assertSame([$this->human->id], array_keys($recentAttackTimes));
        $this->assertTrue($recentAttackTimes[$this->human->id]->equalTo(now()->subHours(2)));
        $this->assertArrayHasKey($this->bot->id, $this->service->getRecentAttackTimes($this->round, 24));
    }

    public function testRecentAttackTimesDropAttacksOnceTwelveTicksHavePassed(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-25 12:30:00'));
        $this->createEvent($this->human, $this->viewer, 'invasion', Carbon::parse('2026-10-25 00:45:00'));
        $this->createEvent($this->bot, $this->viewer, 'invasion', Carbon::parse('2026-10-25 01:15:00'));

        $this->assertSame([$this->bot->id], array_keys($this->service->getRecentAttackTimes($this->round)));

        Carbon::setTestNow(Carbon::parse('2026-10-25 13:00:00'));

        $this->assertSame([], $this->service->getRecentAttackTimes($this->round));
    }

    public function testRecentAttackTimesAreScopedToTheRound(): void
    {
        $otherRound = $this->createTownCrierRound();
        $this->createEvent($this->human, $this->viewer, 'invasion', now()->subHour(), $otherRound);

        $this->assertSame([], $this->service->getRecentAttackTimes($this->round));
        $this->assertSame([$this->human->id], array_keys($this->service->getRecentAttackTimes($otherRound)));
    }

    protected function createTownCrierRound(): Round
    {
        $league = RoundLeague::firstOrCreate(['key' => 'standard'], ['description' => 'Standard']);

        return Round::create([
            'round_league_id' => $league->id,
            'number' => 1,
            'name' => 'Town Crier Testing Round',
            'start_date' => now()->subDays(4),
            'end_date' => now()->addDays(40),
            'pack_size' => 6,
        ]);
    }

    protected function createEvent(Model $source, ?Model $target, string $type = 'invasion', ?Carbon $createdAt = null, ?Round $round = null, array $data = []): GameEvent
    {
        $event = new GameEvent([
            'round_id' => ($round ?? $this->round)->id,
            'type' => $type,
            'data' => $data,
        ]);
        $event->source()->associate($source);
        $event->target()->associate($target);
        $event->created_at = $createdAt ?? now()->subMinute();
        $event->save();

        return $event->refresh();
    }
}
