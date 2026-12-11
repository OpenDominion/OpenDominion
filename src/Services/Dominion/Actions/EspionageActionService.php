<?php

namespace OpenDominion\Services\Dominion\Actions;

use DB;
use Exception;
use Illuminate\Support\Str;
use LogicException;
use OpenDominion\Calculators\Dominion\EspionageCalculator;
use OpenDominion\Calculators\Dominion\HeroCalculator;
use OpenDominion\Calculators\Dominion\ImprovementCalculator;
use OpenDominion\Calculators\Dominion\LandCalculator;
use OpenDominion\Calculators\Dominion\MilitaryCalculator;
use OpenDominion\Calculators\Dominion\OpsCalculator;
use OpenDominion\Calculators\Dominion\ProductionCalculator;
use OpenDominion\Calculators\Dominion\RangeCalculator;
use OpenDominion\Calculators\Dominion\RelicCalculator;
use OpenDominion\Calculators\Dominion\SpellCalculator;
use OpenDominion\Exceptions\GameException;
use OpenDominion\Helpers\BuildingHelper;
use OpenDominion\Helpers\EspionageHelper;
use OpenDominion\Helpers\ImprovementHelper;
use OpenDominion\Helpers\LandHelper;
use OpenDominion\Helpers\RelicHelper;
use OpenDominion\Mappers\Dominion\InfoMapper;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\InfoOp;
use OpenDominion\Models\Relic;
use OpenDominion\Services\Dominion\BountyService;
use OpenDominion\Services\Dominion\GovernmentService;
use OpenDominion\Services\Dominion\GuardMembershipService;
use OpenDominion\Services\Dominion\HistoryService;
use OpenDominion\Services\Dominion\ProtectionService;
use OpenDominion\Services\Dominion\QueueService;
use OpenDominion\Services\Dominion\RelicService;
use OpenDominion\Services\NotificationService;
use OpenDominion\Traits\DominionGuardsTrait;

class EspionageActionService
{
    use DominionGuardsTrait;

    /** @var BountyService */
    protected $bountyService;

    /** @var BuildingHelper */
    protected $buildingHelper;

    /** @var EspionageCalculator */
    protected $espionageCalculator;

    /** @var EspionageHelper */
    protected $espionageHelper;

    /** @var GovernmentService */
    protected $governmentService;

    /** @var GuardMembershipService */
    protected $guardMembershipService;

    /** @var HeroCalculator */
    protected $heroCalculator;

    /** @var ImprovementCalculator */
    protected $improvementCalculator;

    /** @var ImprovementHelper */
    protected $improvementHelper;

    /** @var InfoMapper */
    protected $infoMapper;

    /** @var LandCalculator */
    protected $landCalculator;

    /** @var LandHelper */
    protected $landHelper;

    /** @var MilitaryCalculator */
    protected $militaryCalculator;

    /** @var NotificationService */
    protected $notificationService;

    /** @var OpsCalculator */
    protected $opsCalculator;

    /** @var ProductionCalculator */
    protected $productionCalculator;

    /** @var ProtectionService */
    protected $protectionService;

    /** @var QueueService */
    protected $queueService;

    /** @var RangeCalculator */
    protected $rangeCalculator;

    /** @var SpellCalculator */
    protected $spellCalculator;

    /** @var RelicCalculator */
    protected $relicCalculator;

    /** @var RelicHelper */
    protected $relicHelper;

    /** @var RelicService */
    protected $relicService;

    /**
     * EspionageActionService constructor.
     */
    public function __construct()
    {
        $this->bountyService = app(BountyService::class);
        $this->buildingHelper = app(BuildingHelper::class);
        $this->espionageCalculator = app(EspionageCalculator::class);
        $this->espionageHelper = app(EspionageHelper::class);
        $this->governmentService = app(GovernmentService::class);
        $this->guardMembershipService = app(GuardMembershipService::class);
        $this->heroCalculator = app(HeroCalculator::class);
        $this->improvementCalculator = app(ImprovementCalculator::class);
        $this->improvementHelper = app(ImprovementHelper::class);
        $this->infoMapper = app(InfoMapper::class);
        $this->landCalculator = app(LandCalculator::class);
        $this->landHelper = app(LandHelper::class);
        $this->militaryCalculator = app(MilitaryCalculator::class);
        $this->notificationService = app(NotificationService::class);
        $this->opsCalculator = app(OpsCalculator::class);
        $this->productionCalculator = app(ProductionCalculator::class);
        $this->protectionService = app(ProtectionService::class);
        $this->queueService = app(QueueService::class);
        $this->rangeCalculator = app(RangeCalculator::class);
        $this->spellCalculator = app(SpellCalculator::class);
        $this->relicCalculator = app(RelicCalculator::class);
        $this->relicHelper = app(RelicHelper::class);
        $this->relicService = app(RelicService::class);
    }

    public const BLACK_OPS_HOURS_AFTER_ROUND_START = 24 * 3;
    public const THEFT_HOURS_AFTER_ROUND_START = 24 * 3;

