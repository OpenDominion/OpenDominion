<?php

namespace OpenDominion\Services\Dominion;

use DB;
use Exception;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Log;
use OpenDominion\Calculators\Dominion\Actions\ConstructionCalculator;
use OpenDominion\Calculators\Dominion\Actions\ExplorationCalculator;
use OpenDominion\Calculators\Dominion\Actions\RezoningCalculator;
use OpenDominion\Calculators\Dominion\Actions\TrainingCalculator;
use OpenDominion\Calculators\Dominion\BuildingCalculator;
use OpenDominion\Calculators\Dominion\ImprovementCalculator;
use OpenDominion\Calculators\Dominion\LandCalculator;
use OpenDominion\Calculators\Dominion\MilitaryCalculator;
use OpenDominion\Calculators\Dominion\PopulationCalculator;
use OpenDominion\Calculators\Dominion\ProductionCalculator;
use OpenDominion\Calculators\Dominion\RangeCalculator;
use OpenDominion\Calculators\Dominion\SpellCalculator;
use OpenDominion\Exceptions\GameException;
use OpenDominion\Helpers\AIHelper;
use OpenDominion\Helpers\BuildingHelper;
use OpenDominion\Helpers\LandHelper;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\GameEvent;
use OpenDominion\Models\Round;
use OpenDominion\Models\Spell;
use OpenDominion\Services\Dominion\Actions\ConstructActionService;
use OpenDominion\Services\Dominion\Actions\DailyBonusesActionService;
use OpenDominion\Services\Dominion\Actions\ExploreActionService;
use OpenDominion\Services\Dominion\Actions\ImproveActionService;
use OpenDominion\Services\Dominion\Actions\InvadeActionService;
use OpenDominion\Services\Dominion\Actions\Military\ChangeDraftRateActionService;
use OpenDominion\Services\Dominion\Actions\Military\TrainActionService;
use OpenDominion\Services\Dominion\Actions\ReleaseActionService;
use OpenDominion\Services\Dominion\Actions\RezoneActionService;
use OpenDominion\Services\Dominion\Actions\SpellActionService;
use OpenDominion\Services\Dominion\InvasionService;
use OpenDominion\Services\Dominion\QueueService;
use RuntimeException;

class AIService
{
    /**
     * Bot defense goals include troops still in training, so the pre-invasion break check compares
     * against the goal from this many hours ago to approximate defense actually at home.
     */
    protected const INVASION_CHECK_HOURS_BEHIND = 12;

    /**
     * Minutes of the hour attackers may invade, avoiding the tick (:00) and the hourly AI run (:30).
     * Must match the game:ai:invade schedule in the console kernel.
     */
    public const INVASION_MINUTES = [5, 10, 15, 20, 25, 35, 40, 45, 50, 55];

    /**
     * Draftees an attacker may hold before releasing down to ATTACKER_DRAFTEES_TARGET.
     */
    protected const ATTACKER_DRAFTEES_MAX = 1000;

    /**
     * Draftees an attacker keeps in reserve after releasing the surplus.
     */
    protected const ATTACKER_DRAFTEES_TARGET = 500;

    /**
     * Hours after a bot invades during which attackers leave it alone, giving players a window to hit it.
     */
    protected const RECENT_ATTACKER_GRACE_HOURS = 3;

    /**
     * Self spells attackers cast right after every invasion, and hourly only while they own fewer than
     * ARMY_OUT_SPELLS_DEFENSIVE_OFFENSE_LIMIT defensive offensive units, so the spell doesn't stack on top of offense.
     */
    public const ARMY_OUT_SPELLS = ['ares_call'];

    /**
     * Defensive offensive units (at home or returning) from which attackers stop casting ARMY_OUT_SPELLS hourly.
     */
    public const ARMY_OUT_SPELLS_DEFENSIVE_OFFENSE_LIMIT = 1000;

    /**
     * Share of defense an attacker may release per 24 hours while retraining units, kept below the 15% release rule.
     */
    protected const RETRAIN_DEFENSE_REDUCTION_LIMIT = 0.14;

    /**
     * Share of defense an attacker may release in a single hourly run while retraining units.
     */
    protected const RETRAIN_DEFENSE_REDUCTION_PER_RUN = 0.02;

    /**
     * Bounds, in hours, of the longest an attacker goes without a hit before it skirmishes (wins without breaking).
     */
    public const ATTACK_INTERVAL_MIN_HOURS = 24;

    public const ATTACK_INTERVAL_MAX_HOURS = 72;

    /**
     * How strongly the next attack interval swings back from the last gap between hits:
     * 0 ignores the last gap, 1 makes each pair of intervals average the midpoint.
     */
    public const ATTACK_INTERVAL_REVERSION = 0.75;

    /**
     * Range band, in percent, attackers pick targets from.
     */
    public const TARGET_RANGE_MIN = 75;

    public const TARGET_RANGE_MAX = 80;

    /**
     * Highest range, in percent, attackers look up to when no bot is available within the target range band.
     */
    public const TARGET_RANGE_FALLBACK_MAX = 100;

    /**
     * Hours during which a target that was invaded is only picked when no fresher target is in range.
     */
    protected const TARGET_RECENTLY_INVADED_HOURS = 24;

    /**
     * Peasants employed by each non-home building, used when releasing barren land for job buildings.
     */
    protected const JOBS_PER_BUILDING = 20;

    /** @var Carbon */
    protected $now;

    /** @var AIHelper */
    protected $aiHelper;

    /** @var BuildingHelper */
    protected $buildingHelper;

    /** @var BuildingCalculator */
    protected $buildingCalculator;

    /** @var ChangeDraftRateActionService */
    protected $changeDraftRateActionService;

    /** @var ConstructActionService */
    protected $constructActionService;

    /** @var ConstructionCalculator */
    protected $constructionCalculator;

    /** @var DailyBonusesActionService */
    protected $dailyBonusesActionService;

    /** @var ExploreActionService */
    protected $exploreActionService;

    /** @var ExplorationCalculator */
    protected $explorationCalculator;

    /** @var ImproveActionService */
    protected $improveActionService;

    /** @var ImprovementCalculator */
    protected $improvementCalculator;

    /** @var InvasionService */
    protected $invasionService;

    /** @var LandCalculator */
    protected $landCalculator;

    /** @var LandHelper */
    protected $landHelper;

    /** @var MilitaryCalculator */
    protected $militaryCalculator;

    /** @var PopulationCalculator */
    protected $populationCalculator;

    /** @var ProductionCalculator */
    protected $productionCalculator;

    /** @var QueueService */
    protected $queueService;

    /** @var RangeCalculator */
    protected $rangeCalculator;

    /** @var ReleaseActionService */
    protected $releaseActionService;

    /** @var RezoneActionService */
    protected $rezoneActionService;

    /** @var RezoningCalculator */
    protected $rezoningCalculator;

    /** @var SpellActionService */
    protected $spellActionService;

    /** @var SpellCalculator */
    protected $spellCalculator;

    /** @var TrainActionService */
    protected $trainActionService;

    /** @var TrainingCalculator */
    protected $trainingCalculator;

