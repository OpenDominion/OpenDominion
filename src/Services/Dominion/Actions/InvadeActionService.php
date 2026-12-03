<?php

namespace OpenDominion\Services\Dominion\Actions;

use DB;
use OpenDominion\Calculators\Dominion\BuildingCalculator;
use OpenDominion\Calculators\Dominion\CasualtiesCalculator;
use OpenDominion\Calculators\Dominion\HeroCalculator;
use OpenDominion\Calculators\Dominion\LandCalculator;
use OpenDominion\Calculators\Dominion\MilitaryCalculator;
use OpenDominion\Calculators\Dominion\PopulationCalculator;
use OpenDominion\Calculators\Dominion\PrestigeCalculator;
use OpenDominion\Calculators\Dominion\RangeCalculator;
use OpenDominion\Calculators\Dominion\ShipCalculator;
use OpenDominion\Exceptions\GameException;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\GameEvent;
use OpenDominion\Models\Spell;
use OpenDominion\Models\Unit;
use OpenDominion\Services\Dominion\GovernmentService;
use OpenDominion\Services\Dominion\HistoryService;
use OpenDominion\Services\Dominion\InvasionService;
use OpenDominion\Services\Dominion\ProtectionService;
use OpenDominion\Services\Dominion\QueueService;
use OpenDominion\Services\Dominion\RelicService;
use OpenDominion\Services\NotificationService;
use OpenDominion\Services\ValorService;
use OpenDominion\Traits\DominionGuardsTrait;

class InvadeActionService
{
    use DominionGuardsTrait;

    /**
     * @var float Base percentage of boats sunk
     */
    protected const BOATS_SUNK_BASE_PERCENTAGE = 5;

    /**
     * @var int Hours of the target's raw platinum production that can be plundered
     */
    protected const PLUNDER_HOURS_PLATINUM = 1;

    /**
     * @var int Hours of the target's raw gem production that can be plundered
     */
    protected const PLUNDER_HOURS_GEMS = 6;

    /**
     * @var int Hours of the target's raw mana production that can be plundered
     */
    protected const PLUNDER_HOURS_MANA = 1;

    /**
     * @var int Hours of the target's raw boat production that can be captured
     */
    protected const PLUNDER_HOURS_BOATS = 6;

    /**
     * @var float Base percentage of defensive casualties
     */
    protected const CASUALTIES_DEFENSIVE_BASE_PERCENTAGE = 3.6;

    /**
     * @var float Max percentage of defensive casualties
     */
    protected const CASUALTIES_DEFENSIVE_MAX_PERCENTAGE = 4.8;

    /**
     * @var float Min percentage of defensive casualties
     */
    protected const CASUALTIES_DEFENSIVE_MIN_PERCENTAGE = 0.9;

    /**
     * @var float Base percentage of offensive casualties
     */
    protected const CASUALTIES_OFFENSIVE_BASE_PERCENTAGE = 8.5;

    /**
     * @var float Failing an invasion by this percentage (or more) results in 'being overwhelmed'
     */
    protected const OVERWHELMED_PERCENTAGE = 20.0;

    /**
     * @var int Minimum research gained on successful 75% attack
     */
    protected const TECH_CHANGE_BASE = 250;

    /** @var BuildingCalculator */
    protected $buildingCalculator;

    /** @var CasualtiesCalculator */
    protected $casualtiesCalculator;

    /** @var GovernmentService */
    protected $governmentService;

    /** @var InvasionService */
    protected $invasionService;

    /** @var LandCalculator */
    protected $landCalculator;

    /** @var MilitaryCalculator */
    protected $militaryCalculator;

    /** @var NotificationService */
    protected $notificationService;

    /** @var PrestigeCalculator */
    protected $prestigeCalculator;

    /** @var ProtectionService */
    protected $protectionService;

    /** @var QueueService */
    protected $queueService;

    /** @var RangeCalculator */
    protected $rangeCalculator;

    /**
     * Starting state for each invasion. The service is a singleton, so state must be reset per invasion.
     */
    protected const INITIAL_INVASION_RESULT = [
        'result' => [],
        'attacker' => [
            'landGained' => 0,
            'unitsLost' => [],
            'unitsSent' => [],
        ],
        'defender' => [
            'landLost' => 0,
            'unitsLost' => [],
        ],
    ];

    /** @var array */
    protected $invasionResult = self::INITIAL_INVASION_RESULT;

    // todo: refactor
    /** @var GameEvent */
    protected $invasionEvent;

    /** @var int The amount of units lost during the invasion */
    protected $unitsLost = 0;

    /** @var ShipCalculator */
    protected $shipCalculator;

    /**
     * InvadeActionService constructor.
     *
     * @param BuildingCalculator $buildingCalculator
     * @param CasualtiesCalculator $casualtiesCalculator
     * @param GovernmentService $governmentService
     * @param InvasionService $invasionService
     * @param LandCalculator $landCalculator
     * @param MilitaryCalculator $militaryCalculator
     * @param NotificationService $notificationService
     * @param PrestigeCalculator $prestigeCalculator
     * @param ProtectionService $protectionService
     * @param QueueService $queueService
     * @param RangeCalculator $rangeCalculator
     */
    public function __construct(
        BuildingCalculator $buildingCalculator,
        CasualtiesCalculator $casualtiesCalculator,
        GovernmentService $governmentService,
        InvasionService $invasionService,
        LandCalculator $landCalculator,
        MilitaryCalculator $militaryCalculator,
        NotificationService $notificationService,
        PrestigeCalculator $prestigeCalculator,
        ProtectionService $protectionService,
        QueueService $queueService,
        RangeCalculator $rangeCalculator
    )
    {
        $this->buildingCalculator = $buildingCalculator;
        $this->casualtiesCalculator = $casualtiesCalculator;
        $this->governmentService = $governmentService;
        $this->invasionService = $invasionService;
        $this->landCalculator = $landCalculator;
        $this->militaryCalculator = $militaryCalculator;
        $this->notificationService = $notificationService;
        $this->prestigeCalculator = $prestigeCalculator;
        $this->protectionService = $protectionService;
        $this->queueService = $queueService;
        $this->rangeCalculator = $rangeCalculator;
        $this->shipCalculator = app(ShipCalculator::class);
    }

    /**
     * Invades dominion $target from $dominion.
     *
     * @param Dominion $dominion
     * @param Dominion $target
     * @param array $units
     * @param int $ships Ships outfitted for war with this attack
     * @param bool $skirmish Bot-only invasion that succeeds without breaking the target (see isBotInvasion())
     * @return array
     * @throws GameException
     */
    public function invade(Dominion $dominion, Dominion $target, array $units, bool|null $cancel_leave_range, int $ships = 0, bool $skirmish = false): array
    {
        $this->invasionResult = static::INITIAL_INVASION_RESULT;
        $this->invasionEvent = null;
        $this->unitsLost = 0;

        $this->guardLockedDominion($dominion);
        $this->guardLockedDominion($target);
        $this->guardActionsDuringTick($dominion, 5);

        try {
            $this->runInvasion($dominion, $target, $units, $cancel_leave_range, $ships, $skirmish);
        } finally {
            $dominion->shipsSent = 0;
        }

        $this->notificationService->sendNotifications($target, 'irregular_dominion');

        // Save Heroes AFTER notifications to prevent race condition
        if (isset($this->invasionResult['attacker']['xpGain'])) {
            $dominion->hero->experience += $this->invasionResult['attacker']['xpGain'];
            $dominion->hero->save();
        }
        if (isset($this->invasionResult['defender']['xpLoss'])) {
            $target->hero->experience -= $this->invasionResult['defender']['xpLoss'];
            $target->hero->save();
        }

        if ($this->invasionResult['result']['success']) {
            $message = sprintf(
                'Your army fights valiantly, and defeats the forces of %s (#%s), conquering %s new acres of land! During the invasion, your troops also discovered %s acres of land.',
                $target->name,
                $target->realm->number,
                number_format(array_sum($this->invasionResult['attacker']['landConquered'])),
                number_format(array_sum($this->invasionResult['attacker']['landGenerated']))
            );
            $alertType = 'success';
        } else {
            $message = sprintf(
                'Your army fails to defeat the forces of %s (#%s).',
                $target->name,
                $target->realm->number
            );
            $alertType = 'danger';
        }

        return [
            'message' => $message,
            'alert-type' => $alertType,
            'redirect' => route('dominion.event', [$this->invasionEvent->id])
        ];
    }

