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
        $this->assertSame('0', $cells[$this->bystander->id]['order']);
        $this->assertFalse($cells[$this->bystander->id]['hasIcon']);
        $this->assertSame('0', $cells[$this->viewer->id]['order']);
        $this->assertFalse($cells[$this->viewer->id]['hasIcon']);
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
     * @return array<int, array{order: string, hasIcon: bool}> Recent attack cell per dominion id
     */
    protected function recentAttackCells(string $html): array
    {
        preg_match_all(
            '/op-center\/(\d+)".*?<td class="text-center recent-attack" data-order="(\d+)">(.*?)<\/td>/s',
            $html,
            $matches,
            PREG_SET_ORDER
        );

        $cells = [];
        foreach ($matches as [, $dominionId, $order, $contents]) {
            $cells[(int) $dominionId] = [
                'order' => $order,
                'hasIcon' => str_contains($contents, '<i '),
            ];
        }

        return $cells;
    }
}