    /**
     * AIService constructor.
     */
    public function __construct()
    {
        $this->now = now();

        // Calculators
        $this->buildingCalculator = app(BuildingCalculator::class);
        $this->constructionCalculator = app(ConstructionCalculator::class);
        $this->explorationCalculator = app(ExplorationCalculator::class);
        $this->improvementCalculator = app(ImprovementCalculator::class);
        $this->landCalculator = app(LandCalculator::class);
        $this->landHelper = app(LandHelper::class);
        $this->militaryCalculator = app(MilitaryCalculator::class);
        $this->populationCalculator = app(PopulationCalculator::class);
        $this->productionCalculator = app(ProductionCalculator::class);
        $this->rangeCalculator = app(RangeCalculator::class);
        $this->rezoningCalculator = app(RezoningCalculator::class);
        $this->spellCalculator = app(SpellCalculator::class);
        $this->trainingCalculator = app(TrainingCalculator::class);

        // Helpers
        $this->aiHelper = app(AIHelper::class);
        $this->buildingHelper = app(BuildingHelper::class);

        // Services
        $this->invasionService = app(InvasionService::class);
        $this->queueService = app(QueueService::class);

        // Action Services
        $this->changeDraftRateActionService = app(ChangeDraftRateActionService::class);
        $this->constructActionService = app(ConstructActionService::class);
        $this->dailyBonusesActionService = app(DailyBonusesActionService::class);
        $this->exploreActionService = app(ExploreActionService::class);
        $this->improveActionService = app(ImproveActionService::class);
        $this->releaseActionService = app(ReleaseActionService::class);
        $this->rezoneActionService = app(RezoneActionService::class);
        $this->spellActionService = app(SpellActionService::class);
        $this->trainActionService = app(TrainActionService::class);
    }

    public function executeAI()
    {
        Log::debug('AI started');

        $activeRounds = Round::active()->get();

        foreach ($activeRounds as $round) {
            $dominions = $round->activeDominions()
                ->where('ai_enabled', true)
                ->with([
                    'queues',
                    'race',
                    'round',
                ])
                ->get();

            foreach ($dominions as $dominion) {
                try {
                    $this->performActions($dominion);
                    usleep(200 * 1000);
                } catch (Exception $e) {
                    continue;
                }
            }

            Log::info(sprintf(
                'Executed actions for %s AI dominions in %s ms in %s',
                number_format($dominions->count()),
                number_format($this->now->diffInMilliseconds(now())),
                $round->name
            ));
        }

        Log::debug('AI finished');
    }

    /**
     * Attempts invasions for attacking non-player dominions whose invasion minute is the current minute.
     */
    public function executeInvasions(?Carbon $now = null): void
    {
        $now = $now ?? now();

        foreach (Round::active()->get() as $round) {
            $this->executeRoundInvasions($round, $now);
        }
    }

    /**
     * Attempts invasions for a round's attacking non-player dominions whose invasion minute is the given minute.
     *
     * Only attackers slotted for this minute are loaded; the slot is computed in the query to match getInvasionMinute().
     */
    public function executeRoundInvasions(Round $round, Carbon $now): void
    {
        $slot = array_search($now->minute, static::INVASION_MINUTES, true);
        if ($slot === false) {
            return;
        }

        $dominions = $round->activeDominions()
            ->where('dominions.ai_enabled', true)
            ->whereNull('dominions.user_id')
            ->where('dominions.ai_config', 'like', '%"strategy":"' . AIHelper::STRATEGY_ATTACKER . '"%')
            ->whereRaw('MOD(CRC32(CONCAT(dominions.id, ?)), ?) = ?', [
                $this->getInvasionSeedSuffix($now),
                count(static::INVASION_MINUTES),
                $slot,
            ])
            ->with([
                'queues',
                'race',
                'realm',
                'round',
            ])
            ->get();

        foreach ($dominions as $dominion) {
            try {
                $this->attemptInvasion($dominion, $dominion->ai_config);
            } catch (Exception $e) {
                continue;
            }
        }
    }

    /**
     * Returns the minute of the given hour an attacker tries to invade, varying by dominion and hour.
     */
    public function getInvasionMinute(Dominion $dominion, Carbon $datetime): int
    {
        $seed = crc32($dominion->id . $this->getInvasionSeedSuffix($datetime));

        return static::INVASION_MINUTES[$seed % count(static::INVASION_MINUTES)];
    }

    protected function getInvasionSeedSuffix(Carbon $datetime): string
    {
        return '-' . $datetime->copy()->startOfHour()->timestamp;
    }

    public function performActions(Dominion $dominion)
    {
        $actionsTaken = 0;
        $config = $dominion->ai_config;

        // Automated player actions
        if ($dominion->user_id !== null) {
            $currentTick = $dominion->round->getTick();
            if (isset($config[$currentTick])) {
                foreach ($config[$currentTick] as $instruction) {
                    if ($dominion->daily_actions == 0 && $instruction['action'] !== 'daily_bonus') {
                        continue;
                    }
                    $dominion->refresh();
                    try {
                        switch ($instruction['action']) {
                            case 'construct':
                                $landType = $this->landHelper->getLandTypeForBuildingByRace($instruction['key'], $dominion->race);
                                $barrenLand = $this->landCalculator->getBarrenLandByLandType($dominion)[$landType];
                                $maxAfford = min(
                                    $barrenLand,
                                    $instruction['amount'],
                                    $this->constructionCalculator->getMaxAfford($dominion)
                                );
                                if ($maxAfford > 0) {
                                    $this->constructActionService->construct($dominion, ['building_' . $instruction['key'] => $maxAfford]);
                                }
                                break;
                            case 'daily_bonus':
                                if ($instruction['key'] === 'land') {
                                    $this->dailyBonusesActionService->claimLand($dominion);
                                }
                                if ($instruction['key'] === 'platinum') {
                                    $this->dailyBonusesActionService->claimPlatinum($dominion);
                                }
                                $actionsTaken--;
                                break;
                            case 'draft_rate':
                                $this->changeDraftRateActionService->changeDraftRate($dominion, clamp($instruction['amount'], 0, 90));
                                break;
                            case 'explore':
                                $maxAfford = min(
                                    $instruction['amount'],
                                    $this->explorationCalculator->getMaxAfford($dominion)
                                );
                                if ($maxAfford > 0) {
                                    $this->exploreActionService->explore($dominion, ['land_' . $instruction['key'] => $maxAfford]);
                                }
                                break;
                            case 'release':
                                $maxAfford = min(
                                    $instruction['amount'],
                                    $dominion->military_draftees
                                );
                                if ($maxAfford > 0) {
                                    $this->releaseActionService->release($dominion, ['draftees' => $maxAfford]);
                                }
                                break;
                            case 'rezone':
                                $maxAfford = min(
                                    $instruction['amount'],
                                    $this->rezoningCalculator->getMaxAfford($dominion)
                                );
                                if ($maxAfford > 0) {
                                    $this->rezoneActionService->rezone($dominion, [$instruction['key'] => $maxAfford], [$instruction['key2'] => $maxAfford]);
                                }
                                break;
                            case 'spell':
                                $this->spellActionService->castSpell($dominion, $instruction['key']);
                                break;
                            case 'train':
                                $maxAfford = min(
                                    $instruction['amount'],
                                    $this->trainingCalculator->getMaxTrainable($dominion)[$instruction['key']]
                                );
                                if ($maxAfford > 0) {
                                    $this->trainActionService->train($dominion, ['military_' . $instruction['key'] => $maxAfford]);
                                }
                                break;
                        }
                        $actionsTaken++;
                    } catch (GameException $e) {
                        Log::error($e);
                    }
                }
                unset($config[$currentTick]);
            }

            // Remove any failed/missed actions
            foreach ($config as $tick => $actions) {
                if ($tick < $currentTick) {
                    unset($config[$tick]);
                }
            }

            $dominion->ai_enabled = !empty($config);
            $dominion->ai_config = $config;
            if ($actionsTaken > 0) {
                $dominion->daily_actions -= 1;
            }
            $dominion->save();

            return;
        }

        // Set max draft rate for active NPDs
        if ($dominion->draft_rate < 90) {
            $dominion->draft_rate = 90;
            $dominion->save();
        }

        // Check activity level
        if (random_chance($config['active_chance'])) {
            return;
        }

        if (($config['strategy'] ?? AIHelper::STRATEGY_EXPLORER) === AIHelper::STRATEGY_ATTACKER) {
            $this->performAttackerActions($dominion, $config);
            return;
        }

        $totalLand = $this->landCalculator->getTotalLandIncoming($dominion);
        $incomingLand = $this->queueService->getExplorationQueueTotal($dominion);

        // Spells
        try {
            $this->castSpells($dominion, $config);
        } catch (GameException $e) {
            // Get out, you old Wight! Vanish in the sunlight!
        }

        // Construction
        try {
            $this->constructBuildings($dominion->refresh(), $config, $totalLand);
        } catch (GameException $e) {
            // Shrivel like the cold mist, like the winds go wailing,
        }

        // Military
        try {
            $this->trainMilitary($dominion->refresh(), $config, $totalLand);
        } catch (GameException $e) {
            // Out into the barren lands far beyond the mountains!
        }

        // Explore
        try {
            if ($incomingLand < 120 && $totalLand < $config['max_land']) {
                $this->exploreLand($dominion->refresh(), $config, $totalLand);
            }
        } catch (GameException $e) {
            // Come never here again! Leave your barrow empty!
        }

        // Improvements
        try {
            $this->investCastle($dominion, $config);
        } catch (GameException $e) {
            // Lost and forgotten be, darker than the darkness,
        }

        // Release
        try {
            $this->releaseDraftees($dominion, $config);
        } catch (GameException $e) {
            // Where gates stand for ever shut, till the world is mended.
        }

        $this->joinEliteGuard($dominion, $config, $totalLand);
    }

