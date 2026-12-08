<?php

namespace OpenDominion\Calculators\Dominion;

use OpenDominion\Helpers\BuildingHelper;
use OpenDominion\Models\Dominion;
use OpenDominion\Services\Dominion\QueueService;

/**
 * Ships are readied by Shipyards and used up when outfitted for exploration or war.
 *
 * Ships away are queued as resource_ships (source 'expedition' or 'invasion') and never
 * return: the queue row expires without delivering them. Only ships at home count toward
 * the shipyard cap, so shipyards ready new ships as soon as others are sent away.
 */
class ShipCalculator
{
    /** Ships readied per shipyard per hour. */
    public const PRODUCTION_PER_SHIPYARD = 0.025;

    /** Ships each shipyard can hold at home; ships away do not count. */
    public const MAX_PER_SHIPYARD = 1;

    /** Percentage of total land in shipyards that ready ships; shipyards beyond it add nothing. */
    public const MAX_SHIPYARD_PERCENTAGE = 20;

    /** Resources each ship outfitted for war brings back from a successful invasion. */
    public const CARGO = [
        'ore' => 100,
        'lumber' => 100,
        'gems' => 50,
    ];

    /** Hours ships spend on an exploration expedition. */
    public const EXPEDITION_HOURS = 12;

    /** Hours ships outfitted for war take to return, before faster return perks. */
    public const RETURN_HOURS = 12;

    /** Offensive power gained per 1% of land in ships sent to war. */
    public const OFFENSE_PER_SHIP_PERCENT = 2;

    /** Maximum offensive power multiplier from ships. */
    public const MAX_OFFENSE = 0.40;

    /** Exploration platinum cost reduction per 1% of land in ships on expedition. */
    public const EXPLORE_DISCOUNT_PER_SHIP_PERCENT = 2;

    /** Maximum exploration platinum cost reduction from ships. */
    public const MAX_EXPLORE_DISCOUNT = 0.40;

    public function __construct(
        protected BuildingHelper $buildingHelper,
        protected LandCalculator $landCalculator,
        protected QueueService $queueService
    ) {
    }

    /**
     * Whether shipyards are enabled in the dominion's round.
     */
    public function isEnabled(Dominion $dominion): bool
    {
        return !$this->buildingHelper->isBuildingDisabledInRound('shipyard', $dominion);
    }

    /**
     * Whether ship information and actions are shown: shipyards are enabled, or the
     * dominion still has ships readied or away from a time they were.
     */
    public function showShips(Dominion $dominion): bool
    {
        return $this->isEnabled($dominion)
            || $dominion->resource_ships > 0
            || $this->getShipsAway($dominion) > 0;
    }

    /**
     * Shipyards that ready ships: those owned, up to MAX_SHIPYARD_PERCENTAGE of total land.
     */
    public function getEffectiveShipyards(Dominion $dominion): float
    {
        $maxShipyards = $this->landCalculator->getTotalLand($dominion) * static::MAX_SHIPYARD_PERCENTAGE / 100;

        return min($dominion->building_shipyard, $maxShipyards);
    }

    public function getMaxShips(Dominion $dominion): int
    {
        return (int)floor($this->getEffectiveShipyards($dominion) * static::MAX_PER_SHIPYARD);
    }

    /**
     * Whole ships at home that can be outfitted.
     */
    public function getShipsAvailable(Dominion $dominion): int
    {
        return rfloor($dominion->resource_ships);
    }

    public function getShipsOnExpedition(Dominion $dominion): int
    {
        return $this->queueService->getExpeditionQueueTotalByResource($dominion, 'resource_ships');
    }

    /**
     * Whether an expedition is still at sea; only one can be at a time.
     */
    public function hasExpeditionAtSea(Dominion $dominion): bool
    {
        return $this->getShipsOnExpedition($dominion) > 0;
    }

    public function getShipsAtWar(Dominion $dominion): int
    {
        return $this->queueService->getInvasionQueueTotalByResource($dominion, 'resource_ships');
    }

    public function getShipsAway(Dominion $dominion): int
    {
        return $this->getShipsOnExpedition($dominion) + $this->getShipsAtWar($dominion);
    }

    /**
     * Ships readied this hour, stopping at the cap of ships at home.
     */
    public function getShipsReadiedPerHour(Dominion $dominion): float
    {
        $production = $this->getEffectiveShipyards($dominion) * static::PRODUCTION_PER_SHIPYARD;
        $room = $this->getMaxShips($dominion) - $dominion->resource_ships;

        return max(0, min($production, $room));
    }

    /**
     * Offensive power multiplier from ships sent with the attack being made.
     */
    public function getOffensivePowerMultiplier(Dominion $dominion, int $ships): float
    {
        if ($ships <= 0) {
            return 0;
        }

        return $this->getOffensivePowerMultiplierForShipsPercentage($this->getShipsPercentage($dominion, $ships));
    }

    /**
     * Offensive power multiplier for ships sent as a percentage of total land.
     */
    public function getOffensivePowerMultiplierForShipsPercentage(float $shipsPercentage): float
    {
        return min(static::MAX_OFFENSE, max(0, $shipsPercentage) * static::OFFENSE_PER_SHIP_PERCENT / 100);
    }

    /**
     * Exploration platinum cost reduction from ships currently on expedition.
     */
    public function getExplorePlatinumCostReduction(Dominion $dominion): float
    {
        $shipsPercentage = $this->getShipsPercentage($dominion, $this->getShipsOnExpedition($dominion));

        return min(static::MAX_EXPLORE_DISCOUNT, $shipsPercentage * static::EXPLORE_DISCOUNT_PER_SHIP_PERCENT / 100);
    }

    /**
     * Resources brought back by ships outfitted for war, keyed by dominion attribute.
     *
     * @return array<string, int>
     */
    public function getCargo(int $ships): array
    {
        $cargo = [];
        foreach (static::CARGO as $resource => $perShip) {
            $cargo["resource_{$resource}"] = $ships * $perShip;
        }

        return $cargo;
    }

    /**
     * Hours ships outfitted for war (and their cargo) take to return.
     */
    public function getReturnHours(Dominion $dominion): int
    {
        $hours = static::RETURN_HOURS
            - $dominion->getSpellPerkValue('faster_return')
            - $dominion->getWonderPerkValue('faster_return');

        return max(1, (int)$hours);
    }

    /**
     * Ships as a percentage of the dominion's total land.
     */
    protected function getShipsPercentage(Dominion $dominion, int $ships): float
    {
        $totalLand = $this->landCalculator->getTotalLand($dominion);
        if ($totalLand <= 0) {
            return 0;
        }

        return $ships / $totalLand * 100;
    }
}
