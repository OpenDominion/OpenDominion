<?php

namespace OpenDominion\Tests\Feature\HeroCombat;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use OpenDominion\Helpers\HeroHelper;
use OpenDominion\Models\Hero;
use OpenDominion\Models\HeroTournament;
use OpenDominion\Models\HeroTournamentParticipant;
use OpenDominion\Models\Race;
use OpenDominion\Models\Round;
use OpenDominion\Services\Dominion\HeroTournamentService;
use OpenDominion\Tests\AbstractTestCase;

class HeroTournamentRewardTest extends AbstractTestCase
{
    use DatabaseTransactions;

    protected Round $round;

    protected HeroTournament $tournament;

    protected HeroTournamentService $tournamentService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->round = $this->createRound('-7 days');
        $this->tournamentService = app(HeroTournamentService::class);
        $this->tournament = $this->tournamentService->createTournament($this->round, 1);
    }

    protected function participant(string $class, bool $eliminated = false): HeroTournamentParticipant
    {
        $dominion = $this->createDominionWithLegacyStats($this->createUser(), $this->round, Race::where('name', 'Human')->firstOrFail());
        $hero = Hero::factory()->ownedBy($dominion)->ofClass($class)->atLevel(4)->create();

        return HeroTournamentParticipant::create([
            'hero_tournament_id' => $this->tournament->id,
            'hero_id' => $hero->id,
            'wins' => 0,
            'losses' => $eliminated ? 2 : 0,
            'draws' => 0,
            'eliminated' => $eliminated,
        ]);
    }

    protected function tournamentWinXp(): int
    {
        return app(HeroHelper::class)->getClasses()['champion']['tournament_win_xp'];
    }

    public function testAChampionWinnerGainsFlatExperience(): void
    {
        $winner = $this->participant('champion');
        $loser = $this->participant('champion', eliminated: true);
        $winnerXp = $winner->hero->experience;
        $loserXp = $loser->hero->experience;

        $this->assertTrue($this->tournamentService->checkTournamentEnded($this->tournament->fresh()));

        $this->assertEquals($winnerXp + $this->tournamentWinXp(), $winner->hero->fresh()->experience);
        $this->assertEquals($loserXp, $loser->hero->fresh()->experience, 'Only the winner');
    }

    public function testOtherClassesGainNothingForWinning(): void
    {
        $winner = $this->participant('vanguard');
        $this->participant('champion', eliminated: true);
        $winnerXp = $winner->hero->experience;

        $this->assertTrue($this->tournamentService->checkTournamentEnded($this->tournament->fresh()));

        $this->assertEquals($winnerXp, $winner->hero->fresh()->experience);
    }

    public function testNoExperienceWhileTheTournamentIsUnderway(): void
    {
        $first = $this->participant('champion');
        $this->participant('champion');
        $firstXp = $first->hero->experience;

        $this->assertFalse($this->tournamentService->checkTournamentEnded($this->tournament->fresh()));

        $this->assertEquals($firstXp, $first->hero->fresh()->experience);
    }
}