    /**
     * Performs a espionage operation for $dominion, aimed at $target dominion.
     *
     * @param Dominion $dominion
     * @param string $operationKey
     * @param Dominion $target
     * @return array
     * @throws GameException
     * @throws LogicException
     */
    public function performOperation(Dominion $dominion, string $operationKey, Dominion $target): array
    {
        $this->guardLockedDominion($dominion);
        $this->guardLockedDominion($target);
        $this->guardActionsDuringTick($dominion);

        $operationInfo = $this->espionageHelper->getOperationInfo($operationKey);

        if (!$operationInfo) {
            throw new LogicException("Cannot perform unknown operation '{$operationKey}'");
        }

        if ($dominion->spy_strength < 30) {
            throw new GameException("Your spies do not have enough strength to perform {$operationInfo['name']}.");
        }

        if ($this->protectionService->isUnderProtection($dominion)) {
            throw new GameException('You cannot perform espionage operations while under protection');
        }

        if ($this->protectionService->isUnderProtection($target)) {
            throw new GameException('You cannot perform espionage operations on targets which are under protection');
        }

        if (!$this->rangeCalculator->isInRange($dominion, $target) && !in_array($target->id, $this->militaryCalculator->getRecentlyInvadedBy($dominion, 12))) {
            throw new GameException('You cannot perform espionage operations on targets outside of your range');
        }

        if ($this->espionageHelper->isResourceTheftOperation($operationKey)) {
            if ($dominion->round->start_date->diffInHours(now()) < self::THEFT_HOURS_AFTER_ROUND_START) {
                throw new GameException('You cannot perform resource theft for the first three days of the round');
            }
            if ($target->user_id == null) {
                throw new GameException('You cannot perform resource theft on bots');
            }
        } elseif ($this->espionageHelper->isHostileOperation($operationKey)) {
            if ($dominion->round->start_date->diffInHours(now()) < self::BLACK_OPS_HOURS_AFTER_ROUND_START) {
                throw new GameException('You cannot perform black ops for the first three days of the round');
            }
            if ($target->user_id == null) {
                throw new GameException('You cannot perform black ops on bots');
            }
        } elseif ($this->espionageHelper->isRelicOperation($operationKey)) {
            $relicsName = strtolower($this->relicHelper->getName(true));
            if ($this->relicCalculator->isRoundLocked($dominion->round)) {
                throw new GameException("You cannot steal {$relicsName} for the first three days of the round");
            }
            if ($target->user_id == null) {
                throw new GameException("You cannot steal {$relicsName} from bots");
            }
            if ($this->relicCalculator->isInventoryFull($dominion)) {
                throw new GameException("Your inventory is full. Sell or salvage some of your {$relicsName} first.");
            }
            if ($this->relicCalculator->isOnHighAlert($target)) {
                throw new GameException("{$target->name} is on high alert after recent thefts.");
            }
        }

        if ($dominion->round->id !== $target->round->id) {
            throw new GameException('Nice try, but you cannot perform espionage operations cross-round');
        }

        if ($dominion->realm->id === $target->realm->id) {
            throw new GameException('Nice try, but you cannot perform espionage oprations on your realmies');
        }

        $result = null;
        $bountyMessage = '';
        $xpMessage = '';

        DB::transaction(function () use ($dominion, $target, $operationKey, &$result, &$bountyMessage, &$xpMessage) {
            $xpValue = 0;
            $latestOp = $dominion->realm->infoOps()
                ->where('target_dominion_id', $target->id)
                ->where('type', $operationKey)
                ->where('latest', true)
                ->first();

            if ($this->espionageHelper->isInfoGatheringOperation($operationKey)) {
                $spyStrengthLost = 2;
                if ($this->guardMembershipService->isBlackGuardMember($dominion)) {
                    $spyStrengthLost = 1;
                }
                // Heroes
                if ($dominion->hero !== null) {
                    if (in_array($operationKey, ['land_spy', 'survey_dominion']) && $dominion->hero->getPerkValue('land_spy_strength_cost')) {
                        $spyStrengthLost = 1;
                    }
                }
                $xpValue = $spyStrengthLost;
                $result = $this->performInfoGatheringOperation($dominion, $operationKey, $target, $latestOp);
            } elseif ($this->espionageHelper->isResourceTheftOperation($operationKey)) {
                $spyStrengthLost = 5;
                $spyStrengthLost += $dominion->getSpellPerkValue('theft_strength_cost');
                $xpValue = 0;
                $result = $this->performResourceTheftOperation($dominion, $operationKey, $target);
            } elseif ($this->espionageHelper->isHostileOperation($operationKey)) {
                $spyStrengthLost = 5;
                $xpValue = $spyStrengthLost;
                $result = $this->performHostileOperation($dominion, $operationKey, $target);
                if (isset($result['damage']) && $result['damage'] == 0) {
                    $xpValue = 0;
                }
                $dominion->resetAbandonment();
            } elseif ($this->espionageHelper->isRelicOperation($operationKey)) {
                $spyStrengthLost = (int) config('relics.steal.spy_strength_cost');
                $xpValue = 0;
                $result = $this->performRelicOperation($dominion, $operationKey, $target);
            } else {
                throw new LogicException("Unknown type for espionage operation {$operationKey}");
            }

            $dominion->spy_strength -= $spyStrengthLost;

            // No XP for repeat ops
            if ($this->espionageHelper->isInfoGatheringOperation($operationKey)) {
                if ($latestOp !== null && !$latestOp->isStale()) {
                    $xpValue = 0;
                }
            }

            if ($result['success']) {
                $xpGain = 0;
                $cappedRawXp = 0;
                if ($dominion->hero && $xpValue > 0) {
                    $rawXp = $this->heroCalculator->getRawExperienceGain($dominion, $xpValue, 'spy');
                    $remainingCap = max(0, $this->heroCalculator->getDailyOpsXpCap($dominion->hero) - $dominion->daily_xp);
                    $cappedRawXp = min($rawXp, $remainingCap);
                    $xpGain = $cappedRawXp * $this->heroCalculator->getExperienceMultiplier($dominion);
                }
                $dominion->stat_espionage_success += 1;
                // Bounty result (XP here is exempt from the daily cap)
                if (isset($result['bounty']) && $result['bounty']) {
                    $bountyRewardString = '';
                    $rewards = $result['bounty'];
                    if (isset($rewards['xp']) && $rewards['xp']) {
                        $xpGain += $rewards['xp'];
                    }
                    if (isset($rewards['resource']) && isset($rewards['amount'])) {
                        $dominion->{$rewards['resource']} += $rewards['amount'];
                        $bountyRewardString = sprintf(' awarding %d %s', $rewards['amount'], dominion_attr_display($rewards['resource'], $rewards['amount']));
                    }
                    $bountyMessage = sprintf('You collected a bounty%s.', $bountyRewardString);
                }
                // Hero Experience
                if ($dominion->hero && $xpGain) {
                    $dominion->hero->experience += $xpGain;
                    $dominion->hero->save();
                    $xpMessage = sprintf(' You gain %.3g XP.', $xpGain);
                }
                if ($cappedRawXp > 0) {
                    $dominion->daily_xp += $cappedRawXp;
                }
            } else {
                $dominion->stat_espionage_failure += 1;
            }

            $dominion->save([
                'event' => HistoryService::EVENT_ACTION_PERFORM_ESPIONAGE_OPERATION,
                'action' => $operationKey,
                'target_dominion_id' => $target->id
            ]);

            if (Dominion::query()->whereKey($dominion->id)->value('spy_strength') < 25) {
                throw new GameException('Your spies have run out of strength');
            }

            $target->save([
                'event' => HistoryService::EVENT_ACTION_RECEIVE_ESPIONAGE_OPERATION,
                'action' => $operationKey,
                'source_dominion_id' => $dominion->id
            ]);
        });

        $this->rangeCalculator->checkGuardApplications($dominion, $target);

        return [
                'message' => sprintf('%s %s %s', $result['message'], $bountyMessage, $xpMessage),
                'data' => [
                    'operation' => $operationKey,
                ],
                'redirect' =>
                    $this->espionageHelper->isInfoGatheringOperation($operationKey) && $result['success']
                        ? route('dominion.op-center.show', $target->id)
                        : null,
            ] + $result;
    }