    /**
     * Performs actions for a non-player dominion that trains offense and invades other bots instead of exploring.
     */
    public function performAttackerActions(Dominion $dominion, array $config): void
    {
        $config = $this->applyUnitSwap($dominion, $config);
        $config = $this->applyLateRound($dominion, $config);

        // Spells (with enough defensive offense, army out spells wait until the next invasion)
        try {
            $hourlySpells = $config;
            if ($this->getDefensiveOffense($dominion) >= static::ARMY_OUT_SPELLS_DEFENSIVE_OFFENSE_LIMIT) {
                $hourlySpells['spells'] = array_values(array_diff($config['spells'] ?? [], static::ARMY_OUT_SPELLS));
            }
            $this->castSpells($dominion, $hourlySpells);
        } catch (GameException $e) {
            // Blood and thunder, steel and fire,
        }

        $totalLand = $this->landCalculator->getTotalLandIncoming($dominion->refresh());

        // Rezone
        try {
            $this->rezoneForBuildPlan($dominion->refresh(), $config, $totalLand);
        } catch (GameException $e) {
            // Turn the soil where the fallen lie,
        }

        // Construction
        try {
            $this->constructBuildings($dominion->refresh(), $config, $totalLand);
        } catch (GameException $e) {
            // Raise the halls upon their bones,
        }

        // Retrain
        try {
            $this->retrainUnits($dominion->refresh(), $config);
        } catch (GameException $e) {
            // Melt the old blades for the new,
        }

        // Military
        try {
            $this->trainAttackerMilitary($dominion->refresh(), $config, $totalLand);
        } catch (GameException $e) {
            // Sound the horns and fill the ranks,
        }

        // Improvements
        try {
            $this->investCastle($dominion->refresh(), $config);
        } catch (GameException $e) {
            // Gild the keep and whet the walls,
        }

        // Release
        try {
            $this->releaseSurplusDraftees($dominion->refresh());
        } catch (GameException $e) {
            // Till the last of the living march home.
        }

        $this->joinEliteGuard($dominion, $config, $totalLand);
    }

    protected function joinEliteGuard(Dominion $dominion, array $config, int $totalLand): void
    {
        if (isset($config['elite_guard_land']) && $config['elite_guard_land'] < $totalLand) {
            $dominion->elite_guard_active_at = now();
            $dominion->save();
        }
    }

    public function castSpells(Dominion $dominion, array $config) {
        foreach ($config['spells'] as $spellKey) {
            $spell = Spell::firstWhere('key', $spellKey);
            $spellDuration = $this->spellCalculator->getSpellDurationRemaining($dominion, $spell);
            if ($spellDuration == null || $spellDuration < 4) {
                $this->spellActionService->castSpell($dominion, $spellKey);
            }
        }
    }

    public function constructBuildings(Dominion $dominion, array $config, int $totalLand) {
        // TODO: calcuate actual percentages needed for farms, towers, etc
        $buildingsToConstruct = [];
        $maxAfford = $this->constructionCalculator->getMaxAfford($dominion);
        $barrenLand = $this->landCalculator->getBarrenLandByLandType($dominion);
        foreach ($config['build'] as $command) {
            if ($maxAfford <= 0 || $barrenLand[$command['land_type']] <= 0 || $this->isBuildCommandDisabled($dominion, $command)) {
                continue;
            }

            if ($command['building'] === AIHelper::BARREN) {
                // Keep barren land out of reach of later instructions
                $barrenLand[$command['land_type']] -= min(
                    $barrenLand[$command['land_type']],
                    $this->getBarrenLandToKeep($dominion, $command, $totalLand, $buildingsToConstruct)
                );
                continue;
            }

            $key = 'building_' . $command['building'];
            $buildingCount = (
                $dominion->{$key}
                + $this->queueService->getConstructionQueueTotalByResource($dominion, $key)
                + ($buildingsToConstruct[$key] ?? 0)
            );
            $buildingPercentage = $buildingCount / $totalLand;

            if ($command['amount'] == -1) {
                // Unlimited
                if ($command['building'] == 'home' && $this->populationCalculator->getEmploymentPercentage($dominion) < 100) {
                    // Check employment
                    continue;
                }
                $amount = min($maxAfford, $barrenLand[$command['land_type']]);
            } elseif ($command['amount'] < 1) {
                // Percentage based
                if ($buildingPercentage >= $command['amount']) {
                    continue;
                }
                $amount = min($maxAfford, $barrenLand[$command['land_type']], rceil(($command['amount'] - $buildingPercentage) * $totalLand));
            } else {
                // Limited
                if ($buildingCount >= $command['amount']) {
                    continue;
                }
                $amount = min($maxAfford, $barrenLand[$command['land_type']], $command['amount'] - $buildingCount);
            }

            $buildingsToConstruct[$key] = ($buildingsToConstruct[$key] ?? 0) + $amount;
            $maxAfford -= $amount;
            $barrenLand[$command['land_type']] -= $amount;
        }

        if (!empty($buildingsToConstruct)) {
            $this->constructActionService->construct($dominion, $buildingsToConstruct);
        }
    }

