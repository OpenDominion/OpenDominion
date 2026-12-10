<?php

namespace OpenDominion\Tests\Feature\Http\Dominion;

use Illuminate\Support\Carbon;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\GameEvent;
use OpenDominion\Models\Round;
use OpenDominion\Tests\AbstractTestCase;

class SearchPageTest extends AbstractTestCase
{
    protected Round $round;
    protected Dominion $viewer;
    protected Dominion $attacker;
    protected Dominion $bystander;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-10-25 12:30:00'));
        $this->round = $this->createRound('-7 days');
        $this->viewer = $this->createDominion($this->createAndImpersonateUser(), $this->round, null, null, ['protection_finished' => true]);
        $this->attacker = $this->createDominion($this->createUser(), $this->round, null, null, ['protection_finished' => true]);
        $this->bystander = $this->createDominion($this->createUser(), $this->round, null, null, ['protection_finished' => true]);
        $this->selectDominion($this->viewer->fresh());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function testRecentAttackersAreMarkedWithTheirLatestAttackTime(): void
    {
        $this->createAttack($this->attacker, now()->subHours(8));
        $this->createAttack($this->attacker, now()->subHours(3));
        $this->createAttack($this->bystander, now()->subHours(13));

        $response = $this->get(route('dominion.search'));
        $response->assertOk();
        $cells = $this->recentAttackCells($response->getContent());

        $this->assertSame((string) now()->subHours(3)->timestamp, $cells[$this->attacker->id]['order']);
        $this->assertTrue($cells[$this->attacker->id]['hasIcon']);
        $this->assertTrue($cells[$this->attacker->id]['out']);
        $this->assertSame('0', $cells[$this->bystander->id]['order']);
        $this->assertFalse($cells[$this->bystander->id]['hasIcon']);
        $this->assertFalse($cells[$this->bystander->id]['out']);
        $this->assertSame('0', $cells[$this->viewer->id]['order']);
        $this->assertFalse($cells[$this->viewer->id]['hasIcon']);
        $this->assertFalse($cells[$this->viewer->id]['out']);
    }

    public function testMarkedAndOwnRealmFlags(): void
    {
        $realmmate = $this->createDominion($this->createUser(), $this->round, null, $this->viewer->realm, ['protection_finished' => true]);
        $otherRealm = $this->createRealm($this->round);
        $markedTarget = $this->createDominion($this->createUser(), $this->round, null, $otherRealm, ['protection_finished' => true]);
        $unmarkedTarget = $this->createDominion($this->createUser(), $this->round, null, $otherRealm, ['protection_finished' => true]);

        $realm = $this->viewer->realm;
        $realm->settings = array_merge($realm->settings ?? [], ['observeDominionIds' => [$markedTarget->id]]);
        $realm->save();

        $response = $this->get(route('dominion.search'));
        $response->assertOk();
        $rows = $this->markedAndOwnRealmFlags($response->getContent());

        $this->assertSame(['marked' => true, 'hasIcon' => true, 'ownRealm' => false], $rows[$markedTarget->id]);
        $this->assertSame(['marked' => false, 'hasIcon' => false, 'ownRealm' => false], $rows[$unmarkedTarget->id]);
        $this->assertSame(['marked' => false, 'hasIcon' => false, 'ownRealm' => true], $rows[$realmmate->id]);
        $this->assertTrue($rows[$this->viewer->id]['ownRealm']);
    }

    public function testMonarchCanToggleObservationOfOtherRealmsOnly(): void
    {
        $realmmate = $this->createDominion($this->createUser(), $this->round, null, $this->viewer->realm, ['protection_finished' => true]);
        $otherRealm = $this->createRealm($this->round);
        $markedTarget = $this->createDominion($this->createUser(), $this->round, null, $otherRealm, ['protection_finished' => true]);
        $unmarkedTarget = $this->createDominion($this->createUser(), $this->round, null, $otherRealm, ['protection_finished' => true]);

        $realm = $this->viewer->realm;
        $realm->settings = array_merge($realm->settings ?? [], ['observeDominionIds' => [$markedTarget->id]]);
        $realm->monarch_dominion_id = $this->viewer->id;
        $realm->save();

        $html = $this->get(route('dominion.search'))->assertOk()->getContent();
        $toggleUrl = fn (Dominion $target): string => route('dominion.bounty-board.observe', $target->id);

        $this->assertStringContainsString($toggleUrl($markedTarget), $html);
        $this->assertStringContainsString($toggleUrl($unmarkedTarget), $html);
        $this->assertStringNotContainsString($toggleUrl($realmmate), $html);
        $this->assertStringNotContainsString($toggleUrl($this->viewer), $html);
    }

    public function testNonMonarchCannotToggleObservation(): void
    {
        $otherRealm = $this->createRealm($this->round);
        $target = $this->createDominion($this->createUser(), $this->round, null, $otherRealm, ['protection_finished' => true]);

        $html = $this->get(route('dominion.search'))->assertOk()->getContent();

        $this->assertStringNotContainsString(route('dominion.bounty-board.observe', $target->id), $html);
    }

    public function testTogglingObservationReturnsToTheSearchPage(): void
    {
        $otherRealm = $this->createRealm($this->round);
        $target = $this->createDominion($this->createUser(), $this->round, null, $otherRealm, ['protection_finished' => true]);

        $this->viewer->update(['protection_ticks_remaining' => 0]);
        $realm = $this->viewer->realm;
        $realm->monarch_dominion_id = $this->viewer->id;
        $realm->save();

        $this->from(route('dominion.search'))
            ->get(route('dominion.bounty-board.observe', $target->id))
            ->assertRedirect(route('dominion.search'));

        $this->assertSame([$target->id], $realm->fresh()->getSetting('observeDominionIds'));
    }

    protected function createAttack(Dominion $source, Carbon $createdAt): GameEvent
    {
        $event = new GameEvent([
            'round_id' => $this->round->id,
            'type' => 'invasion',
            'data' => [],
        ]);
        $event->source()->associate($source);
        $event->target()->associate($this->viewer);
        $event->created_at = $createdAt;
        $event->save();

        return $event;
    }

    /**
     * @return array<int, array{order: string, out: bool, hasIcon: bool}> Recent attack cell per dominion id
     */
    protected function recentAttackCells(string $html): array
    {
        preg_match_all(
            '/op-center\/(\d+)".*?<td class="text-center recent-attack" data-order="(\d+)" data-search="(true|false)">(.*?)<\/td>/s',
            $html,
            $matches,
            PREG_SET_ORDER
        );

        $cells = [];
        foreach ($matches as [, $dominionId, $order, $out, $contents]) {
            $cells[(int) $dominionId] = [
                'order' => $order,
                'out' => $out === 'true',
                'hasIcon' => str_contains($contents, '<i '),
            ];
        }

        return $cells;
    }

    /**
     * @return array<int, array{marked: bool, hasIcon: bool, ownRealm: bool}> Marked and own realm flags per dominion id
     */
    protected function markedAndOwnRealmFlags(string $html): array
    {
        preg_match_all(
            '/<td class="text-center marked" data-search="(true|false)">(.*?)<\/td>.*?op-center\/(\d+)".*?<td class="d-none own-realm">(true|false)<\/td>/s',
            $html,
            $matches,
            PREG_SET_ORDER
        );

        $rows = [];
        foreach ($matches as [, $marked, $contents, $dominionId, $ownRealm]) {
            $rows[(int) $dominionId] = [
                'marked' => $marked === 'true',
                'hasIcon' => str_contains($contents, 'fa-eye'),
                'ownRealm' => $ownRealm === 'true',
            ];
        }

        return $rows;
    }
}