    /**
     * @param Dominion $dominion
     * @param string $operationKey
     * @param Dominion $target
     * @return array
     * @throws Exception
     */
    protected function performInfoGatheringOperation(Dominion $dominion, string $operationKey, Dominion $target, ?InfoOp $latestOp = null): array
    {
        $operationInfo = $this->espionageHelper->getOperationInfo($operationKey);

        $selfSpa = $this->militaryCalculator->getSpyRatio($dominion, 'offense');
        $targetSpa = $this->militaryCalculator->getSpyRatio($target, 'defense');

        // You need at least some positive SPA to perform espionage operations
        if ($selfSpa == 0) {
            // Don't reduce spy strength by throwing an exception here
            throw new GameException("Your spy force is too weak to perform {$operationInfo['name']}. Please train some more spies.");
        }

        $successRate = $this->opsCalculator->infoOperationSuccessChance($selfSpa, $targetSpa, $dominion->spy_strength, $target->spy_strength);

        if (!random_chance($successRate)) {
            list($unitsKilled, $unitsKilledString) = $this->handleLosses($dominion, $target, 'info');

            // Inform target that they repelled a info spy operation
            $sourceDominionId = $dominion->id;
            if ($dominion->hero !== null && $dominion->hero->getPerkValue('espionage_fails_hide_identity')) {
                if (!$target->hasSurrealPerception()) {
                    $sourceDominionId = null;
                }
            }

            $this->notificationService
                ->queueNotification('repelled_spy_op', [
                    'sourceDominionId' => $sourceDominionId,
                    'operationKey' => $operationKey,
                    'unitsKilled' => $unitsKilledString,
                ])
                ->sendNotifications($target, 'irregular_dominion');

            if ($unitsKilledString) {
                $message = sprintf(
                    'The enemy has prevented our %s attempt and managed to capture %s.',
                    $operationInfo['name'],
                    $unitsKilledString
                );
            } else {
                $message = sprintf(
                    'The enemy has prevented our %s attempt.',
                    $operationInfo['name']
                );
            }

            return [
                'success' => false,
                'message' => $message,
                'alert-type' => 'warning',
            ];
        }

        $infoOp = new InfoOp([
            'source_realm_id' => $dominion->realm->id,
            'target_realm_id' => $target->realm->id,
            'type' => $operationKey,
            'source_dominion_id' => $dominion->id,
            'target_dominion_id' => $target->id,
        ]);

        switch ($operationKey) {
            case 'barracks_spy':
                $infoOp->data = $this->infoMapper->mapMilitary($target);
                break;

            case 'castle_spy':
                $infoOp->data = $this->infoMapper->mapImprovements($target);
                break;

            case 'survey_dominion':
                $infoOp->data = $this->infoMapper->mapBuildings($target);
                break;

            case 'land_spy':
                $infoOp->data = $this->infoMapper->mapLand($target);
                break;

            default:
                throw new LogicException("Unknown info gathering operation {$operationKey}");
        }

        // Surreal Perception
        if ($target->hasSurrealPerception()) {
            $this->notificationService
                ->queueNotification('received_spy_op', [
                    'sourceDominionId' => $dominion->id,
                    'operationKey' => $operationKey,
                ])
                ->sendNotifications($target, 'irregular_dominion');
        }

        $bountyRewards = $this->bountyService->collectBounty($dominion, $target, $operationKey);

        $infoOp->save();

        $discoveryMessage = '';
        if ($latestOp === null || $latestOp->isStale()) {
            $discoveryMessage = $this->relicService->attemptInfoOpFind($dominion, $target);
        }

        return [
            'success' => true,
            'message' => 'Your spies infiltrate the target\'s dominion successfully and return with a wealth of information.' . $discoveryMessage,
            'bounty' => $bountyRewards
        ];
    }