    /**
     * Whether a build instruction is for a building the dominion can't construct, by race or in its round.
     */
    protected function isBuildCommandDisabled(Dominion $dominion, array $command): bool
    {
        return $command['building'] !== AIHelper::BARREN
            && $this->buildingHelper->isBuildingDisabled($command['building'], $dominion);
    }

    /**
     * Returns the number of buildings on a land type, including those under construction and planned this run.
     *
     * @param array<string, int> $plannedBuildings
     */
    protected function getBuildingsOnLandType(Dominion $dominion, string $landType, array $plannedBuildings = []): int
    {
        $total = 0;
        foreach ($this->landHelper->getLandTypesByBuildingType($dominion->race) as $building => $buildingLandType) {
            if ($buildingLandType !== $landType) {
                continue;
            }

            $total += $dominion->{"building_{$building}"}
                + $this->queueService->getConstructionQueueTotalByResource($dominion, "building_{$building}")
                + ($plannedBuildings["building_{$building}"] ?? 0);
        }

        return $total;
    }

    /**
     * Returns how much barren land a barren instruction keeps: its land type's share of total land, less buildings on it.
     *
     * While peasants are unemployed, enough of it is released for job buildings to employ them.
     *
     * @param array<string, int> $plannedBuildings
     */
    public function getBarrenLandToKeep(Dominion $dominion, array $command, int $totalLand, array $plannedBuildings = []): int
    {
        $keep = rceil($command['amount'] * $totalLand) - $this->getBuildingsOnLandType($dominion, $command['land_type'], $plannedBuildings);

        $jobBuildingsComing = $this->queueService->getConstructionQueueTotal($dominion) + array_sum($plannedBuildings);
        foreach (['building_home', 'building_barracks'] as $housing) {
            $jobBuildingsComing -= $this->queueService->getConstructionQueueTotalByResource($dominion, $housing)
                + ($plannedBuildings[$housing] ?? 0);
        }
        $jobsComing = static::JOBS_PER_BUILDING * $jobBuildingsComing;
        $unemployed = $dominion->peasants - $this->populationCalculator->getEmploymentJobs($dominion) - $jobsComing;
        if ($unemployed > 0) {
            $keep -= rceil($unemployed / static::JOBS_PER_BUILDING);
        }

        return max(0, $keep);
    }

    public function exploreLand(Dominion $dominion, array $config, int $totalLand) {
        // TODO: calcuate actual percentages needed for farms, towers, etc
        $landToExplore = [];
        $maxAfford = min($this->explorationCalculator->getMaxAfford($dominion), 24);
        foreach ($config['build'] as $command) {
            if ($maxAfford <= 0 || $this->isBuildCommandDisabled($dominion, $command)) {
                continue;
            }

            $key = 'land_' . $command['land_type'];
            $incomingLand = $this->queueService->getExplorationQueueTotalByResource($dominion, $key);

            if ($command['building'] === AIHelper::BARREN) {
                // Explore the land type itself up to its share of total land, counting land planned this run
                $landPercentage = ($dominion->{$key} + $incomingLand + ($landToExplore[$key] ?? 0)) / $totalLand;
                if ($landPercentage >= $command['amount']) {
                    continue;
                }
                $amount = min($maxAfford, rceil(($command['amount'] - $landPercentage) * $totalLand));
            } else {
                $buildingCount = (
                    $dominion->{'building_' . $command['building']}
                    + $this->queueService->getConstructionQueueTotalByResource($dominion, 'building_' . $command['building'])
                    + $incomingLand
                );
                $buildingPercentage = $buildingCount / $totalLand;

                if ($command['amount'] == -1) {
                    // Unlimited
                    if ($command['building'] == 'home' && $this->populationCalculator->getEmploymentPercentage($dominion) < 100) {
                        // Check employment
                        continue;
                    }
                    $amount = $maxAfford;
                } elseif ($command['amount'] < 1) {
                    // Percentage based
                    if ($buildingPercentage >= $command['amount']) {
                        continue;
                    }
                    $amount = min($maxAfford, rceil(($command['amount'] - $buildingPercentage) * $totalLand));
                } else {
                    // Limited
                    if ($buildingCount >= $command['amount']) {
                        continue;
                    }
                    $amount = min($maxAfford, $command['amount'] - $buildingCount);
                }
            }

            $landToExplore[$key] = ($landToExplore[$key] ?? 0) + $amount;
            $maxAfford -= $amount;
        }

        if (!empty($landToExplore)) {
            $this->exploreActionService->explore($dominion, $landToExplore);
        }
    }

    public function trainMilitary(Dominion $dominion, array $config, int $totalLand) {
        // TODO: check neighboring dominions?
        $defense = $this->militaryCalculator->getDefensivePower($dominion);
        $trainingQueue = $this->queueService->getTrainingQueueByPrefix($dominion, 'military_unit');
        $incomingTroops = $trainingQueue
            ->mapToGroups(function ($queue) {
                return [str_replace('military_unit', '', $queue->resource) => $queue->amount];
            })
            ->map(function ($unitType) {
                return $unitType->sum();
            })
            ->toArray();
        $incomingDefense = $this->militaryCalculator->getDefensivePower($dominion, null, null, $incomingTroops, 0, true, true);
        foreach ($config['military'] as $command) {
            $maxAfford = 0;
            if (in_array($command['unit'], ['spies', 'wizards'])) {
                $maxAfford = $this->getOperativesToTrain($dominion, $command);
            } else {
                // Train military
                $defenseRequired = $this->aiHelper->getDefenseForNonPlayer($dominion->round, $totalLand);
                if (($defense + $incomingDefense) < $defenseRequired) {
                    $maxAfford = $this->trainingCalculator->getMaxTrainable($dominion)[$command['unit']];
                }
            }
            if ($maxAfford > 0) {
                $this->trainActionService->train($dominion, ['military_' . $command['unit'] => $maxAfford]);
            }
        }
    }

    /**
     * Returns the number of spies or wizards to train for a military instruction.
     */
    protected function getOperativesToTrain(Dominion $dominion, array $command): int
    {
        if ($command['unit'] == 'spies') {
            $ratio = $this->militaryCalculator->getSpyRatio($dominion, 'defense');
        } else {
            $ratio = $this->militaryCalculator->getWizardRatio($dominion, 'defense');
        }

        $targetRatio = min(35, $dominion->round->daysInRound()) * $command['amount'];
        if ($ratio >= $targetRatio) {
            return 0;
        }

        $incoming = $this->queueService->getTrainingQueueTotalByResource($dominion, 'military_' . $command['unit']);
        if ($incoming > 0) {
            return 0;
        }

        return min(5, $this->trainingCalculator->getMaxTrainable($dominion)[$command['unit']]);
    }

    /**
     * Switches an attacker's unit composition once it reaches the configured prestige.
     */
    public function applyUnitSwap(Dominion $dominion, array $config): array
    {
        if (!isset($config['unit_swap']) || $dominion->prestige < $config['unit_swap']['prestige']) {
            return $config;
        }

        $config['military'][0]['unit'] = $config['unit_swap']['military'];
        $config['offense'] = $config['unit_swap']['offense'];
        unset($config['unit_swap']);

        $dominion->ai_config = $config;
        $dominion->save();

        return $config;
    }