    /**
     * Validates and resolves the invasion inside one transaction.
     *
     * @param array<int, int> $units
     * @throws GameException
     */
    protected function runInvasion(Dominion $dominion, Dominion $target, array $units, bool|null $cancel_leave_range, int $ships, bool $skirmish): void
    {
        DB::transaction(function () use ($dominion, $target, $units, $cancel_leave_range, $ships, $skirmish) {
            if ($dominion->round->hasOffensiveActionsDisabled()) {
                throw new GameException('Invasions have been disabled for the remainder of the round');
            }

            if ($skirmish && !$this->isBotInvasion($dominion, $target)) {
                throw new GameException('Only non-player dominions in the graveyard can skirmish');
            }
            if ($skirmish) {
                $this->invasionResult['result']['skirmish'] = true;
            }

            if ($this->protectionService->isUnderProtection($dominion)) {
                throw new GameException('You cannot invade while under protection');
            }

            if ($this->protectionService->isUnderProtection($target)) {
                throw new GameException('You cannot invade dominions which are under protection');
            }

            if (!$this->rangeCalculator->isInRange($dominion, $target)) {
                throw new GameException('You cannot invade dominions outside of your range');
            }

            if ($dominion->round_id !== $target->round_id) {
                throw new GameException('Nice try, but you cannot invade cross-round');
            }

            if ($dominion->realm_id === $target->realm_id && $dominion->realm->number != 0) {
                throw new GameException('Nice try, but you cannot invade your realmies');
            }

            // Sanitize input
            $units = array_map('intval', array_filter($units));

            if ($ships < 0 || $ships > $this->shipCalculator->getShipsAvailable($dominion)) {
                throw new GameException('You do not have enough ships readied to send this many');
            }
            $dominion->shipsSent = $ships;

            $this->invasionResult['attacker']['landSize'] = $this->landCalculator->getTotalLand($dominion);
            $this->invasionResult['defender']['landSize'] = $this->landCalculator->getTotalLand($target);

            $range = $this->rangeCalculator->getDominionRange($dominion, $target);
            $this->invasionResult['result']['range'] = $range;
            $landRatio = $range / 100;

            if ($cancel_leave_range === true && $range < 75) {
                throw new GameException('Your attack was canceled because the target is no longer in your 75% range');
            }

            if (!$this->invasionService->hasAnyOP($dominion, $units)) {
                throw new GameException('You need to send at least some units');
            }

            if (!$this->invasionService->allUnitsHaveOP($dominion, $units)) {
                throw new GameException('You cannot send units that have no OP');
            }

            if (!$this->invasionService->hasEnoughUnitsAtHome($dominion, $units)) {
                throw new GameException('You don\'t have enough units at home to send this many units');
            }

            if (!$this->invasionService->hasEnoughBoats($dominion, $units)) {
                throw new GameException('You do not have enough boats to send this many units');
            }

            if (!$this->invasionService->hasEnoughMorale($dominion)) {
                throw new GameException('You do not have enough morale to invade others');
            }

            if (!$this->invasionService->hasEnoughDefense($dominion, $units)) {
                throw new GameException('You need to leave at least the minimum defense at home');
            }

            if (!$skirmish && !$this->invasionService->passes50PercentRule($dominion, $target, $units)) {
                throw new GameException('Your forces are severely outmatched and refuse to fight');
            }

            if (!$this->invasionService->passes40PercentRule($dominion, $target, $units)) {
                throw new GameException('You need to leave more DP units at home (40% rule)');
            }

            if (!$this->invasionService->passes54RatioRule($dominion, $target, $landRatio, $units)) {
                throw new GameException('You are sending out too much OP, based on your new home DP (5:4 rule)');
            }

            foreach($units as $amount) {
                if ($amount < 0) {
                    throw new GameException('Invasion was canceled due to bad input');
                }
            }

            // Handle invasion results
            $this->checkInvasionSuccess($dominion, $target, $units);
            $this->checkOverwhelmed();

            $this->rangeCalculator->checkGuardApplications($dominion, $target);

            $this->invasionResult['attacker']['repeatInvasion'] = $target->user_id !== null && $this->militaryCalculator->getRecentlyInvadedCount($target, 8, true, $dominion) > 1;
            $this->invasionResult['defender']['recentlyInvadedCount'] = $this->militaryCalculator->getRecentlyInvadedCount($target);
            $this->handleBoats($dominion, $target, $units);
            $this->handlePrestigeChanges($dominion, $target, $units);
            $this->handleDefensiveCasualties($dominion, $target, $units);

            $survivingUnits = $this->handleOffensiveCasualties($dominion, $target, $units);
            $this->handleAfterInvasionUnitPerks($dominion, $target, $survivingUnits);
            $this->handleShips($dominion);

            $convertedUnits = $this->handleConversions($dominion, $target, $units, $survivingUnits);
            $this->handleReturningUnits($dominion, $survivingUnits, $convertedUnits);

            $this->handleMoraleChanges($dominion, $target);
            $this->handleLandGrabs($dominion, $target);
            $this->handleResearchPoints($dominion, $target, $survivingUnits);
            $this->handleOverpopulation($target);

            $this->invasionResult['attacker']['unitsSent'] = $units;

            // Hero Experience
            if ($this->invasionResult['result']['success'] && $range >= 75) {
                // No XP changes for bouncing or bottom feeding
                $heroCalculator = app(HeroCalculator::class);
                if ($dominion->hero) {
                    $xpGain = $heroCalculator->getExperienceGain($dominion, $this->invasionResult['attacker']['landGained'], 'invasion');
                    $this->invasionResult['attacker']['xpGain'] = $xpGain;
                }
                if ($target->hero) {
                    // Hero cannot lose a level
                    $levels = $heroCalculator->getExperienceLevels();
                    $currentLevel = $heroCalculator->getHeroLevel($target->hero);
                    $currentLevelXP = $levels->firstWhere('level', $currentLevel)['xp'];
                    $xpLoss = min($target->hero->experience - $currentLevelXP, $this->invasionResult['defender']['landLost']);
                    $this->invasionResult['defender']['xpLoss'] = $xpLoss;
                }
            }

            // Valor
            $warDeclared = $this->governmentService->isAtWar($dominion->realm, $target->realm);
            if ($warDeclared) {
                $valorService = app(ValorService::class);
                $valorService->awardValor($dominion, 'war_hit');
            }

            // Relics: plunder, in rounds with attack finds turned on
            if ($this->invasionResult['result']['success']) {
                $plunder = app(RelicService::class)->attemptPlunder($dominion, $target, $range);
                if ($plunder !== null) {
                    $this->invasionResult['attacker']['relicFound'] = [
                        'name' => $plunder->name,
                        'rarity' => $plunder->rarity,
                        'category' => $plunder->category,
                    ];
                }
            }

            // Stat changes
            // todo: move to own method
            if ($this->invasionResult['result']['success']) {
                $dominion->stat_total_land_conquered += (int)array_sum($this->invasionResult['attacker']['landConquered']);
                $dominion->stat_total_land_conquered += (int)array_sum($this->invasionResult['attacker']['landGenerated']);
                $target->stat_total_land_lost += (int)array_sum($this->invasionResult['attacker']['landConquered']);
                if ($range >= 75) {
                    $dominion->stat_attacking_success += 1;
                    $target->stat_defending_failure += 1;
                }
            } else {
                $target->stat_defending_success += 1;
                $dominion->stat_attacking_failure += 1;
            }

            // todo: move to GameEventService
            $this->invasionEvent = GameEvent::create([
                'round_id' => $dominion->round_id,
                'source_type' => Dominion::class,
                'source_id' => $dominion->id,
                'target_type' => Dominion::class,
                'target_id' => $target->id,
                'type' => 'invasion',
                'data' => $this->invasionResult,
            ]);

            // todo: move to its own method
            // Notification
            if ($this->invasionResult['result']['success']) {
                $this->notificationService->queueNotification('received_invasion', [
                    '_routeParams' => [(string)$this->invasionEvent->id],
                    'attackerDominionId' => $dominion->id,
                    'landLost' => $this->invasionResult['defender']['landLost'],
                    'unitsLost' => $this->unitsLost,
                ]);
            } else {
                $this->notificationService->queueNotification('repelled_invasion', [
                    '_routeParams' => [(string)$this->invasionEvent->id],
                    'attackerDominionId' => $dominion->id,
                    'attackerWasOverwhelmed' => $this->invasionResult['result']['overwhelmed'],
                    'unitsLost' => $this->unitsLost,
                ]);
            }

            $dominion->resetAbandonment();
            if ($this->invasionResult['result']['success']) {
                $target->resetAbandonment(12);
            }

            $dominion->save(['event' => HistoryService::EVENT_ACTION_INVADE]);
            $target->save(['event' => HistoryService::EVENT_ACTION_INVADED]);
        });
    }
    /**
     * Handles prestige changes for both dominions.
     *
     * Prestige gains and losses are based on several factors. The most
     * important one is the range (aka relative land size percentage) of the
     * target compared to the attacker.
     *
     * -   X -  65 equals a very weak target, and the attacker is penalized with a prestige loss, no matter the outcome
     * -  66 -  74 equals a weak target, and incurs no prestige changes for either side, no matter the outcome
     * -  75 - 119 equals an equal target, and gives full prestige changes, depending on if the invasion is successful
     * - 120 - X   equals a strong target, and incurs no prestige changes for either side, no matter the outcome
     *
     * Due to the above, people are encouraged to hit targets in 75-119 range,
     * and are discouraged to hit anything below 66.
     *
     * Failing an attack above 66% range only results in a prestige loss if the
     * attacker is overwhelmed by the target defenses.
     *
     * @param Dominion $dominion
     * @param Dominion $target
     * @param array $units
     */
    protected function handlePrestigeChanges(Dominion $dominion, Dominion $target, array $units): void
    {
        $isInvasionSuccessful = $this->invasionResult['result']['success'];
        $isOverwhelmed = $this->invasionResult['result']['overwhelmed'];
        $range = $this->invasionResult['result']['range'];

        $attackerPrestigeChange = 0;
        $targetPrestigeChange = 0;

        if ($isOverwhelmed || ($range < 60)) {
            $attackerPrestigeChange = $this->prestigeCalculator->getPrestigePenalty($dominion, $target);
        } elseif ($isInvasionSuccessful && ($range >= 75)) {
            $attackerPrestigeChange = $this->prestigeCalculator->getPrestigeGain($dominion, $target);
            $targetPrestigeChange = $this->prestigeCalculator->getPrestigeLoss($target, $attackerPrestigeChange);

            // Penalty for habitual invasions
            $habitualHits = $this->militaryCalculator->getHabitualInvasionCount($dominion, $target);
            if ($target->user_id == null) {
                // Penalty for bots
                $penalty = 0.05;
                $penaltyHits = max(0, $habitualHits - 3);
            } else {
                // Penalty for human players
                $penalty = 0.10;
                $penaltyHits = max(0, $habitualHits - 1);
            }
            $this->invasionResult['attacker']['habitualInvasion'] = $penaltyHits > 0;
            if ($penaltyHits > 0) {
                $multiplier = max(0.40, (1 - $penalty * $penaltyHits));
                $attackerPrestigeChange = (int)round($attackerPrestigeChange * $multiplier);
            }

            // Repeat Invasions award no prestige
            if ($this->invasionResult['attacker']['repeatInvasion']) {
                $attackerPrestigeChange = 0;
            }
        }

        if ($attackerPrestigeChange !== 0) {
            if ($attackerPrestigeChange < 0) {
                // Unsuccessful invasions (bounces) and invasions under 60% range give negative prestige immediately
                $dominion->prestige += $attackerPrestigeChange;
            } else {
                // todo: possible bug if all 12hr units die (somehow) and only 9hr units survive, prestige gets returned after 12 hrs, since $units is input, not surviving units. fix?
                $slowestTroopsReturnHours = $this->invasionService->getSlowestUnitReturnHours($dominion, $units);
                $this->queueService->queueResources(
                    'invasion',
                    $dominion,
                    ['prestige' => $attackerPrestigeChange],
                    $slowestTroopsReturnHours
                );
            }

            $this->invasionResult['attacker']['prestigeChange'] = $attackerPrestigeChange;
        }

        if ($targetPrestigeChange !== 0) {
            $target->prestige += $targetPrestigeChange;

            $this->invasionResult['defender']['prestigeChange'] = $targetPrestigeChange;
        }
    }