    /**
     * @param Dominion $dominion
     * @param string $operationKey
     * @param Dominion $target
     * @return array
     * @throws Exception
     */
    protected function performResourceTheftOperation(Dominion $dominion, string $operationKey, Dominion $target): array
    {
        if ($dominion->round->hasOffensiveActionsDisabled())
        {
            throw new GameException('Theft has been disabled for the remainder of the round.');
        }

        $operationInfo = $this->espionageHelper->getOperationInfo($operationKey);

        $selfSpa = $this->militaryCalculator->getSpyRatio($dominion, 'offense');
        $targetSpa = $this->militaryCalculator->getSpyRatio($target, 'defense');

        // You need at least some positive SPA to perform espionage operations
        if ($selfSpa == 0) {
            // Don't reduce spy strength by throwing an exception here
            throw new GameException("Your spy force is too weak to perform {$operationInfo['name']}. Please train some more spies.");
        }

        $successRate = $this->opsCalculator->theftOperationSuccessChance($selfSpa, $targetSpa, $dominion->spy_strength, $target->spy_strength);

        // Spells
        $successRate += $dominion->getSpellPerkMultiplier('theft_chance');

        // Wonders
        $successRate *= (1 - $target->getWonderPerkMultiplier('enemy_espionage_chance'));

        if (!random_chance($successRate)) {
            list($unitsKilled, $unitsKilledString) = $this->handleLosses($dominion, $target, 'theft');

            // Inform target that they repelled a theft spy operation
            $sourceDominionId = $dominion->id;
            if ($dominion->hero !== null && $dominion->hero->getPerkValue('espionage_fails_hide_identity')) {
                if (!$target->hasSurrealPerception()) {
                    $sourceDominionId = null;
                }
            }

            $this->notificationService
                ->queueNotification('repelled_resource_theft', [
                    'sourceDominionId' => $sourceDominionId,
                    'operationKey' => $operationKey,
                    'unitsKilled' => $unitsKilledString,
                ])
                ->sendNotifications($target, 'irregular_dominion');

            if ($unitsKilledString) {
                $message = "The enemy has prevented our {$operationInfo['name']} attempt and managed to capture $unitsKilledString.";
            } else {
                $message = "The enemy has prevented our {$operationInfo['name']} attempt.";
            }

            return [
                'success' => false,
                'message' => $message,
                'alert-type' => 'warning',
            ];
        }

        switch ($operationKey) {
            case 'steal_platinum':
                $resource = 'platinum';
                $constraints = [
                    'target_amount' => 2,
                    'self_production' => 75,
                    'spy_carries' => 35,
                ];
                break;

            case 'steal_food':
                $resource = 'food';
                $constraints = [
                    'target_amount' => 2,
                    'self_production' => 75,
                    'spy_carries' => 50,
                ];
                break;

            case 'steal_lumber':
                $resource = 'lumber';
                $constraints = [
                    'target_amount' => 5,
                    'self_production' => 75,
                    'spy_carries' => 50,
                ];
                break;

            case 'steal_mana':
                $resource = 'mana';
                $constraints = [
                    'target_amount' => 3,
                    'self_production' => 50,
                    'spy_carries' => 50,
                ];
                break;

            case 'steal_ore':
                $resource = 'ore';
                $constraints = [
                    'target_amount' => 5,
                    'self_production' => 50,
                    'spy_carries' => 50,
                ];
                break;

            case 'steal_gems':
                $resource = 'gems';
                $constraints = [
                    'target_amount' => 5,
                    'self_production' => 100,
                    'spy_carries' => 50,
                ];
                break;

            default:
                throw new LogicException("Unknown resource theft operation {$operationKey}");
        }

        $amountStolen = $this->getResourceTheftAmount($dominion, $target, $resource, $constraints);

        $dominion->{"resource_{$resource}"} += $amountStolen;
        $dominion->{"stat_total_{$resource}_stolen"} += $amountStolen;
        $target->{"stat_total_{$resource}_stolen_from"} += $amountStolen;
        $target->{"resource_{$resource}"} -= $amountStolen;

        // Surreal Perception
        $sourceDominionId = null;
        if ($target->hasSurrealPerception()) {
            $sourceDominionId = $dominion->id;
        }

        $this->notificationService
            ->queueNotification('resource_theft', [
                'sourceDominionId' => $sourceDominionId,
                'operationKey' => $operationKey,
                'amount' => $amountStolen,
                'resource' => $resource,
            ])
            ->sendNotifications($target, 'irregular_dominion');

        return [
            'success' => true,
            'message' => sprintf(
                'Your spies infiltrate the target\'s dominion successfully and return with %s %s.',
                number_format($amountStolen),
                $resource
            ),
        ];
    }

    /**
     * Per-acre minimum that an attacker can steal even with zero raw production
     * of the resource. Lets non-producers grab a small amount instead of zero.
     */
    protected const THEFT_PER_ACRE_FLOOR = [
        'platinum' => 5,
        'food'     => 5,
        'lumber'   => 3,
        'mana'     => 2,
        'ore'      => 3,
        'gems'     => 1,
    ];

