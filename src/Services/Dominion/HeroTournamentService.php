<?php

namespace OpenDominion\Services\Dominion;

use Illuminate\Support\Collection;
use OpenDominion\Calculators\Dominion\HeroCalculator;
use OpenDominion\Exceptions\GameException;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\HeroTournament;
use OpenDominion\Models\HeroTournamentBattle;
use OpenDominion\Models\HeroTournamentParticipant;
use OpenDominion\Models\Round;
use OpenDominion\Services\AchievementService;
use OpenDominion\Services\Dominion\HeroBattleService;

class HeroTournamentService
{
    /** @var HeroBattleService */
    protected $heroBattleService;

    /** @var AchievementService */
    protected $achievementService;

    /** @var HeroCalculator */
    protected $heroCalculator;

    /**
     * HeroTournamentService constructor.
     */
    public function __construct()
    {
        $this->heroBattleService = app(HeroBattleService::class);
        $this->achievementService = app(AchievementService::class);
        $this->heroCalculator = app(HeroCalculator::class);
    }

    protected const DEFAULT_NAME = 'The Grand Tournament';
    protected const TOURNAMENT_TIME_BANK = 12 * 60 * 60;

    public function createTournament(Round $round, int|null $dayOfRound = null, string $name = self::DEFAULT_NAME): HeroTournament
    {
        $startDate = $round->start_date->addDays($dayOfRound - 1);

        $tournament = HeroTournament::create([
            'round_id' => $round->id,
            'name' => $name,
            'start_date' => $startDate,
            'current_round_number' => 0,
        ]);

        return $tournament;
    }

    public function handleMatchups(HeroTournament $tournament): void
    {
        $participants = $tournament->participants()
            ->where('eliminated', false)
            ->inRandomOrder()
            ->get()
            ->sortBy('wins');

        foreach ($participants->chunk(2) as $pairing) {
            $participants = $pairing->values();
            if ($participants->count() == 1) {
                // Participant gets a bye
                continue;
            }
            $heroBattle = $this->heroBattleService->createBattle($participants[0]->hero->dominion, $participants[1]->hero->dominion);
            $heroBattle->combatants()->update(['time_bank' => self::TOURNAMENT_TIME_BANK]);
            HeroTournamentBattle::create([
                'hero_tournament_id' => $tournament->id,
                'hero_battle_id' => $heroBattle->id,
                'round_number' => $tournament->current_round_number,
            ]);
        }
    }

    public function processTournaments(Round $round): void
    {
        $tournaments = HeroTournament::query()
            ->where('round_id', $round->id)
            ->where('finished', false)
            ->get();

        foreach ($tournaments as $tournament) {
            if ($tournament->hasStarted()) {
                $this->checkRoundEnded($tournament);
            }
        }
    }

    public function checkRoundEnded(HeroTournament $tournament): void
    {
        if ($tournament->battles->where('finished', false)->count() > 0) {
            return;
        }

        $this->processEliminations($tournament);
        $finished = $this->checkTournamentEnded($tournament);
        if (!$finished) {
            $tournament->increment('current_round_number');
            $this->handleMatchups($tournament);
        }
    }

    public function processEliminations(HeroTournament $tournament): void
    {
        foreach ($tournament->participants()->where('eliminated', false)->get() as $participant) {
            $losses = $participant->losses + rfloor($participant->draws / 2);
            if ($losses >= 2) {
                $participant->eliminated = true;
                $participant->save();
            }
        }

        $participantsRemaining = $tournament->participants->where('eliminated', false)->count();
        $tournament->participants()
            ->where('eliminated', true)
            ->where('standing', null)
            ->update(['standing' => $participantsRemaining + 1]);
    }

    public function checkTournamentEnded(HeroTournament $tournament): bool
    {
        $activeParticipants = $tournament->participants()->where('eliminated', false)->get();
        if ($activeParticipants->count() == 1) {
            $winner = $activeParticipants->first();
            $winner->update(['standing' => 1]);
            $tournament->finished = true;
            $tournament->winner_dominion_id = $winner->hero->dominion_id;
            $tournament->save();

            $this->grantTournamentWinExperience($winner);

            $this->awardTournamentAchievements($tournament);
        }

        return $tournament->finished;
    }

    /**
     * The winner's class may earn flat experience (no multipliers) for the win; only Champions do.
     */
    protected function grantTournamentWinExperience(HeroTournamentParticipant $winner): void
    {
        $hero = $winner->hero;
        $experience = $this->heroCalculator->getTournamentWinExperience($hero);
        if ($experience <= 0) {
            return;
        }

        $hero->experience += $experience;
        $hero->save();
    }

    public function awardTournamentAchievements(HeroTournament $tournament): void
    {
        // Award winner achievement
        $winnerDominion = $tournament->winner;
        if ($winnerDominion) {
            $this->achievementService->unlock($winnerDominion->user, 'the_vanquisher');
        }

        // Award gladiator to all participants with at least one win
        foreach ($tournament->participants as $participant) {
            if ($participant->wins >= 1) {
                $user = $participant->hero->dominion->user;
                $this->achievementService->unlock($user, 'gladiator');
            }
        }
    }

    public function joinTournament(HeroTournament $tournament, Dominion $dominion): void
    {
        if ($tournament->hasStarted()) {
            throw new GameException('Tournament registration is closed.');
        }

        if ($dominion->hero === null) {
            throw new GameException('You need a hero to join the tournament.');
        }

        $existingParticipant = HeroTournamentParticipant::where('hero_tournament_id', $tournament->id)
            ->where('hero_id', $dominion->hero->id)
            ->first();

        if ($existingParticipant) {
            throw new GameException('You are already registered for this tournament.');
        }

        HeroTournamentParticipant::create([
            'hero_id' => $dominion->hero->id,
            'hero_tournament_id' => $tournament->id,
        ]);
    }

    public function leaveTournament(HeroTournament $tournament, Dominion $dominion): void
    {
        if ($tournament->hasStarted()) {
            throw new GameException('Tournament registration is closed.');
        }

        if ($dominion->hero === null) {
            throw new GameException('You need a hero to leave the tournament.');
        }

        $participant = HeroTournamentParticipant::where('hero_tournament_id', $tournament->id)
            ->where('hero_id', $dominion->hero->id)
            ->first();

        if (!$participant) {
            throw new GameException('You are not registered for this tournament.');
        }

        $participant->delete();
    }
}