    /**
     * Handles offensive casualties for the attacking dominion.
     *
     * Offensive casualties are 8.5% of the units needed to break the target,
     * regardless of how many you send.
     *
     * On unsuccessful invasions, offensive casualties are 8.5% of all units
     * you send, doubled if you are overwhelmed.
     *
     * @param Dominion $dominion
     * @param Dominion $target
     * @param array $units
     * @return array All the units that survived and will return home
     */
    protected function handleOffensiveCasualties(Dominion $dominion, Dominion $target, array $units): array
    {
        $isInvasionSuccessful = $this->invasionResult['result']['success'];
        $landRatio = $this->invasionResult['result']['range'] / 100;
        $attackingForceOP = $this->invasionResult['attacker']['op'];
        $targetDP = $this->invasionResult['defender']['dp'];
        $offensiveCasualtiesPercentage = (static::CASUALTIES_OFFENSIVE_BASE_PERCENTAGE / 100);

        $offensiveUnitsLost = [];
        $totalUnitsSent = array_sum($units);
        $averageOPPerUnitSent = ($attackingForceOP / $totalUnitsSent);
        $unitsNeededToBreakTarget = $this->getUnitsNeededToBreakTarget($targetDP, $averageOPPerUnitSent, $totalUnitsSent);

        foreach ($units as $slot => $amount) {
            $fixedCasualtiesPerk = $dominion->race->getUnitPerkValueForUnitSlot($slot, 'fixed_casualties');
            if ($fixedCasualtiesPerk) {
                $fixedCasualtiesRatio = $fixedCasualtiesPerk / 100;
                $offensiveUnitsLost[$slot] = (int)rceil($amount * $fixedCasualtiesRatio);
                continue;
            }

            if ($isInvasionSuccessful) {
                $slotTotalAmountPercentage = ($amount / $totalUnitsSent);
                $unitCount = round($unitsNeededToBreakTarget * $slotTotalAmountPercentage);
            } else {
                $unitCount = $amount;
            }

            $offensiveUnitsLost[$slot] = (int)rceil($unitCount * $offensiveCasualtiesPercentage);
        }

        foreach ($offensiveUnitsLost as $slot => &$amount) {
            // Reduce amount of units to kill by further multipliers
            $unitsToKillMultiplier = $this->casualtiesCalculator->getOffensiveCasualtiesMultiplierForUnitSlot($dominion, $target, $slot, $units, $landRatio);

            if ($unitsToKillMultiplier !== 1) {
                $amount = (int)rceil($amount * $unitsToKillMultiplier);
            }

            if ($amount > 0) {
                // Actually kill the units. RIP in peace, glorious warriors ;_;7
                $dominion->{"military_unit{$slot}"} -= $amount;
                $dominion->{"stat_military_unit{$slot}_lost"} += $amount;

                $this->invasionResult['attacker']['unitsLost'][$slot] = $amount;
            }
        }
        unset($amount); // Unset var by reference from foreach loop above to prevent unintended side-effects

        $survivingUnits = $units;

        foreach ($units as $slot => $amount) {
            if (isset($offensiveUnitsLost[$slot])) {
                $survivingUnits[$slot] -= $offensiveUnitsLost[$slot];
            }
        }

        return $survivingUnits;
    }