    protected function getResourceTheftAmount(
        Dominion $dominion,
        Dominion $target,
        string $resource,
        array $constraints
    ): int {
        if ($target->getSpellPerkValue('fools_gold')) {
            if ($resource === 'platinum') {
                return 0;
            }
            if ($target->getTechPerkValue('improved_fools_gold') != 0 && ($resource === 'ore' || $resource === 'lumber' || $resource === 'mana')) {
                return 0;
            }
        }

        // Limit to percentage of target's full stockpile, but never take the
        // target below its protected floor. Protection equals one hour of the
        // target's production for the resource, including modifiers and before
        // decay, so a stockpile of a single hour's production can't be stolen.
        $maxTarget = true;
        $maxUnprotected = PHP_INT_MAX;
        if ($constraints['target_amount'] > 0) {
            $stockpile       = $target->{'resource_' . $resource};
            $protectedAmount = $this->getProductionForResource($target, $resource);
            $maxTarget       = $stockpile * $constraints['target_amount'] / 100;
            $maxUnprotected  = max(0, rfloor($stockpile - $protectedAmount));
        }

        // Limit to percentage of dominion's raw production, with a per-acre
        // floor so attackers who don't produce the resource can still steal a
        // small amount.
        $maxDominion = true;
        if ($constraints['self_production'] > 0) {
            $rawProduction = $this->getRawProductionForResource($dominion, $resource);
            $productionCap = rfloor($rawProduction * $constraints['self_production'] / 100);
            $perAcreFloor  = $this->landCalculator->getTotalLand($dominion) * (self::THEFT_PER_ACRE_FLOOR[$resource] ?? 0);
            $maxDominion   = max($productionCap, $perAcreFloor);
        }

        // Limit to amount carryable by spies
        $maxCarried = true;
        if ($constraints['spy_carries'] > 0) {
            // todo: refactor raw spies calculation
            $maxCarried = $this->militaryCalculator->getSpyRatioRaw($dominion) * $this->landCalculator->getTotalLand($dominion) * $constraints['spy_carries'];
        }

        $multiplier = 1;

        // Techs
        $multiplier += $dominion->getTechPerkMultiplier('theft_gains');
        $multiplier += $target->getTechPerkMultiplier('theft_losses');

        // Spells
        $multiplier += $dominion->getSpellPerkMultiplier('theft_gains');

        // Steep penalty for stealing from a smaller target. Curve fit:
        // 87.5% range -> ~55%, 75% -> ~27%, 60% -> ~10%. Floor at 1%.
        $selfLand     = $this->landCalculator->getTotalLand($dominion);
        $targetLand   = $this->landCalculator->getTotalLand($target);
        $relativeSize = $selfLand > 0 ? min(1.0, $targetLand / $selfLand) : 1.0;
        $sizePenalty  = max($relativeSize ** 4.5, 0.01);

        $amountStolen = round(min($maxTarget, $maxDominion, $maxCarried) * $multiplier * $sizePenalty);

        return min($amountStolen, $maxUnprotected);
    }

    protected function getProductionForResource(Dominion $dominion, string $resource): int
    {
        switch ($resource) {
            case 'platinum':
                return $this->productionCalculator->getPlatinumProduction($dominion);
            case 'food':
                return $this->productionCalculator->getFoodProduction($dominion);
            case 'lumber':
                return $this->productionCalculator->getLumberProduction($dominion);
            case 'mana':
                return $this->productionCalculator->getManaProduction($dominion);
            case 'ore':
                return $this->productionCalculator->getOreProduction($dominion);
            case 'gems':
                return $this->productionCalculator->getGemProduction($dominion);
        }

        throw new LogicException("Unknown theft resource '{$resource}'");
    }

    protected function getRawProductionForResource(Dominion $dominion, string $resource): float
    {
        switch ($resource) {
            case 'platinum':
                return $this->productionCalculator->getPlatinumProductionRaw($dominion);
            case 'food':
                return $this->productionCalculator->getFoodProductionRaw($dominion);
            case 'lumber':
                return $this->productionCalculator->getLumberProductionRaw($dominion);
            case 'mana':
                return $this->productionCalculator->getManaProductionRaw($dominion);
            case 'ore':
                return $this->productionCalculator->getOreProductionRaw($dominion);
            case 'gems':
                return $this->productionCalculator->getGemProductionRaw($dominion);
        }

        throw new LogicException("Unknown theft resource '{$resource}'");
    }