    /**
     * Overrides an attacker's unit composition with its race's late round settings once the round reaches that day,
     * or earlier once military makes up at least the late round's share of population.
     *
     * The first time either condition is met, a late_round flag is saved so later runs skip the checks and the
     * switch never reverts. The unit composition itself is read from the race settings on every run and never saved,
     * so changes to those settings reach bots already in a round.
     */
    public function applyLateRound(Dominion $dominion, array $config): array
    {
        $lateRound = $this->aiHelper->getAttackerLateRound($dominion->race);
        if ($lateRound === null) {
            return $config;
        }

        if (empty($config['late_round'])) {
            $isLateRound = $dominion->round->daysInRound() >= $lateRound['day']
                || (isset($lateRound['military_percentage'])
                    && $this->populationCalculator->getPopulationMilitaryPercentage($dominion) >= $lateRound['military_percentage']);
            if (!$isLateRound) {
                return $config;
            }

            $config['late_round'] = true;
            $dominion->ai_config = $config;
            $dominion->save();
        }

        $config['military'][0]['unit'] = $lateRound['military'];
        $config['offense'] = $lateRound['offense'];
        $config['retrain'] = $lateRound['retrain'] ?? [];

        return $config;
    }

    /**
     * Returns the number of the attacker's offensive units that add defense, at home or returning (not in training).
     */
    public function getDefensiveOffense(Dominion $dominion): int
    {
        $total = 0;
        foreach ($this->aiHelper->getAttackerOffensiveSlots($dominion->race) as $slot) {
            $unit = $dominion->race->units->firstWhere('slot', $slot);
            if ($unit === null || $this->militaryCalculator->getUnitPowerWithPerks($dominion, null, null, $unit, 'defense') <= 0) {
                continue;
            }

            $total += $this->militaryCalculator->getTotalUnitsForSlot($dominion, $slot);
        }

        return $total;
    }

    /**
     * Returns defensive power from units that never leave on invasions, including those in training.
     */
    public function getHomeGuardDefense(Dominion $dominion): float
    {
        $offensiveSlots = $this->aiHelper->getAttackerOffensiveSlots($dominion->race);

        $units = [0 => $dominion->military_draftees];
        for ($slot = 1; $slot <= 4; $slot++) {
            if (in_array($slot, $offensiveSlots)) {
                $units[$slot] = 0;
                continue;
            }

            $units[$slot] = $dominion->{"military_unit{$slot}"}
                + $this->queueService->getTrainingQueueTotalByResource($dominion, "military_unit{$slot}");
        }

        return $this->militaryCalculator->getDefensivePower($dominion, null, null, $units, 0, false, true);
    }

    /**
     * Trains defense until the home guard meets bot defense requirements, then spends everything on offense.
     */
    public function trainAttackerMilitary(Dominion $dominion, array $config, int $totalLand): void
    {
        $defenseRequired = $this->aiHelper->getDefenseForNonPlayer($dominion->round, $totalLand);

        foreach ($config['military'] as $index => $command) {
            if (in_array($command['unit'], ['spies', 'wizards'])) {
                $amount = $this->getOperativesToTrain($dominion, $command);
            } elseif ($index === 0 && $this->getHomeGuardDefense($dominion) >= $defenseRequired) {
                $this->trainOffense($dominion, $config['offense']);
                continue;
            } else {
                $amount = $this->trainingCalculator->getMaxTrainable($dominion)[$command['unit']];
            }

            if ($amount > 0) {
                $this->trainActionService->train($dominion, ['military_' . $command['unit'] => $amount]);
            }
        }
    }

    /**
     * Spends platinum on offensive units by their mix shares, training them in mix order.
     *
     * Earlier units train first, so draftee shortages fall on later units; the last unit takes whatever is left.
     * Units that cost boats only use boats that offensive units needing boats won't need to sail.
     *
     * @param string|array<string, float> $offense
     */
    public function trainOffense(Dominion $dominion, string|array $offense): void
    {
        $mix = $this->aiHelper->getOffenseMix($offense);
        $platinum = $dominion->resource_platinum;
        $lastUnit = array_key_last($mix);
        $spareBoats = null;

        foreach ($mix as $unit => $share) {
            $amount = $this->trainingCalculator->getMaxTrainable($dominion)[$unit];
            $costs = $this->trainingCalculator->getTrainingCostsPerUnit($dominion)[$unit];
            if ($unit !== $lastUnit) {
                $platinumCost = $costs['platinum'] ?? 0;
                if ($platinumCost > 0) {
                    $amount = min($amount, (int) floor($platinum * $share / $platinumCost));
                }
            }

            $boatCost = $costs['boats'] ?? 0;
            if ($boatCost > 0) {
                $spareBoats ??= $this->getSpareBoats($dominion);
                $amount = min($amount, (int) floor($spareBoats / $boatCost));
                $spareBoats -= max(0, $amount) * $boatCost;
            }

            if ($amount > 0) {
                $this->trainActionService->train($dominion, ['military_' . $unit => $amount]);
            }
        }
    }

    /**
     * Returns boats at home that the attacker's offensive units needing boats won't need to sail.
     *
     * Those units are counted at home, returning and in training; boats returning from invasions cover them first.
     */
    public function getSpareBoats(Dominion $dominion): int
    {
        $unitsNeedingBoats = 0;
        foreach ($this->aiHelper->getAttackerOffensiveSlots($dominion->race) as $slot) {
            $unit = $dominion->race->units->firstWhere('slot', $slot);
            if ($unit === null || !$this->militaryCalculator->getUnitNeedBoats($dominion, $unit)) {
                continue;
            }

            $unitsNeedingBoats += $this->militaryCalculator->getTotalUnitsForSlot($dominion, $slot)
                + $this->queueService->getTrainingQueueTotalByResource($dominion, "military_unit{$slot}");
        }

        $boatsNeeded = rceil($unitsNeedingBoats / $this->militaryCalculator->getBoatCapacity($dominion));
        $boatsReturning = $this->queueService->getInvasionQueueTotalByResource($dominion, 'resource_boats');

        return max(0, rfloor($dominion->resource_boats) - max(0, $boatsNeeded - $boatsReturning));
    }

    /**
     * Gradually replaces owned units with a stronger defensive unit, refunding the platinum cost of each released unit.
     *
     * Released units become draftees, so only enough replacements are trained to restore the defense released;
     * the remaining draftees free up population for offense. Runs before regular training so it isn't starved of
     * platinum, and releases a little each run, staying under the 24 hour release defense limit.
     */
    public function retrainUnits(Dominion $dominion, array $config): void
    {
        foreach ($config['retrain'] ?? [] as $fromUnit => $toUnit) {
            $owned = (int) $dominion->{"military_{$fromUnit}"};
            if ($owned <= 0) {
                continue;
            }

            $fromSlot = (int) str_replace('unit', '', $fromUnit);
            $toSlot = (int) str_replace('unit', '', $toUnit);
            $fromDefense = $this->militaryCalculator->getDefensivePowerRaw($dominion, null, null, [$fromSlot => 1], true);
            $toDefense = $this->militaryCalculator->getDefensivePowerRaw($dominion, null, null, [$toSlot => 1], true);
            $drafteeDefense = $this->militaryCalculator->getDefensivePowerRaw($dominion, null, null, [0 => 1]);
            if ($toDefense <= $fromDefense) {
                continue;
            }

            $replacementsPerRelease = ($fromDefense - $drafteeDefense) / ($toDefense - $drafteeDefense);
            $costsPerUnit = $this->trainingCalculator->getTrainingCostsPerUnit($dominion);
            $refundPerRelease = $costsPerUnit[$fromUnit]['platinum'] ?? 0;
            $replacementCosts = collect($costsPerUnit[$toUnit])->except(['draftees', 'spies', 'wizards']);

            $release = min($owned, $this->getRetrainableUnits($dominion, $fromDefense));
            foreach ($replacementCosts as $resource => $cost) {
                $refund = $resource === 'platinum' ? $refundPerRelease : 0;
                $netCostPerRelease = ($replacementsPerRelease * $cost) - $refund;
                if ($netCostPerRelease > 0) {
                    $release = min($release, rfloor($dominion->{"resource_{$resource}"} / $netCostPerRelease));
                }
            }

            // Rounding replacements up can cost slightly more than the refund covers
            while ($release > 0 && !$this->canAffordRetrain($dominion, $replacementCosts->all(), $release, rceil($release * $replacementsPerRelease), $refundPerRelease)) {
                $release--;
            }
            if ($release <= 0) {
                continue;
            }

            $dominion->resource_platinum += $release * $refundPerRelease;
            $this->releaseActionService->release($dominion, [$fromUnit => $release]);
            $this->trainActionService->train($dominion, ["military_{$toUnit}" => rceil($release * $replacementsPerRelease)]);
        }
    }

