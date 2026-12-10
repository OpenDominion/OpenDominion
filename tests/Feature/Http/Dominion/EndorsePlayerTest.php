<?php

namespace OpenDominion\Tests\Feature\Http\Dominion;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use OpenDominion\Factories\RealmFactory;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\UserFeedback;
use OpenDominion\Tests\AbstractTestCase;

class EndorsePlayerTest extends AbstractTestCase
{
    use DatabaseTransactions;

    protected Dominion $dominion;

    protected function setUp(): void
    {
        parent::setUp();

        $user = $this->createAndImpersonateUser();
        $round = $this->createRound('-4 days', '+40 days');
        $this->dominion = $this->createAndSelectDominion($user, $round);
    }

    public function testCanRateRealmmate(): void
    {
        $realmmate = $this->createDominion($this->createUser(), $this->dominion->round, realm: $this->dominion->realm);

        $this->getJson(route('api.user.feedback', ['user_id' => $realmmate->user_id, 'endorsed' => 1]))
            ->assertSuccessful()
            ->assertJsonMissing(['result' => 'error']);

        $this->assertTrue(UserFeedback::query()
            ->where('source_id', $this->dominion->user_id)
            ->where('target_id', $realmmate->user_id)
            ->where('round_id', $this->dominion->round_id)
            ->where('endorsed', true)
            ->exists());
    }

    public function testRatingRealmmateAgainReplacesPreviousRating(): void
    {
        $realmmate = $this->createDominion($this->createUser(), $this->dominion->round, realm: $this->dominion->realm);

        $this->getJson(route('api.user.feedback', ['user_id' => $realmmate->user_id, 'endorsed' => 1]))->assertSuccessful();
        $this->getJson(route('api.user.feedback', ['user_id' => $realmmate->user_id, 'endorsed' => 0]))->assertSuccessful();

        $ratings = UserFeedback::query()
            ->where('source_id', $this->dominion->user_id)
            ->where('target_id', $realmmate->user_id)
            ->get();

        $this->assertCount(1, $ratings);
        $this->assertFalse((bool) $ratings->first()->endorsed);
    }

    public function testCannotRateYourself(): void
    {
        $this->getJson(route('api.user.feedback', ['user_id' => $this->dominion->user_id, 'endorsed' => 1]))
            ->assertSuccessful()
            ->assertJson(['result' => 'error']);

        $this->assertFalse(UserFeedback::query()->where('source_id', $this->dominion->user_id)->exists());
    }

    public function testCannotRatePlayerInAnotherRealm(): void
    {
        $otherRealm = app(RealmFactory::class)->create($this->dominion->round, 'good');
        $otherPlayer = $this->createDominion($this->createUser(), $this->dominion->round, realm: $otherRealm);

        $this->getJson(route('api.user.feedback', ['user_id' => $otherPlayer->user_id, 'endorsed' => 0]))
            ->assertSuccessful()
            ->assertJson(['result' => 'error']);

        $this->assertFalse(UserFeedback::query()->where('source_id', $this->dominion->user_id)->exists());
    }

    public function testCannotRateUserWithoutDominionInRealm(): void
    {
        $stranger = $this->createUser();

        $this->getJson(route('api.user.feedback', ['user_id' => $stranger->id, 'endorsed' => 1]))
            ->assertSuccessful()
            ->assertJson(['result' => 'error']);

        $this->assertFalse(UserFeedback::query()->where('source_id', $this->dominion->user_id)->exists());
    }
}