    /**
     * @param Dominion $dominion
     * @param string $operationKey
     * @param Dominion $target
     * @return array
     * @throws Exception
     */
    protected function performHostileOperation(Dominion $dominion, string $operationKey, Dominion $target): array
    {
        if ($dominion->round->hasOffensiveActionsDisabled()) {
            throw new GameException('Black ops have been disabled for the remainder of the round.');
        }

        $operationInfo = $this->espionageHelper->getOperationInfo($operationKey);

        $warDeclared = $this->governmentService->isAtWar($dominion->realm, $target->realm);
        $blackGuard = $this->guardMembershipService->isBlackGuardMember($dominion) && $this->guardMembershipService->isBlackGuardMember($target);
        if ($this->espionageCalculator->isWarOperation($dominion, $operationKey)) {
            $recentlyInvaded = in_array($target->id, $this->militaryCalculator->getRecentlyInvadedBy($dominion, 12));
            if (!$warDeclared && !$recentlyInvaded) {
                if ($blackGuard) {
                    $this->guardMembershipService->checkLeaveApplication($dominion);
                } else {
                    throw new GameException("You cannot cast {$operationInfo['name']} outside of war.");
                }
            }
        }

        $selfSpa = $this->militaryCalculator->getSpyRatio($dominion, 'offense');
        $targetSpa = $this->militaryCalculator->getSpyRatio($target, 'defense');

        // You need at least some positive SPA to perform espionage operations
        if ($selfSpa == 0) {
            // Don't reduce spy strength by throwing an exception here
            throw new GameException("Your spy force is too weak to perform {$operationInfo['name']}. Please train some more spies.");
        }

        $successRate = $this->opsCalculator->blackOperationSuccessChance($selfSpa, $targetSpa, $dominion->spy_strength, $target->spy_strength);

        // Spells
        $successRate -= ($target->getSpellPerkValue('enemy_espionage_chance') / 100);

        // Wonders
        $successRate *= (1 - $target->getWonderPerkMultiplier('enemy_espionage_chance'));

        if (!random_chance($successRate)) {
            list($unitsKilled, $unitsKilledString) = $this->handleLosses($dominion, $target, 'hostile');

            // Inform target that they repelled a hostile spy operation
            $sourceDominionId = $dominion->id;
            if ($dominion->hero !== null && $dominion->hero->getPerkValue('espionage_fails_hide_identity')) {
                if (!$target->hasSurrealPerception()) {
                    $sourceDominionId = null;
                }
            }

            $this->notificationService
                ->queueNotification('repelled_spy_op', [
                    'sourceDominionId' => $sourceDominionId,
                    'operationKey' => $operationKey,
                    'unitsKilled' => $unitsKilledString,
                ])
                ->sendNotifications($target, 'irregular_dominion');

            if ($unitsKilledString) {
                $message = sprintf(
                    'The enemy has prevented our %s attempt and managed to capture %s.',
                    $operationInfo['name'],
                    $unitsKilledString
                );
            } else {
                $message = sprintf(
                    'The enemy has prevented our %s attempt.',
                    $operationInfo['name']
                );
            }

            return [
                'success' => false,
                'message' => $message,
                'alert-type' => 'warning',
            ];
        }

        $damageDealt = [];
        $totalDamage = 0;
        $baseDamage = (isset($operationInfo['percentage']) ? $operationInfo['percentage'] : 1) / 100;
        $baseDamageReductionMultiplier = 0;

        // Techs
        $baseDamageReductionMultiplier -= $target->getTechPerkMultiplier("enemy_{$operationInfo['key']}_damage");
        if ($dominion->hero !== null) {
            $baseDamageReductionMultiplier -= $dominion->hero->getPerkMultiplier("{$operationInfo['key']}_damage");
        }

        // Wonders
        $wonderDamagePerk = $target->getWonderPerkMultiplier("enemy_{$operationKey}_damage");
        if ($wonderDamagePerk == -1) {
            // Special case for damage immunity
            $baseDamage = 0;
        } else {
            $baseDamageReductionMultiplier -= $wonderDamagePerk;
        }

        // Assassinate Wizards damage reduction from Forest Havens
        if ($operationKey == 'assassinate_wizards') {
            $forestHavenAssassinateWizardReduction = 10;
            $forestHavenAssassinateWizardReductionMax = 50;
            $damageMultiplier = min(
                (($target->building_forest_haven / $this->landCalculator->getTotalLand($target)) * $forestHavenAssassinateWizardReduction),
                ($forestHavenAssassinateWizardReductionMax / 100)
            );
            $baseDamageReductionMultiplier += $damageMultiplier;
        }

        // Cap damage reduction at 80%
        $baseDamage *= (1 - min(0.8, $baseDamageReductionMultiplier));

        if (isset($operationInfo['attrs'])) {
            foreach ($operationInfo['attrs'] as $attr) {
                $damage = $target->{$attr} * $baseDamage;

                // Damage reduction from Docks / Harbor
                if ($attr == 'resource_boats') {
                    $boatsProtected = $this->militaryCalculator->getBoatsProtected($target);
                    $damage = max(0, rfloor($target->{$attr}) - $boatsProtected) * $baseDamage;
                }

                // Check for immortal wizards
                if ($attr == 'military_wizards' && $target->race->getPerkValue('immortal_wizards') != 0) {
                    $damage = 0;
                }

                if ($attr == 'wizard_strength') {
                    // Min damage for Magic Snare
                    $damage = max($damage, 1.5);
                    if ($damage > $target->{$attr}) {
                        $damage = max(0, $target->{$attr});
                    }
                    $actualDamage = $damage;
                    $target->{$attr} -= $damage;
                    $damage = rfloor($target->{$attr}) - rfloor($target->{$attr} - $damage);
                } elseif ($attr == 'chaos') {
                    // Flat, inverted damage
                    $damage = ($baseDamage * 100);
                    $bonusDamage = min(rand(2/3 * $damage, 4/3 * $damage), $dominion->{$attr});
                    $damage += $bonusDamage;
                    $actualDamage = $damage;
                    $target->{$attr} += $damage;
                    $dominion->{$attr} -= $bonusDamage;
                } else {
                    // Rounded up for all other damage types
                    $damage = rceil($damage);
                    $actualDamage = $damage;
                    $target->{$attr} -= $damage;
                }

                $totalDamage += $actualDamage;
                $damageDealt[] = sprintf('%.3g %s', $actualDamage, dominion_attr_display($attr, $actualDamage));

                // Update statistics
                if (isset($dominion->{"stat_{$operationInfo['key']}_damage"})) {
                    $dominion->{"stat_{$operationInfo['key']}_damage"} += $damage;
                    $target->{"stat_{$operationInfo['key']}_damage_received"} += $damage;
                }
            }
        }

        $warRewardsString = '';
        if ($totalDamage > 0 && (
            $this->espionageCalculator->isWarOperation($dominion, $operationKey) ||
            ($this->espionageCalculator->isBlackOperation($dominion, $operationKey) && ($warDeclared || $blackGuard))
        )) {
            $results = $this->handleWarResults($dominion, $target, $operationKey);
            $warRewardsString = $results['warRewards'];
            if ($results['damageDealt'] !== '') {
                $damageDealt[] = $results['damageDealt'];
            }
        }

        // Surreal Perception
        $sourceDominionId = null;
        if ($target->hasSurrealPerception()) {
            $sourceDominionId = $dominion->id;
        }

        $damageString = generate_sentence_from_array($damageDealt);

        $this->notificationService
            ->queueNotification('received_spy_op', [
                'sourceDominionId' => $sourceDominionId,
                'operationKey' => $operationKey,
                'damageString' => $damageString,
            ])
            ->sendNotifications($target, 'irregular_dominion');

        $verb = 'they lost';
        if ($operationKey == 'incite_chaos') {
            $verb = 'causing';
        }

        return [
            'success' => true,
            'message' => sprintf(
                'Your spies infiltrate the target\'s dominion successfully, %s %s. %s',
                $verb,
                $damageString,
                $warRewardsString
            ),
            'damage' => $totalDamage,
        ];
    }