    /**
     * Handles defensive casualties for the defending dominion.
     *
     * Defensive casualties are base 4.5% across all units that help defending.
     *
     * This scales with relative land size, and invading OP compared to
     * defending OP, up to max 6%.
     *
     * Unsuccessful invasions results in reduced defensive casualties, based on
     * the invading force's OP.
     *
     * Defensive casualties are spread out in ratio between all units that help
     * defend, including draftees. Being recently invaded reduces defensive
     * casualties: 100%, 80%, 60%, 55%, 45%, 35%.
     *
     * @param Dominion $dominion
     * @param Dominion $target
     * @return int
     */
    protected function handleDefensiveCasualties(Dominion $dominion, Dominion $target, array $units): int
    {
        if ($this->invasionResult['result']['overwhelmed'])
        {
            return 0;
        }

        $attackingForceOP = $this->invasionResult['attacker']['op'];
        $targetDP = $this->invasionResult['defender']['dp'];
        $defensiveCasualtiesPercentage = (static::CASUALTIES_DEFENSIVE_BASE_PERCENTAGE / 100);

        if ($this->invasionResult['result']['success']) {
            // Modify casualties percentage based on relative land size
            $landRatio = $this->invasionResult['result']['range'] / 100;
            $defensiveCasualtiesPercentage *= clamp($landRatio, 0.4, 1);

            // Scale casualties further with invading OP vs target DP
            $defensiveCasualtiesPercentage *= ($attackingForceOP / $targetDP);

            // Cap max casualties
            $defensiveCasualtiesPercentage = min(
                $defensiveCasualtiesPercentage,
                (static::CASUALTIES_DEFENSIVE_MAX_PERCENTAGE / 100)
            );
        } else {
            // Raze casualties scale linearly from 0% at overwhelmed to 100% at OP == DP
            $minRatio = (100 - static::OVERWHELMED_PERCENTAGE) / 100;
            $steps = (100 / static::OVERWHELMED_PERCENTAGE);
            $defensiveCasualtiesPercentage *= (($attackingForceOP / $targetDP) - $minRatio) * $steps;
        }

        // Reduce casualties if target has been hit recently
        $recentlyInvadedCount = $this->invasionResult['defender']['recentlyInvadedCount'];

        if ($recentlyInvadedCount === 1) {
            $recentInvasionModifier = 0.75;
        } elseif ($recentlyInvadedCount === 2) {
            $recentInvasionModifier = 0.5;
        } elseif ($recentlyInvadedCount >= 3) {
            $recentInvasionModifier = 0.25;
        } else {
            $recentInvasionModifier = 1;
        }

        $defensiveUnitsLost = [];

        // Draftees
        if ($dominion->getSpellPerkValue('ignore_draftees')) {
            $drafteesLost = 0;
        } else {
            $finalCasualtiesPercentage = max(
                (
                    $defensiveCasualtiesPercentage *
                    $recentInvasionModifier *
                    $this->casualtiesCalculator->getDefensiveCasualtiesMultiplierForUnitSlot($target, $dominion, null, null)
                ),
                static::CASUALTIES_DEFENSIVE_MIN_PERCENTAGE / 100
            );
            $drafteesLost = (int)rfloor($target->military_draftees * $finalCasualtiesPercentage);
        }
        if ($drafteesLost > 0) {
            $target->military_draftees -= $drafteesLost;

            $this->unitsLost += $drafteesLost; // todo: refactor
            $this->invasionResult['defender']['unitsLost']['draftees'] = $drafteesLost;
        }

        // Non-draftees
        foreach ($target->race->units as $unit) {
            if ($unit->power_defense === 0.0) {
                continue;
            }
            $unitCasualtiesPercentage = $this->casualtiesCalculator->getDefensiveCasualtiesMultiplierForUnitSlot($target, $dominion, $unit->slot, $units);
            // Check for immortal units
            if ($unitCasualtiesPercentage > 0) {
                $finalCasualtiesPercentage = max(
                    (
                        $defensiveCasualtiesPercentage *
                        $recentInvasionModifier *
                        $unitCasualtiesPercentage
                    ),
                    static::CASUALTIES_DEFENSIVE_MIN_PERCENTAGE / 100
                );
            } else {
                $finalCasualtiesPercentage = $unitCasualtiesPercentage;
            }
            $slotLost = (int)rfloor($target->{"military_unit{$unit->slot}"} * $finalCasualtiesPercentage);

            if ($slotLost > 0) {
                $defensiveUnitsLost[$unit->slot] = $slotLost;
                $this->unitsLost += $slotLost; // todo: refactor
            }
        }

        foreach ($defensiveUnitsLost as $slot => $amount) {
            $target->{"military_unit{$slot}"} -= $amount;
            $this->invasionResult['defender']['unitsLost'][$slot] = $amount;

            // Rebirth perk
            $rebirthHours = $target->race->getUnitPerkValueForUnitSlot($slot, 'rebirth');
            if ($rebirthHours) {
                $this->queueService->queueResources(
                    'invasion',
                    $target,
                    ["military_unit{$slot}" => $amount],
                    $rebirthHours
                );
            }
        }

        return $this->unitsLost;
    }