    /**
     * @param array<string, float> $replacementCosts
     */
    protected function canAffordRetrain(Dominion $dominion, array $replacementCosts, int $release, int $replacements, float $refundPerRelease): bool
    {
        foreach ($replacementCosts as $resource => $cost) {
            $available = $dominion->{"resource_{$resource}"} + ($resource === 'platinum' ? $release * $refundPerRelease : 0);
            if ($replacements * $cost > $available) {
                return false;
            }
        }

        return true;
    }

    /**
     * Returns how many units of the given raw defense can be released this run without passing the retrain limits.
     */
    protected function getRetrainableUnits(Dominion $dominion, float $unitDefense): int
    {
        $multiplier = $this->militaryCalculator->getDefensivePowerMultiplier($dominion);
        $defense = $this->militaryCalculator->getDefensivePowerRaw($dominion) * $multiplier;
        $defenseReducedRecently = $this->militaryCalculator->getDefenseReducedRecently($dominion);
        $limit = min(
            static::RETRAIN_DEFENSE_REDUCTION_LIMIT * ($defense + $defenseReducedRecently) - $defenseReducedRecently,
            static::RETRAIN_DEFENSE_REDUCTION_PER_RUN * $defense
        );

        return max(0, rfloor($limit / ($unitDefense * $multiplier)));
    }

    /**
     * Returns offensive units at home that can be sent, limited by available boats.
     *
     * @return array<int, int>
     */
    public function getAvailableOffensiveUnits(Dominion $dominion): array
    {
        $boatSpace = $dominion->resource_boats * $this->militaryCalculator->getBoatCapacity($dominion);

        $units = [];
        foreach ($this->aiHelper->getAttackerOffensiveSlots($dominion->race) as $slot) {
            $unit = $dominion->race->units->firstWhere('slot', $slot);
            if ($unit === null || $unit->power_offense <= 0) {
                continue;
            }

            $amount = (int) $dominion->{"military_unit{$slot}"};
            if ($this->militaryCalculator->getUnitNeedBoats($dominion, $unit)) {
                $amount = (int) min($amount, $boatSpace);
                $boatSpace -= $amount;
            }

            $units[$slot] = $amount;
        }

        return $units;
    }

    /**
     * Invades a random bot in the target range band that the attacker can break. Once the attacker's
     * scheduled attack is due without a hit, it skirmishes instead: a bot-only invasion that wins without
     * breaking the target. Every hit schedules the next attack.
     *
     * Bots that invaded within the grace period are skipped, leaving them open to players.
     *
     * @return bool Whether an invasion was made
     */
    public function attemptInvasion(Dominion $dominion, array $config): bool
    {
        if ($dominion->realm->number != 0 || $dominion->round->hasOffensiveActionsDisabled()) {
            return false;
        }

        if (!$this->invasionService->hasEnoughMorale($dominion)) {
            return false;
        }

        $totalLand = $this->landCalculator->getTotalLand($dominion);
        if ($totalLand >= $config['max_land']) {
            return false;
        }

        // Wait for the previous army to return home
        if ($this->queueService->getInvasionQueueTotalByPrefix($dominion, 'military_unit') > 0) {
            return false;
        }

        $availableUnits = $this->getAvailableOffensiveUnits($dominion);
        if (array_sum($availableUnits) === 0) {
            return false;
        }

        $config = $this->ensureAttackSchedule($dominion, $config);
        $isDue = now()->timestamp >= $config['next_attack_at'];
        $canBreak = $this->canBreakTypicalTarget($dominion, $totalLand, $availableUnits);
        if (!$isDue && !$canBreak) {
            return false;
        }

        $targets = $this->getTargetCandidates($dominion);
        if ($targets->isEmpty()) {
            return false;
        }

        $this->castAttackSpells($dominion, $config);

        $invaded = ($canBreak && $this->invadeFirstTarget($dominion, $targets, false))
            || ($isDue && $this->invadeFirstTarget($dominion, $targets, true));
        if (!$invaded) {
            return false;
        }

        $this->castArmyOutSpells($dominion, $config);
        $this->recordAttack($dominion, $config);

        return true;
    }

    /**
     * Whether the attacker's offense could break a typical bot at the bottom of the target range,
     * a cheap check before loading real targets. Skipped on day 1, when freshly spawned bots are far
     * below the defense formula.
     *
     * @param array<int, int> $availableUnits
     */
    protected function canBreakTypicalTarget(Dominion $dominion, int $totalLand, array $availableUnits): bool
    {
        if ($dominion->round->daysInRound() <= 1) {
            return true;
        }

        $expectedDefense = $this->aiHelper->getDefenseForNonPlayer(
            $dominion->round,
            (int) floor($totalLand * static::TARGET_RANGE_MIN / 100),
            now()->subHours(static::INVASION_CHECK_HOURS_BEHIND)
        );
        $maxOffense = $this->militaryCalculator->getOffensivePower($dominion, null, static::TARGET_RANGE_MIN / 100, $availableUnits);

        return $maxOffense > $expectedDefense;
    }

    /**
     * Returns graveyard bots in the order they are tried. Bots that invaded within the grace period are left out.
     *
     * Within the target range band, targets not invaded within TARGET_RECENTLY_INVADED_HOURS come first,
     * each group shuffled. When no bot is available in the band, bots above it up to TARGET_RANGE_FALLBACK_MAX
     * are used instead, smallest first.
     *
     * @return Collection<int, Dominion>
     */
    public function getTargetCandidates(Dominion $dominion): Collection
    {
        $ranges = [];
        $targets = $this->rangeCalculator->getDominionsInRange($dominion, false, true)
            ->filter(function (Dominion $target) use ($dominion, &$ranges) {
                $ranges[$target->id] = $this->rangeCalculator->getDominionRange($dominion, $target);

                return $target->user_id === null
                    && $target->realm_id === $dominion->realm_id
                    && $ranges[$target->id] >= static::TARGET_RANGE_MIN
                    && $ranges[$target->id] <= static::TARGET_RANGE_FALLBACK_MAX;
            });

        $recentAttackerIds = $this->getRecentAttackerIds($targets->pluck('id')->all());
        [$inBand, $aboveBand] = $targets
            ->reject(fn (Dominion $target) => in_array($target->id, $recentAttackerIds))
            ->partition(fn (Dominion $target) => $ranges[$target->id] <= static::TARGET_RANGE_MAX);

        if ($inBand->isEmpty()) {
            return $aboveBand->sortBy(fn (Dominion $target) => $ranges[$target->id])->values();
        }

        [$recentlyInvaded, $fresh] = $inBand->partition(
            fn (Dominion $target) => $this->militaryCalculator->getRecentlyInvadedCount($target, static::TARGET_RECENTLY_INVADED_HOURS) > 0
        );

        return $fresh->shuffle()->concat($recentlyInvaded->shuffle())->values();
    }