    /**
     * Steal Relic: a theft roll that, on success, takes one random unbound relic from the
     * target. The thief's checks that cost nothing happen in performOperation().
     *
     * @throws GameException
     */
    protected function performRelicOperation(Dominion $dominion, string $operationKey, Dominion $target): array
    {
        if ($dominion->round->hasOffensiveActionsDisabled()) {
            throw new GameException('Theft has been disabled for the remainder of the round.');
        }

        $operationInfo = $this->espionageHelper->getOperationInfo($operationKey);

        $selfSpa = $this->militaryCalculator->getSpyRatio($dominion, 'offense');
        $targetSpa = $this->militaryCalculator->getSpyRatio($target, 'defense');

        // You need at least some positive SPA to perform espionage operations
        if ($selfSpa == 0) {
            // Don't reduce spy strength by throwing an exception here
            throw new GameException("Your spy force is too weak to perform {$operationInfo['name']}. Please train some more spies.");
        }

        $successRate = $this->opsCalculator->theftOperationSuccessChance($selfSpa, $targetSpa, $dominion->spy_strength, $target->spy_strength);

        // Spells
        $successRate += $dominion->getSpellPerkMultiplier('theft_chance');

        // Wonders
        $successRate *= (1 - $target->getWonderPerkMultiplier('enemy_espionage_chance'));

        if (!random_chance($successRate)) {
            list($unitsKilled, $unitsKilledString) = $this->handleLosses($dominion, $target, 'theft');

            $sourceDominionId = $dominion->id;
            if ($dominion->hero !== null && $dominion->hero->getPerkValue('espionage_fails_hide_identity')) {
                if (!$target->hasSurrealPerception()) {
                    $sourceDominionId = null;
                }
            }

            $this->notificationService
                ->queueNotification('repelled_relic_theft', [
                    'sourceDominionId' => $sourceDominionId,
                    'unitsKilled' => $unitsKilledString,
                ])
                ->sendNotifications($target, 'irregular_dominion');

            if ($unitsKilledString) {
                $message = "The enemy has prevented our {$operationInfo['name']} attempt and managed to capture $unitsKilledString.";
            } else {
                $message = "The enemy has prevented our {$operationInfo['name']} attempt.";
            }

            return [
                'success' => false,
                'message' => $message,
                'alert-type' => 'warning',
            ];
        }

        $sourceDominionId = $target->hasSurrealPerception() ? $dominion->id : null;
        $relic = $this->relicService->pickStealable($target);

        if ($relic === null) {
            $this->notificationService
                ->queueNotification('relic_break_in', [
                    'sourceDominionId' => $sourceDominionId,
                ])
                ->sendNotifications($target, 'irregular_dominion');

            return [
                'success' => true,
                'message' => 'Your spies infiltrate the target\'s dominion successfully, but find nothing worth taking.',
                'alert-type' => 'warning',
            ];
        }

        $this->relicService->transfer($relic, $dominion, Relic::SOURCE_STOLEN);

        $this->notificationService
            ->queueNotification('relic_stolen', [
                'sourceDominionId' => $sourceDominionId,
                'relicName' => $relic->name,
                'rarity' => $relic->rarity,
            ])
            ->sendNotifications($target, 'irregular_dominion');

        $message = sprintf(
            'Your spies infiltrate the target\'s dominion successfully and return with %s: %s.',
            $this->relicHelper->discoveryPhrase($relic->rarity, $relic->category),
            $relic->name
        );

        if ($this->relicService->stopSearchIfFull($dominion)) {
            $message .= ' Your inventory is now full, so Search has been turned off.';
        }

        return [
            'success' => true,
            'message' => $message,
        ];
    }