    /**
     * Handles land grabs and losses upon successful invasion.
     *
     * todo: description
     *
     * @param Dominion $dominion
     * @param Dominion $target
     */
    protected function handleLandGrabs(Dominion $dominion, Dominion $target): void
    {
        $isInvasionSuccessful = $this->invasionResult['result']['success'];

        // Nothing to grab if invasion isn't successful :^)
        if (!$isInvasionSuccessful) {
            return;
        }

        if (!isset($this->invasionResult['attacker']['landConquered'])) {
            $this->invasionResult['attacker']['landConquered'] = [];
        }

        if (!isset($this->invasionResult['attacker']['landGenerated'])) {
            $this->invasionResult['attacker']['landGenerated'] = [];
        }

        $range = $this->invasionResult['result']['range'];

        $landGrabRatio = 1;
        $bonusLandRatio = $this->militaryCalculator::LAND_GEN_RATIO;

        $acresLost = $this->militaryCalculator->getLandLost($dominion, $target);
        if ($this->isBotInvasion($dominion, $target)) {
            // Bots lose less land to other bots, while the attacker still gains the normal total as generated land
            $totalLandGained = $acresLost * (1 + $bonusLandRatio);
            $acresLost = max(1, (int) round($acresLost * MilitaryCalculator::BOT_INVASION_LAND_LOSS_RATIO));
            $bonusLandRatio = ($totalLandGained / $acresLost) - 1;
        }
        $landLossRatio = ($acresLost / $this->invasionResult['defender']['landSize']);
        $landAndBuildingsLostPerLandType = $this->landCalculator->getLandLostByLandType($target, $landLossRatio);

        $landGainedPerLandType = [];
        foreach ($landAndBuildingsLostPerLandType as $landType => $landAndBuildingsLost) {
            if (!isset($this->invasionResult['attacker']['landConquered'][$landType])) {
                $this->invasionResult['attacker']['landConquered'][$landType] = 0;
            }

            if (!isset($this->invasionResult['attacker']['landGenerated'][$landType])) {
                $this->invasionResult['attacker']['landGenerated'][$landType] = 0;
            }

            $buildingsToDestroy = $landAndBuildingsLost['buildingsToDestroy'];
            $landLost = $landAndBuildingsLost['landLost'];
            $buildingsLostForLandType = $this->buildingCalculator->getBuildingTypesToDestroy($target, $buildingsToDestroy, $landType);

            // Remove land
            $target->{"land_$landType"} -= $landLost;

            // Add discounted land for buildings destroyed
            $target->discounted_land += $buildingsToDestroy;

            // Destroy buildings
            foreach ($buildingsLostForLandType as $buildingType => $buildingsLost) {
                $builtBuildingsToDestroy = $buildingsLost['builtBuildingsToDestroy'];
                $resourceName = "building_{$buildingType}";
                $target->$resourceName -= $builtBuildingsToDestroy;

                $buildingsInQueueToRemove = $buildingsLost['buildingsInQueueToRemove'];

                if ($buildingsInQueueToRemove !== 0) {
                    $this->queueService->dequeueResource('construction', $target, $resourceName, $buildingsInQueueToRemove);
                }
            }

            $landConquered = (int)round($landLost);
            $landGenerated = (int)round($landConquered * $bonusLandRatio);

            // Repeat Invasions generate no land
            if ($this->invasionResult['attacker']['repeatInvasion']) {
                $landGenerated = 0;
            }
            $landGained = ($landConquered + $landGenerated);

            if (!isset($landGainedPerLandType[$landType])) {
                $landGainedPerLandType[$landType] = 0;
            }
            $landGainedPerLandType[$landType] += $landGained;

            $this->invasionResult['attacker']['landConquered'][$landType] += $landConquered;
            $this->invasionResult['attacker']['landGenerated'][$landType] += $landGenerated;
            $this->invasionResult['attacker']['landGained'] += $landConquered;
            $this->invasionResult['attacker']['landGained'] += $landGenerated;
        }

        $this->invasionResult['defender']['landLost'] = $acresLost;
        // Update largest hit of the round
        if ($acresLost > $dominion->round->largest_hit) {
            $dominion->round->largest_hit = $acresLost;
            $dominion->round->save();
            // Valor
            if ($dominion->round->daysInRound() > 1) {
                $valorService = app(ValorService::class);
                $valorService->awardValor($dominion, 'largest_hit');
            }
        }

        $queueData = [];
        foreach ($this->rezoneLandGained($dominion, $landGainedPerLandType) as $landType => $landGained) {
            $queueData["land_{$landType}"] = $landGained;
        }

        // Only gain discounted acres at or above prestige range
        if ($range >= 75) {
            $queueData += [
                'discounted_land' => array_sum($landGainedPerLandType)
            ];
        }

        $this->queueService->queueResources(
            'invasion',
            $dominion,
            $queueData,
            $this->invasionService->getResourceReturnHours($dominion)
        );
    }

    /**
     * Applies the attacker's land re-zoning spells to the acres gained, keyed by land type.
     *
     * Drought re-zones water into the home land type and takes precedence on water: while it
     * applies, the racial spell (Verdant Bloom, or else Erosion) re-zones every other land type.
     * Land already of a spell's land type is never counted as re-zoned.
     *
     * @param array<string, int> $landGainedPerLandType
     * @return array<string, int>
     */
    protected function rezoneLandGained(Dominion $dominion, array $landGainedPerLandType): array
    {
        $homeLandType = $dominion->race->home_land_type;
        $droughtPercentage = $dominion->getSpellPerkValue('auto_rezone_water_to_home');
        $droughtApplies = $droughtPercentage && $homeLandType !== 'water';

        if ($droughtApplies) {
            $landGainedPerLandType = $this->rezoneLand($landGainedPerLandType, ['water'], $homeLandType, $droughtPercentage, 'landDrought');
        }

        if ($dominion->getSpellPerkValue('auto_rezone_forest')) {
            $racialRezone = ['landVerdantBloom', 'forest', $dominion->getSpellPerkValue('auto_rezone_forest')];
        } elseif ($dominion->getSpellPerkValue('auto_rezone_water')) {
            $racialRezone = ['landErosion', 'water', $dominion->getSpellPerkValue('auto_rezone_water')];
        }

        if (isset($racialRezone)) {
            [$eventName, $rezoneLandType, $percentage] = $racialRezone;
            $sourceLandTypes = array_keys($landGainedPerLandType);
            if ($droughtApplies) {
                $sourceLandTypes = array_diff($sourceLandTypes, ['water']);
            }
            $landGainedPerLandType = $this->rezoneLand($landGainedPerLandType, $sourceLandTypes, $rezoneLandType, $percentage, $eventName);
        }

        return $landGainedPerLandType;
    }

    /**
     * Re-zones a percentage of the acres gained in the source land types into one land type.
     *
     * The total re-zoned is the percentage of all source acres, rounded once, so it is within
     * half an acre of exact. It is split between the source land types by largest remainder,
     * so each type is within one acre of its exact share and the parts add up to the total.
     *
     * @param array<string, int> $landGainedPerLandType
     * @param array<int, string> $sourceLandTypes
     * @return array<string, int>
     */
    protected function rezoneLand(array $landGainedPerLandType, array $sourceLandTypes, string $targetLandType, float $percentage, string $eventName): array
    {
        $exactShares = [];
        foreach (array_diff($sourceLandTypes, [$targetLandType]) as $landType) {
            if (isset($landGainedPerLandType[$landType])) {
                $exactShares[$landType] = $landGainedPerLandType[$landType] * ($percentage / 100);
            }
        }

        $acresToRezone = (int)round(round(array_sum($exactShares), 10));
        if ($acresToRezone === 0) {
            return $landGainedPerLandType;
        }

        $rezonedPerLandType = array_map('rfloor', $exactShares);
        $remainders = [];
        foreach ($exactShares as $landType => $exactShare) {
            $remainders[$landType] = $exactShare - $rezonedPerLandType[$landType];
        }
        arsort($remainders);

        $acresLeftOver = $acresToRezone - array_sum($rezonedPerLandType);
        foreach (array_slice(array_keys($remainders), 0, $acresLeftOver) as $landType) {
            $rezonedPerLandType[$landType]++;
        }

        foreach ($rezonedPerLandType as $landType => $acres) {
            $landGainedPerLandType[$landType] -= $acres;
        }
        $landGainedPerLandType[$targetLandType] = ($landGainedPerLandType[$targetLandType] ?? 0) + $acresToRezone;

        $this->invasionResult['attacker'][$eventName] = $acresToRezone;

        return $landGainedPerLandType;
    }

    protected function handleOverpopulation(Dominion $target): void
    {
        $populationCalculator = app(PopulationCalculator::class);
        $maxPopulation = $populationCalculator->getMaxPopulation($target);
        $currentPopulation = $populationCalculator->getPopulationMilitary($target);
        if ($currentPopulation > $maxPopulation) {
            $unitsToKill = $currentPopulation - $maxPopulation;
            $unitsAway = [
                1 => $this->queueService->getInvasionQueueTotalByResource($target, 'military_unit1'),
                2 => $this->queueService->getInvasionQueueTotalByResource($target, 'military_unit2'),
                3 => $this->queueService->getInvasionQueueTotalByResource($target, 'military_unit3'),
                4 => $this->queueService->getInvasionQueueTotalByResource($target, 'military_unit4')
            ];
            $totalUnitsAway = array_sum($unitsAway);
            if ($totalUnitsAway) {
                $this->invasionResult['defender']['unitsDeserted'] = [];
                for ($slot = 1; $slot <= 4; $slot++) {
                    $percentage = $unitsAway[$slot] / $totalUnitsAway;
                    if ($percentage > 0) {
                        $amount = (int)round($percentage * $unitsToKill);
                        $this->invasionResult['defender']['unitsDeserted'][$slot] = $amount;
                        $this->queueService->dequeueResource('invasion', $target, "military_unit{$slot}", $amount);
                    }
                }
            }
        }
    }