    /**
     * Invades the first target the attacker can send against, breaking it unless skirmishing.
     *
     * @param Collection<int, Dominion> $targets
     */
    protected function invadeFirstTarget(Dominion $dominion, Collection $targets, bool $skirmish): bool
    {
        $availableUnits = $this->getAvailableOffensiveUnits($dominion);

        foreach ($targets as $target) {
            $landRatio = $this->rangeCalculator->getDominionRange($dominion, $target) / 100;
            $targetDefense = $this->militaryCalculator->getDefensivePowerWithTemples($dominion, $target);

            $units = $this->getUnitsToSend($dominion, $target, $landRatio, $availableUnits, $targetDefense, !$skirmish);
            if ($units === null) {
                continue;
            }

            if (
                !$this->invasionService->hasEnoughBoats($dominion, $units)
                || !$this->invasionService->passes40PercentRule($dominion, $target, $units)
                || !$this->invasionService->passes54RatioRule($dominion, $target, $landRatio, $units)
            ) {
                continue;
            }

            try {
                app(InvadeActionService::class)->invade($dominion, $target, $units, true, 0, $skirmish);
                return true;
            } catch (GameException $e) {
                $dominion->refresh();
                continue;
            }
        }

        return false;
    }

    /**
     * Gives an attacker without a scheduled attack one, anchored to its last invasion (or spawn).
     * Attackers whose anchored schedule has already passed are spread over the next
     * ATTACK_INTERVAL_MIN_HOURS so they don't all skirmish at once.
     */
    public function ensureAttackSchedule(Dominion $dominion, array $config): array
    {
        if (isset($config['next_attack_at'])) {
            return $config;
        }

        if (!isset($config['last_attack_at'])) {
            $lastInvasion = GameEvent::query()
                ->where('type', 'invasion')
                ->where('source_type', Dominion::class)
                ->where('source_id', $dominion->id)
                ->latest()
                ->first();
            if ($lastInvasion !== null) {
                $config['last_attack_at'] = $lastInvasion->created_at->timestamp;
            }
        }

        $anchor = isset($config['last_attack_at'])
            ? Carbon::createFromTimestamp($config['last_attack_at'])
            : $dominion->created_at;
        $nextAttackAt = $this->addAttackInterval($anchor, null);
        if ($nextAttackAt <= now()) {
            $nextAttackAt = now()->addMinutes(mt_rand(0, static::ATTACK_INTERVAL_MIN_HOURS * 60));
        }

        $config['next_attack_at'] = $nextAttackAt->timestamp;
        $dominion->ai_config = $config;
        $dominion->save();

        return $config;
    }

    /**
     * Records a hit and schedules the next attack, swinging the interval back from the gap since the last hit.
     */
    public function recordAttack(Dominion $dominion, array $config): void
    {
        $now = now();
        $previousHours = isset($config['last_attack_at'])
            ? ($now->timestamp - $config['last_attack_at']) / 3600
            : null;

        $config['last_attack_at'] = $now->timestamp;
        $config['next_attack_at'] = $this->addAttackInterval($now, $previousHours)->timestamp;

        $dominion->ai_config = $config;
        $dominion->save();
    }

    /**
     * Returns the given time plus a rolled attack interval.
     */
    public function addAttackInterval(Carbon $from, ?float $previousHours): Carbon
    {
        return $from->copy()->addMinutes((int) round($this->rollAttackInterval($previousHours) * 60));
    }

    /**
     * Rolls hours until an attacker's next scheduled attack, from a triangular distribution between
     * ATTACK_INTERVAL_MIN_HOURS and ATTACK_INTERVAL_MAX_HOURS. Its peak starts at the midpoint and swings
     * away from the previous gap by ATTACK_INTERVAL_REVERSION, so a quick hit makes a long wait likely next.
     */
    public function rollAttackInterval(?float $previousHours = null): float
    {
        $min = static::ATTACK_INTERVAL_MIN_HOURS;
        $max = static::ATTACK_INTERVAL_MAX_HOURS;
        $midpoint = ($min + $max) / 2;

        $mode = $midpoint;
        if ($previousHours !== null) {
            $previousHours = clamp($previousHours, $min, $max);
            $mode = clamp($midpoint - static::ATTACK_INTERVAL_REVERSION * ($previousHours - $midpoint), $min, $max);
        }

        $roll = mt_rand() / mt_getrandmax();
        $modeShare = ($mode - $min) / ($max - $min);
        if ($roll < $modeShare) {
            return $min + sqrt($roll * ($max - $min) * ($mode - $min));
        }

        return $max - sqrt((1 - $roll) * ($max - $min) * ($max - $mode));
    }

    /**
     * Returns the ids of the given dominions that have invaded within the attacker grace period.
     *
     * @param array<int, int> $dominionIds
     * @return array<int, int>
     */
    public function getRecentAttackerIds(array $dominionIds): array
    {
        if (empty($dominionIds)) {
            return [];
        }

        return GameEvent::query()
            ->where('type', 'invasion')
            ->where('source_type', Dominion::class)
            ->whereIn('source_id', $dominionIds)
            ->where('created_at', '>', now()->subHours(static::RECENT_ATTACKER_GRACE_HOURS))
            ->distinct()
            ->pluck('source_id')
            ->all();
    }

    /**
     * Casts racial attack spells that aren't already active, right before looking for an invasion target.
     */
    public function castAttackSpells(Dominion $dominion, array $config): void
    {
        $spellCast = false;
        foreach ($config['attack_spells'] ?? [] as $spellKey) {
            if ($this->spellCalculator->isSpellActive($dominion, $spellKey)) {
                continue;
            }

            try {
                $this->spellActionService->castSpell($dominion, $spellKey);
                $spellCast = true;
            } catch (GameException $e) {
                // Attack without it
            }
        }

        if ($spellCast) {
            $dominion->refresh();
        }
    }

    /**
     * Casts the configured army out spells (Ares' Call) right after every invasion, while the army is away.
     */
    public function castArmyOutSpells(Dominion $dominion, array $config): void
    {
        foreach (array_intersect($config['spells'] ?? [], static::ARMY_OUT_SPELLS) as $spellKey) {
            try {
                $this->spellActionService->castSpell($dominion, $spellKey);
            } catch (GameException $e) {
                // Defend without it
            }
        }
    }

