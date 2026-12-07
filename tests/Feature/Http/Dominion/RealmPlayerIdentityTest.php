<?php

namespace OpenDominion\Tests\Feature\Http\Dominion;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use OpenDominion\Factories\RealmFactory;
use OpenDominion\Models\Round;
use OpenDominion\Tests\AbstractTestCase;

class RealmPlayerIdentityTest extends AbstractTestCase
{
    use DatabaseTransactions;

    public function testPlayerIdentitiesAreHiddenOnOtherRealmsWhileOffensiveActionsAreEnabled(): void
    {
        $round = $this->createAssignedRound();
        $round->offensive_actions_prohibited_at = now()->addDays(5);
        $round->save();

        $otherPlayer = $this->createOtherRealmPlayer($round);

        $this->get(route('dominion.realm', $otherPlayer->realm->number))
            ->assertOk()
            ->assertDontSee(route('valhalla.user', $otherPlayer->user_id));
    }

    public function testPlayerIdentitiesAreShownOnOtherRealmsOnceOffensiveActionsAreDisabled(): void
    {
        $round = $this->createAssignedRound();
        $round->offensive_actions_prohibited_at = now()->subHour();
        $round->save();

        $otherPlayer = $this->createOtherRealmPlayer($round);

        $this->get(route('dominion.realm', $otherPlayer->realm->number))
            ->assertOk()
            ->assertSee(route('valhalla.user', $otherPlayer->user_id));
    }

    public function testPlayerIdentitiesAreShownOnOtherRealmsAfterRoundEndsWithoutProhibitionDate(): void
    {
        $round = $this->createAssignedRound('-10 days', '-1 hour');

        $otherPlayer = $this->createOtherRealmPlayer($round);

        $this->get(route('dominion.realm', $otherPlayer->realm->number))
            ->assertOk()
            ->assertSee(route('valhalla.user', $otherPlayer->user_id));
    }

    protected function createAssignedRound(string $startDate = '-4 days', string $endDate = '+40 days'): Round
    {
        $user = $this->createAndImpersonateUser();
        $round = $this->createRound($startDate, $endDate);
        $round->assignment_complete = true;
        $round->save();

        $this->createAndSelectDominion($user, $round);

        return $round;
    }

    protected function createOtherRealmPlayer(Round $round): \OpenDominion\Models\Dominion
    {
        $otherRealm = app(RealmFactory::class)->create($round, 'good');

        return $this->createDominion($this->createUser(), $round, realm: $otherRealm);
    }
}