    /**
     * Handles morale changes for attacker.
     *
     * Attacker morale gets reduced by 5%, more so if they attack a target below
     * 75% range (up to 10% reduction at 40% target range).
     *
     * @param Dominion $dominion
     * @param Dominion $target
     */
    protected function handleMoraleChanges(Dominion $dominion, Dominion $target): void
    {
        $moraleChange = 5;
        $range = $this->invasionResult['result']['range'];

        // Increased morale drops for attacking weaker targets
        if ($range < 75) {
            // TODO: Simplify to += 5 - (100 - $range) / 5;
            $moraleChange -= max(round((((($range / 100) - 0.4) * 100) / 7) - 5), -5);
        }

        // Heroes
        if ($dominion->hero !== null) {
            $moraleChange += $dominion->hero->getPerkValue('invasion_morale');
        }

        $dominion->morale -= $moraleChange;
    }

    /**
     * @param Dominion $dominion
     * @param array $units
     * @param array $survivingUnits
     * @return array
     */
    protected function handleConversions(
        Dominion $dominion,
        Dominion $target,
        array $units,
        array $survivingUnits
    ): array {
        $isInvasionSuccessful = $this->invasionResult['result']['success'];
        $landRatio = min(1, $this->invasionResult['result']['range'] / 100);
        $convertedUnits = array_fill(1, 4, 0);

        // todo: might want to check for conversion unit perks here, instead of hardcoded race names
        if (
            !$isInvasionSuccessful ||
            !in_array($dominion->race->key, ['dark-elf-rework', 'lycanthrope', 'undead', 'undead-rework', 'vampire'], true)
        )
        {
            return $convertedUnits;
        }

        $conversionMultiplier = 1;
        if ($landRatio >= 0.75) {
            // No bonus conversion rate when bottom feeding
            $conversionMultiplier += $dominion->getSpellPerkMultiplier('conversion_rate');
        }
        if ($target->user_id == null && $landRatio < 0.75) {
            $conversionMultiplier += $dominion->getSpellPerkMultiplier('conversions_range');
        }

        $unitsWithConversionPerk = $dominion->race->units->filter(function ($unit) use ($dominion, $units) {
            if (!array_key_exists($unit->slot, $units) || ($units[$unit->slot] === 0)) {
                return false;
            }

            if ($unit->slot == 3 && $dominion->getSpellPerkValue('convert_werewolves')) {
                return true;
            }

            return $dominion->race->getUnitPerkValueForUnitSlot($unit->slot, 'conversion');
        });

        $unitConversionRates = $unitsWithConversionPerk->map(function ($unit) use ($dominion, $units) {
            if ($unit->slot == 3 && $dominion->getSpellPerkValue('convert_werewolves')) {
                $unitSlot = 3;
                $conversionRate = 1 / $dominion->getSpellPerkValue('convert_werewolves');
            } else {
                $perkValue = $dominion->race->getUnitPerkValueForUnitSlot($unit->slot, 'conversion');
                $unitSlot = (int)$perkValue[0];
                $conversionRate = (1 / (int)$perkValue[1]);
            }

            return [
                'convertSlot' => $unitSlot,
                'unitSlot' => $unit->slot,
                'unitPower' => $unit->power_offense, // TODO: Support units with dynamic power perks
                'conversionRate' => $conversionRate
            ];
        });

        $offensiveModifier = $this->militaryCalculator->getOffensivePowerMultiplier($dominion, $target);
        $targetDP = $this->invasionResult['defender']['dp'];

        foreach ($unitConversionRates->sortByDesc('rate') as $convertingUnit) {
            if ($targetDP <= 0) {
                continue;
            }

            $unitsNeededToBreakTarget = rceil($targetDP / ($convertingUnit['unitPower'] * $offensiveModifier));
            $convertingUnitsForSlot = min($unitsNeededToBreakTarget, $units[$convertingUnit['unitSlot']]);
            $targetDP -= ($convertingUnitsForSlot * $convertingUnit['unitPower'] * $offensiveModifier);
            $converts = $convertingUnitsForSlot * $convertingUnit['conversionRate'] * $conversionMultiplier;
            if ($landRatio < 0.75) {
                // Penalty for bottom feeding
                $converts *= (1.25 * $landRatio**2);
            }
            $convertedUnits[$convertingUnit['convertSlot']] += rfloor($converts);
        }

        // Special case for Upgrades
        foreach ($dominion->race->units as $unit) {
            $casualtiesPerkValue = $dominion->race->getUnitPerkValueForUnitSlot($unit->slot, 'upgrade_casualties');
            if ($casualtiesPerkValue && array_key_exists($unit->slot, $units) && $this->invasionResult['attacker']['unitsLost'][$unit->slot] !== 0) {
                $upgradedUnits = rfloor($this->invasionResult['attacker']['unitsLost'][$unit->slot] * $casualtiesPerkValue[1] / 100);
                $convertedUnits[$casualtiesPerkValue[0]] += $upgradedUnits;
            }
            $survivorsPerkValue = $dominion->race->getUnitPerkValueForUnitSlot($unit->slot, 'upgrade_survivors');
            if ($survivorsPerkValue && $this->invasionResult['result']['range'] >= 75 && array_key_exists($unit->slot, $survivingUnits) && $survivingUnits[$unit->slot] !== 0) {
                $upgradedUnits = rfloor($survivingUnits[$unit->slot] * $survivorsPerkValue[1] / 100);
                $convertedUnits[$unit->slot] -= $upgradedUnits;
                $convertedUnits[$survivorsPerkValue[0]] += $upgradedUnits;
            }
        }

        // Special case for Vampires
        if ($dominion->getSpellPerkValue('convert_vampires')) {
            $unitSlotFrom = 4;
            $unitSlotTo = 3;

            if (isset($units[$unitSlotFrom]) && $units[$unitSlotFrom] > 0) {
                $attackingForceOP = $this->invasionResult['attacker']['op'];
                $targetDP = $this->invasionResult['defender']['dp'];

                $totalUnitsSent = array_sum($units);
                $averageOPPerUnitSent = ($attackingForceOP / $totalUnitsSent);
                $unitsNeededToBreakTarget = $this->getUnitsNeededToBreakTarget($targetDP, $averageOPPerUnitSent, $totalUnitsSent);
                $slotTotalAmountPercentage = ($units[$unitSlotFrom] / $totalUnitsSent);
                $unitCount = round($unitsNeededToBreakTarget * $slotTotalAmountPercentage);

                $conversionRate = $dominion->getSpellPerkMultiplier('convert_vampires');
                if ($landRatio < 0.75) {
                    // Penalty for bottom feeding
                    $conversionRate = (static::CASUALTIES_OFFENSIVE_BASE_PERCENTAGE / 100);
                }
                $convertedUnits[$unitSlotTo] += rfloor($unitCount * $conversionRate);
            }
        }

        if (!isset($this->invasionResult['attacker']['conversion']) && $convertedUnits !== array_fill(1, 4, 0)) {
            $this->invasionResult['attacker']['conversion'] = $convertedUnits;
        }

        return $convertedUnits;
    }