    /**
     * Returns the entire available offense, or null if nothing can be sent or, when it must break,
     * it can't break the target.
     *
     * Sending everything keeps only the home guard at home, so defense matches the bot defense formula.
     * When the full force would break the 5:4 rule, units that contribute the most defense per point
     * of offense are held back first, only as many as needed.
     *
     * @param array<int, int> $availableUnits
     * @return array<int, int>|null
     */
    public function getUnitsToSend(Dominion $dominion, Dominion $target, float $landRatio, array $availableUnits, float $targetDefense, bool $mustBreak = true): ?array
    {
        $units = array_filter($availableUnits);
        if (empty($units)) {
            return null;
        }

        $slots = collect($units)
            ->keys()
            ->sortByDesc(function (int $slot) use ($dominion, $target, $landRatio) {
                $unit = $dominion->race->units->firstWhere('slot', $slot);
                $offense = $this->militaryCalculator->getUnitPowerWithPerks($dominion, $target, $landRatio, $unit, 'offense');
                $defense = $this->militaryCalculator->getUnitPowerWithPerks($dominion, null, null, $unit, 'defense');

                return $offense > 0 ? ($defense / $offense) : PHP_INT_MAX;
            });

        foreach ($slots as $slot) {
            if ($this->invasionService->passes54RatioRule($dominion, $target, $landRatio, $units)) {
                break;
            }

            // Binary search for the most units of this slot that still pass the 5:4 rule
            $passing = 0;
            $failing = $units[$slot];
            while ($failing - $passing > 1) {
                $units[$slot] = intdiv($failing + $passing, 2);
                if ($this->invasionService->passes54RatioRule($dominion, $target, $landRatio, $units)) {
                    $passing = $units[$slot];
                } else {
                    $failing = $units[$slot];
                }
            }
            $units[$slot] = $passing;
        }

        $units = array_filter($units);
        if (empty($units)) {
            return null;
        }

        if ($mustBreak && $this->militaryCalculator->getOffensivePower($dominion, $target, $landRatio, $units) <= $targetDefense) {
            return null;
        }

        return $units;
    }

    /**
     * Rezones barren land that the build plan won't use toward land types it still needs.
     */
    public function rezoneForBuildPlan(Dominion $dominion, array $config, int $totalLand): void
    {
        $barrenLand = $this->landCalculator->getBarrenLandByLandType($dominion);
        $landNeeded = array_fill_keys($this->landHelper->getLandTypes(), 0);
        $unlimitedLandTypes = [];
        $overflowLandType = null;

        $barrenTargets = [];

        foreach ($config['build'] as $command) {
            if ($this->isBuildCommandDisabled($dominion, $command)) {
                continue;
            }

            if ($command['building'] === AIHelper::BARREN) {
                // Barren land up to the land type's share, counting land the type's buildings still need
                $barrenTargets[$command['land_type']] = max(
                    $barrenTargets[$command['land_type']] ?? 0,
                    rceil($command['amount'] * $totalLand) - $this->getBuildingsOnLandType($dominion, $command['land_type'])
                );
                continue;
            }

            if ($command['amount'] == -1) {
                // Unlimited buildings absorb any leftover land, homes only while fully employed
                $unlimitedLandTypes[] = $command['land_type'];
                if ($overflowLandType === null && !($command['building'] == 'home' && $this->populationCalculator->getEmploymentPercentage($dominion) < 100)) {
                    $overflowLandType = $command['land_type'];
                }
                continue;
            }

            $buildingCount = (
                $dominion->{'building_' . $command['building']}
                + $this->queueService->getConstructionQueueTotalByResource($dominion, 'building_' . $command['building'])
            );
            $buildingTarget = $command['amount'] < 1 ? rceil($command['amount'] * $totalLand) : $command['amount'];
            $landNeeded[$command['land_type']] += max(0, $buildingTarget - $buildingCount);
        }

        foreach ($barrenTargets as $landType => $barrenTarget) {
            $landNeeded[$landType] = max($landNeeded[$landType], $barrenTarget);
        }

        $surplus = [];
        $deficit = [];
        foreach ($barrenLand as $landType => $barren) {
            if ($landNeeded[$landType] > $barren) {
                $deficit[$landType] = $landNeeded[$landType] - $barren;
            } elseif (!in_array($landType, $unlimitedLandTypes) && $barren > $landNeeded[$landType]) {
                $surplus[$landType] = $barren - $landNeeded[$landType];
            }
        }

        $rezoneTotal = min(array_sum($surplus), $this->rezoningCalculator->getMaxAfford($dominion));
        if ($overflowLandType === null) {
            $rezoneTotal = min($rezoneTotal, array_sum($deficit));
        }
        if ($rezoneTotal <= 0) {
            return;
        }

        $landToRemove = $this->allocateLand($surplus, $rezoneTotal);
        $landToAdd = $this->allocateLand($deficit, $rezoneTotal);
        $leftover = $rezoneTotal - array_sum($landToAdd);
        if ($leftover > 0) {
            $landToAdd[$overflowLandType] = ($landToAdd[$overflowLandType] ?? 0) + $leftover;
        }

        $this->rezoneActionService->rezone($dominion, $landToRemove, $landToAdd);
    }

    /**
     * Takes up to $total acres from land types in order.
     *
     * @param array<string, int> $available
     * @return array<string, int>
     */
    protected function allocateLand(array $available, int $total): array
    {
        $allocated = [];
        foreach ($available as $landType => $amount) {
            if ($total <= 0) {
                break;
            }
            $allocated[$landType] = min($amount, $total);
            $total -= $allocated[$landType];
        }

        return $allocated;
    }

    public function investCastle(Dominion $dominion, array $config) {
        if ($dominion->{'resource_' . $config['invest']} > 0) {
            $foodProduction = $this->productionCalculator->getFoodNetChange($dominion);
            if ($foodProduction < 0) {
                $this->improveActionService->improve($dominion, $config['invest'], ['harbor' => $dominion->{'resource_' . $config['invest']}]);
            } else {
                $sciencePercentage = $this->improvementCalculator->getImprovementMultiplierBonus($dominion, 'science');
                $keepPercentage = $this->improvementCalculator->getImprovementMultiplierBonus($dominion, 'keep');
                $wallsPercentage = $this->improvementCalculator->getImprovementMultiplierBonus($dominion, 'walls');
                if ($keepPercentage < 0.15) {
                    $this->improveActionService->improve($dominion, $config['invest'], ['keep' => $dominion->{'resource_' . $config['invest']}]);
                } elseif ($sciencePercentage < 0.08) {
                    $this->improveActionService->improve($dominion, $config['invest'], ['science' => $dominion->{'resource_' . $config['invest']}]);
                } elseif ($wallsPercentage < 0.10) {
                    $this->improveActionService->improve($dominion, $config['invest'], ['walls' => $dominion->{'resource_' . $config['invest']}]);
                } else {
                    $this->improveActionService->improve($dominion, $config['invest'], ['keep' => $dominion->{'resource_' . $config['invest']}]);
                }
            }
        }
    }

    public function releaseDraftees(Dominion $dominion, array $config) {
        $amount = $dominion->military_draftees;
        if ($dominion->resource_platinum > 200000) {
            // Keep draftees in reserve if unable to spend platinum
            $amount = max(0, $dominion->military_draftees - 800);
        }
        if ($amount > 0) {
            $this->releaseActionService->release($dominion, ['draftees' => $amount]);
        }
    }

    /**
     * Releases draftees an attacker has stockpiled beyond what it can spend on training.
     */
    public function releaseSurplusDraftees(Dominion $dominion): void
    {
        if ($dominion->military_draftees <= static::ATTACKER_DRAFTEES_MAX) {
            return;
        }

        $amount = $dominion->military_draftees - static::ATTACKER_DRAFTEES_TARGET;
        $this->releaseActionService->release($dominion, ['draftees' => $amount]);
    }
}