    /**
     * @param Dominion $dominion
     * @param Dominion $target
     * @param string $type
     * @return array
     * @throws Exception
     */
    protected function handleLosses(Dominion $dominion, Dominion $target, string $type): array
    {
        $spiesKilledPercentage = $this->opsCalculator->getSpyLosses($dominion, $target, $type);
        $assassinsKilledPercentage = $this->opsCalculator->getAssassinLosses($dominion, $target, $type);
        // Cap losses by land size
        $totalLand = $this->landCalculator->getTotalLand($dominion);
        if ($type == 'info') {
            $spiesKilledCap = $totalLand * 0.006;
            $assassinsKilledCap = $totalLand * 0.003;
            $unitsKilledCap = $totalLand * 0.003;
        } else {
            $spiesKilledCap = $totalLand * 0.02;
            $assassinsKilledCap = $totalLand * 0.01;
            $unitsKilledCap = $totalLand * 0.01;
        }

        $spiesKilledModifier = 1;
        // Losses re-queued in Black Guard
        $blackGuard = $this->guardMembershipService->isBlackGuardMember($dominion) && $this->guardMembershipService->isBlackGuardMember($target);

        $unitsKilled = [];
        $spiesKilled = (int)rfloor($dominion->military_spies * $spiesKilledPercentage);
        $spiesKilled = round(min($spiesKilled, $spiesKilledCap) * $spiesKilledModifier);
        $assassinsKilled = (int)rfloor($dominion->military_assassins * $assassinsKilledPercentage);
        $assassinsKilled = round(min($assassinsKilled, $assassinsKilledCap) * $spiesKilledModifier);
        $spiesReturned = 0;
        $assassinsReturned = 0;

        if ($spiesKilled > 0) {
            $unitsKilled['spies'] = $spiesKilled;
            $dominion->military_spies -= $spiesKilled;
            if ($blackGuard && $spiesKilled > 1) {
                $spiesReturned = rfloor(0.75 * $spiesKilled);
                $this->queueService->queueResources('training', $dominion, ['military_spies' => $spiesReturned]);
            }
        }

        if ($assassinsKilled > 0) {
            $unitsKilled['assassins'] = $assassinsKilled;
            $dominion->military_assassins -= $assassinsKilled;
            if ($assassinsKilled > 1) {
                if ($blackGuard) {
                    $assassinsReturned = rfloor(0.75 * $assassinsKilled);
                    $this->queueService->queueResources('training', $dominion, ['military_assassins' => $assassinsReturned]);
                } else {
                    $assassinsReturned = rfloor(0.50 * $assassinsKilled);
                    $this->queueService->queueResources('training', $dominion, ['military_spies' => $assassinsReturned]);
                }
            }
        }

        foreach ($dominion->race->units as $unit) {
            if ($unit->getPerkValue('counts_as_spy')) {
                $unitKilledMultiplier = ((float)$unit->getPerkValue('counts_as_spy') / 2) * $spiesKilledPercentage;
                $unitKilled = (int)rfloor($dominion->{"military_unit{$unit->slot}"} * $unitKilledMultiplier);
                $unitKilled = round(min($unitKilled, $unitsKilledCap) * $spiesKilledModifier);
                if ($unitKilled > 0) {
                    $unitsKilled[strtolower($unit->name)] = $unitKilled;
                    $dominion->{"military_unit{$unit->slot}"} -= $unitKilled;
                    if ($blackGuard && $unitKilled > 1) {
                        $this->queueService->queueResources('training', $dominion, ["military_unit{$unit->slot}" => rfloor(0.75 * $unitKilled)]);
                    }
                }
            }
        }

        $target->stat_spies_executed += array_sum($unitsKilled);
        $dominion->stat_spies_lost += array_sum($unitsKilled);

        // Special Case for Succubus: only spies lost for good (not re-queued) can be charmed
        if ($target->race->key == 'demon') {
            $nonUnitSpiesKilled = ($spiesKilled - $spiesReturned) + ($assassinsKilled - $assassinsReturned);
            if ($nonUnitSpiesKilled > 0) {
                $totalUnits = 0;
                $unitsWithCharm = 0;
                foreach ($target->race->units as $unit) {
                    $totalUnits += $target->{"military_unit{$unit->slot}"};
                    if ($unit->getPerkValue('charm_spies')) {
                        $unitsWithCharm += $target->{"military_unit{$unit->slot}"};
                    }
                }
                $charmPercentage = $unitsWithCharm / $totalUnits;
                $unitsCharmed = ($nonUnitSpiesKilled * $charmPercentage) + $target->racial_value;
                $target->military_spies += rfloor($unitsCharmed);
                $target->racial_value = fmod($unitsCharmed, 1);
                $target->stat_spies_charmed += rfloor($unitsCharmed);
            }
        }

        $unitsKilledStringParts = [];
        foreach ($unitsKilled as $name => $amount) {
            $amountLabel = number_format($amount);
            $unitLabel = Str::plural(Str::singular($name), $amount);
            $unitsKilledStringParts[] = "{$amountLabel} {$unitLabel}";
        }
        $unitsKilledString = generate_sentence_from_array($unitsKilledStringParts);

        return [$unitsKilled, $unitsKilledString];
    }

    /**
     * @param Dominion $dominion
     * @param Dominion $target
     * @param string $operationKey
     * @param float $modifier
     * @return array
     * @throws Exception
     */
    protected function handleWarResults(Dominion $dominion, Dominion $target, string $operationKey, float $modifier = 1): array
    {
        $damageDealtString = '';
        $warRewardsString = '';

        // Resilience Gains
        if ($operationKey == 'magic_snare') {
            $resilienceGain = $this->opsCalculator->getResilienceGain($target);
        } else {
            $resilienceGain = 0;
        }
        $target->resilience += $resilienceGain;

        // Mastery Gains
        $masteryGain = $this->opsCalculator->getMasteryChange($dominion, $target, 'spy');
        $dominion->spy_mastery += $masteryGain;

        // Mastery Loss
        $masteryLoss = min($this->opsCalculator->getMasteryChange($dominion, $target, 'spy', true), $target->spy_mastery);
        $target->spy_mastery -= $masteryLoss;

        $warRewardsString = "You gained {$masteryGain} spy mastery.";
        if ($masteryLoss > 0) {
            $damageDealtString = "{$masteryLoss} spy mastery";
        }

        return [
            'damageDealt' => $damageDealtString,
            'warRewards' => $warRewardsString,
        ];
    }
}