    /**
     * Handles research point generation for attacker.
     *
     * Past day 30 of the round, RP gains by attacking goes up from 1000 and peaks at 1667 on day 50
     *
     * @param Dominion $dominion
     * @param array $units
     */
    protected function handleResearchPoints(Dominion $dominion, Dominion $target, array $units): void
    {
        // Repeat Invasions award no research points
        if ($this->invasionResult['attacker']['repeatInvasion']) {
            return;
        }

        $isInvasionSuccessful = $this->invasionResult['result']['success'];
        if ($isInvasionSuccessful) {
            $researchPointsGained = max(5 * $this->invasionResult['defender']['landLost'], static::TECH_CHANGE_BASE);

            $range = $this->invasionResult['result']['range'];
            if ($range < 60) {
                $researchPointsGained = 0;
            } elseif ($range < 75) {
                $researchPointsGained = $researchPointsGained / 2;
            } else {
                $researchPointsLost = max(2.5 * $this->invasionResult['defender']['landLost'], static::TECH_CHANGE_BASE);
                $this->queueService->dequeueResource('invasion', $target, 'resource_tech', $researchPointsLost);
                $this->invasionResult['defender']['researchPoints'] = -$researchPointsLost;
            }

            $multiplier = 1;

            // Racial Bonus
            $multiplier += $dominion->race->getPerkMultiplier('tech_production');
            $multiplier += $dominion->race->getPerkMultiplier('tech_production_invasion');

            // Wonders
            $multiplier += $dominion->getWonderPerkMultiplier('tech_production');

            // Round Perks
            $multiplier += $dominion->getRoundPerkMultiplier('tech_production');

            // Heroes
            if ($dominion->hero !== null) {
                $multiplier += $dominion->hero->getPerkMultiplier('tech_production_invasion');
            }

            $researchPointsGained *= $multiplier;

            if($researchPointsGained > 0) {
                $slowestTroopsReturnHours = $this->invasionService->getSlowestUnitReturnHours($dominion, $units);
                $this->queueService->queueResources(
                    'invasion',
                    $dominion,
                    ['resource_tech' => round($researchPointsGained)],
                    $slowestTroopsReturnHours
                );
            }

            $this->invasionResult['attacker']['researchPoints'] = round($researchPointsGained);
        }
    }

    /**
     * Handles perks that trigger on invasion.
     *
     * @param Dominion $dominion
     * @param Dominion $target
     * @param array $units
     */
    protected function handleAfterInvasionUnitPerks(Dominion $dominion, Dominion $target, array $units): void
    {
        // todo: need a refactor later to take into account more post-combat unit-perk-related stuff

        if (!$this->invasionResult['result']['success']) {
            return; // nothing to plunder on unsuccessful invasions
        }

        $unitsSentPerSlot = [];
        $plunderPlatinum = 0;
        $plunderGems = 0;
        $plunderMana = 0;
        $plunderBoats = 0;
        $salvageLumber = 0;
        $salvageOre = 0;

        // todo: inefficient to do run this code per slot. needs refactoring
        foreach ($dominion->race->units as $unit) {
            $slot = $unit->slot;

            if (!isset($units[$slot])) {
                continue;
            }

            // We have a unit with plunder!
            if ($unit->getPerkValue('plunder_platinum') != 0) {
                $plunderPlatinum += $units[$slot] * (int)$unit->getPerkValue('plunder_platinum');
            }
            if ($unit->getPerkValue('plunder_gems') != 0) {
                $plunderGems += $units[$slot] * (int)$unit->getPerkValue('plunder_gems');
            }
            if ($unit->getPerkValue('plunder_mana') != 0) {
                $plunderMana += $units[$slot] * (int)$unit->getPerkValue('plunder_mana');
            }
            if ($unit->getPerkValue('plunder_boats') != 0) {
                $plunderBoats += $units[$slot] * (float)$unit->getPerkValue('plunder_boats');
            }
            if ($unit->getPerkValue('salvage_lumber') != 0) {
                $salvageLumber += $units[$slot] * (int)$unit->getPerkValue('salvage_lumber');
            }
            if ($unit->getPerkValue('salvage_ore') != 0) {
                $salvageOre += $units[$slot] * (int)$unit->getPerkValue('salvage_ore');
            }
        }

        // We have a unit with plunder or salvage!
        if ($plunderPlatinum > 0 || $plunderGems > 0 || $plunderMana > 0 || $plunderBoats > 0 || $salvageLumber > 0 || $salvageOre > 0) {
            $productionCalculator = app(\OpenDominion\Calculators\Dominion\ProductionCalculator::class);

            $plunderPlatinum = min($plunderPlatinum, (int)rfloor(static::PLUNDER_HOURS_PLATINUM * $productionCalculator->getPlatinumProductionRaw($target)));
            $plunderGems = min($plunderGems, (int)rfloor(static::PLUNDER_HOURS_GEMS * $productionCalculator->getGemProductionRaw($target)));
            $plunderMana = min($plunderMana, (int)rfloor(static::PLUNDER_HOURS_MANA * $productionCalculator->getManaProductionRaw($target)));

            // Captured boats are taken from the target's boats at home, ignoring dock protection
            $plunderBoats = (int)min(
                rfloor($plunderBoats),
                rfloor(static::PLUNDER_HOURS_BOATS * $productionCalculator->getBoatProductionRaw($target)),
                rfloor($target->resource_boats)
            );
            if ($plunderBoats > 0) {
                $target->resource_boats -= $plunderBoats;
                $this->invasionResult['attacker']['boatsCaptured'] = $plunderBoats;
                $this->invasionResult['defender']['boatsLost'] = ($this->invasionResult['defender']['boatsLost'] ?? 0) + $plunderBoats;
            }

            if (!isset($this->invasionResult['attacker']['plunder'])) {
                $this->invasionResult['attacker']['plunder'] = [
                    'platinum' => $plunderPlatinum,
                    'gems' => $plunderGems,
                    'mana' => $plunderMana,
                ];
            }

            if (!isset($this->invasionResult['attacker']['salvage'])) {
                $this->invasionResult['attacker']['salvage'] = [
                    'lumber' => $salvageLumber,
                    'ore' => $salvageOre,
                ];
            }

            $slowestTroopsReturnHours = $this->invasionService->getSlowestUnitReturnHours($dominion, $units);
            $this->queueService->queueResources(
                'invasion',
                $dominion,
                [
                    'resource_platinum' => $plunderPlatinum,
                    'resource_gems' => $plunderGems,
                    'resource_mana' => $plunderMana,
                    'resource_boats' => $plunderBoats,
                    'resource_lumber' => $salvageLumber,
                    'resource_ore' => $salvageOre,
                ],
                $slowestTroopsReturnHours
            );
        }

        // Plague from Parasitic Hunger
        $spell = Spell::active()->firstWhere('key', 'plague');
        if ($dominion->getSpellPerkValue('spreads_plague')) {
            $this->invasionService->applySpell($dominion, $target, $spell, 9);
        }
        if ($target->getSpellPerkValue('spreads_plague')) {
            $this->invasionService->applySpell($target, $dominion, $spell, 9);
        }

        // Corruption from Infernal Command
        $spell = Spell::active()->firstWhere('key', 'corruption');
        if ($dominion->getSpellPerkValue('apply_corruption')) {
            $this->invasionService->applySpell($dominion, $dominion, $spell, $spell->duration);
        }

        // Satiated Thirst from Feast of Blood. Skipped when bottom feeding, where
        // the spell's conversion rate bonus does not apply either.
        $landRatio = min(1, $this->invasionResult['result']['range'] / 100);
        $spell = Spell::active()->firstWhere('key', 'satiated_thirst');
        if ($landRatio >= 0.75 && $dominion->getSpellPerkValue('apply_satiated_thirst')) {
            $this->invasionService->applySpell($dominion, $dominion, $spell, $spell->duration);
        }
    }

    /**
     * Handles the surviving units returning home.
     *
     * @param Dominion $dominion
     * @param array $units
     * @param array $convertedUnits
     */
    protected function handleReturningUnits(Dominion $dominion, array $units, array $convertedUnits): void
    {
        for ($slot = 1; $slot <= 4; $slot++) {
            $unitKey = "military_unit{$slot}";
            $returningAmount = 0;

            if (array_key_exists($slot, $units)) {
                $returningAmount += $units[$slot];
                $dominion->$unitKey -= $units[$slot];
            }

            if (array_key_exists($slot, $convertedUnits)) {
                $returningAmount += $convertedUnits[$slot];
            }

            if ($returningAmount === 0) {
                continue;
            }

            $this->queueService->queueResources(
                'invasion',
                $dominion,
                [$unitKey => $returningAmount],
                $this->invasionService->getUnitReturnHoursForSlot($dominion, $slot)
            );
        }
    }

    /**
     * Handles the returning boats.
     *
     * @param Dominion $dominion
     * @param Dominion $target
     * @param array $units
     */
    /**
     * Ships outfitted for war are used up: they leave now and are retired when they return,
     * bringing their cargo back with them from a successful invasion.
     */
    protected function handleShips(Dominion $dominion): void
    {
        $ships = $dominion->shipsSent;
        if ($ships <= 0) {
            return;
        }

        $returnHours = $this->shipCalculator->getReturnHours($dominion);
        $returning = ['resource_ships' => $ships];

        $this->invasionResult['attacker']['shipsSent'] = $ships;
        $this->invasionResult['attacker']['shipsOffense'] = round(
            $this->shipCalculator->getOffensivePowerMultiplier($dominion, $ships) * 100,
            2
        );

        if ($this->invasionResult['result']['success']) {
            $cargo = $this->shipCalculator->getCargo($ships);
            $returning += $cargo;
            $this->invasionResult['attacker']['shipsCargo'] = $cargo;
        }

        $dominion->resource_ships -= $ships;

        $this->queueService->queueResources('invasion', $dominion, $returning, $returnHours);
    }

    protected function handleBoats(Dominion $dominion, Dominion $target, array $units): void
    {
        $unitsTotal = 0;
        $unitsThatSinkBoats = 0;
        $unitsThatNeedsBoatsByReturnHours = [];
        // Calculate boats sent and attacker sinking perk
        foreach ($dominion->race->units as $unit) {
            if (!isset($units[$unit->slot]) || ((int)$units[$unit->slot] === 0)) {
                continue;
            }

            $unitsTotal += (int)$units[$unit->slot];

            if ($unit->getPerkValue('sink_boats_offense') != 0) {
                $unitsThatSinkBoats += (int)$units[$unit->slot];
            }

            if ($this->militaryCalculator->getUnitNeedBoats($dominion, $unit)) {
                $hours = $this->invasionService->getUnitReturnHoursForSlot($dominion, $unit->slot);

                if (!isset($unitsThatNeedsBoatsByReturnHours[$hours])) {
                    $unitsThatNeedsBoatsByReturnHours[$hours] = 0;
                }

                $unitsThatNeedsBoatsByReturnHours[$hours] += (int)$units[$unit->slot];
            }
        }
        if (!$this->invasionResult['result']['overwhelmed'] && $unitsThatSinkBoats > 0) {
            $defenderBoatsProtected = $this->militaryCalculator->getBoatsProtected($target);
            $defenderBoatsSunkPercentage = (static::BOATS_SUNK_BASE_PERCENTAGE / 100) * ($unitsThatSinkBoats / $unitsTotal);
            $targetQueuedBoats = $this->queueService->getInvasionQueueTotalByResource($target, 'resource_boats');
            $targetBoatTotal = $target->resource_boats + $targetQueuedBoats;
            $defenderBoatsSunk = (int)rfloor(max(0, $targetBoatTotal - $defenderBoatsProtected) * $defenderBoatsSunkPercentage);
            if ($defenderBoatsSunk > $targetQueuedBoats) {
                $this->queueService->dequeueResource('invasion', $target, 'boats', $targetQueuedBoats);
                $target->resource_boats -= $defenderBoatsSunk - $targetQueuedBoats;
            } else {
                $this->queueService->dequeueResource('invasion', $target, 'boats', $defenderBoatsSunk);
            }
            $this->invasionResult['defender']['boatsLost'] = $defenderBoatsSunk;
        }

        $defendingUnitsTotal = 0;
        $defendingUnitsThatSinkBoats = 0;
        $attackerBoatsLost = 0;
        // Defender sinking perk
        foreach ($target->race->units as $unit) {
            $defendingUnitsTotal += $target->{"military_unit{$unit->slot}"};
            if ($unit->getPerkValue('sink_boats_defense') != 0) {
                $defendingUnitsThatSinkBoats += $target->{"military_unit{$unit->slot}"};
            }
        }
        if ($defendingUnitsThatSinkBoats > 0) {
            $attackerBoatsSunkPercentage = (static::BOATS_SUNK_BASE_PERCENTAGE / 100) * ($defendingUnitsThatSinkBoats / $defendingUnitsTotal);
        }

        // Queue returning boats
        foreach ($unitsThatNeedsBoatsByReturnHours as $hours => $amountUnits) {
            $boatsByReturnHourGroup = (int)rfloor($amountUnits / $this->militaryCalculator->getBoatCapacity($dominion));

            $dominion->resource_boats -= $boatsByReturnHourGroup;

            if ($defendingUnitsThatSinkBoats > 0) {
                $attackerBoatsSunk = (int)rceil($boatsByReturnHourGroup * $attackerBoatsSunkPercentage);
                $attackerBoatsLost += $attackerBoatsSunk;
                $boatsByReturnHourGroup -= $attackerBoatsSunk;
            }

            $this->queueService->queueResources(
                'invasion',
                $dominion,
                ['resource_boats' => $boatsByReturnHourGroup],
                $hours
            );
        }
        if ($attackerBoatsLost > 0) {
            $this->invasionResult['attacker']['boatsLost'] = $attackerBoatsLost;
        }
    }

    /**
     * Check whether the invasion is successful.
     *
     * @param Dominion $dominion
     * @param Dominion $target
     * @param array $units
     * @return bool
     */
    protected function checkInvasionSuccess(Dominion $dominion, Dominion $target, array $units): void
    {
        $landRatio = $this->invasionResult['result']['range'] / 100;
        $attackingForceOP = $this->militaryCalculator->getOffensivePower($dominion, $target, $landRatio, $units);
        $targetDP = $this->militaryCalculator->getDefensivePowerWithTemples($dominion, $target);
        $this->invasionResult['attacker']['op'] = $attackingForceOP;
        $this->invasionResult['defender']['dp'] = $targetDP;
        $this->invasionResult['result']['success'] = $this->isSkirmish() || ($attackingForceOP > $targetDP);
    }

    /**
     * Whether both dominions are non-player dominions in the graveyard, where bots invade each other.
     */
    public function isBotInvasion(Dominion $dominion, Dominion $target): bool
    {
        return $dominion->user_id === null
            && $target->user_id === null
            && $dominion->realm->number == 0
            && $target->realm->number == 0;
    }

    protected function isSkirmish(): bool
    {
        return $this->invasionResult['result']['skirmish'] ?? false;
    }

    /**
     * Returns the units it takes to break the target, capped at the units sent for skirmishes,
     * which win without breaking the target.
     */
    protected function getUnitsNeededToBreakTarget(float $targetDP, float $averageOPPerUnitSent, int $totalUnitsSent): float
    {
        $unitsNeeded = round($targetDP / $averageOPPerUnitSent);
        if ($this->isSkirmish()) {
            return min($unitsNeeded, $totalUnitsSent);
        }

        return $unitsNeeded;
    }

    /**
     * Check whether the attackers got overwhelmed by the target's defending army.
     *
     * Overwhelmed attackers have increased casualties, while the defending
     * party has reduced casualties.
     *
     */
    protected function checkOverwhelmed(): void
    {
        // Never overwhelm on successful invasions
        $this->invasionResult['result']['overwhelmed'] = false;

        if ($this->invasionResult['result']['success']) {
            return;
        }

        $attackingForceOP = $this->invasionResult['attacker']['op'];
        $targetDP = $this->invasionResult['defender']['dp'];

        $this->invasionResult['result']['overwhelmed'] = ((1 - $attackingForceOP / $targetDP) >= (static::OVERWHELMED_PERCENTAGE / 100));
    }
}
