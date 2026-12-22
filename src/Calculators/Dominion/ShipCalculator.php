<?php

namespace OpenDominion\Calculators\Dominion;

use OpenDominion\Calculators\Dominion\Actions\ConstructionCalculator;
use OpenDominion\Helpers\BuildingHelper;
use OpenDominion\Helpers\RelicHelper;
use OpenDominion\Models\Dominion;
use OpenDominion\Services\Dominion\QueueService;

/**
 * Two kinds of ship, each readied by its own building and used up when sent out:
 *
 * - Warships (resource_warships) are readied by Shipyards, including those still under
 *   construction, and sent with invasions for offense and cargo. They are queued as 'invasion'
 *   and never return.
 * - Treasure ships (resource_ships) are readied by Factories and all sent at once on a treasure
 *   hunt. They are queued as 'expedition' and never return; the hunt's haul arrives with them.
 *
 * Only ships at home count toward a building's cap, so new ships are readied as soon as
 * others are sent away.
 */
class ShipCalculator
{
    /** Ships readied per shipyard or factory per hour. */
    public const PRODUCTION_PER_BUILDING = 0.025;

    /**
     * Ships each shipyard or factory can hold at home; ships away do not count. The cap rounds
     * up, so a part building capped by land still readies a whole ship: the offense bonus is
     * capped on its own, and each treasure ship's value is the factory-hours spent on it.
     */
    public const MAX_PER_BUILDING = 1;

    /** Percentage of total land in shipyards that ready warships; shipyards beyond it add nothing. */
    public const MAX_SHIPYARD_PERCENTAGE = 20;

    /** Percentage of total land in factories that ready treasure ships, the same as their construction discount. */
    public const MAX_FACTORY_PERCENTAGE = 10;

    /** Resources each warship brings back from a successful invasion. */
    public const CARGO = [
        'ore' => 30,
        'lumber' => 25,
        'gems' => 60,
    ];

    /** Hours warships (and their cargo) take to return, before faster return perks. */
    public const RETURN_HOURS = 12;

    /** Offensive power gained per 1% of land in warships sent. */
    public const OFFENSE_PER_SHIP_PERCENT = 2;

    /** Maximum offensive power multiplier from warships. */
    public const MAX_OFFENSE = 0.40;

    /** Hours treasure ships spend on a hunt; only one hunt can be at sea at a time. */
    public const HUNT_HOURS = 12;

    /**
     * Treasure value one factory earns per hour, in platinum:
     * BASE × (day + DAY_OFFSET) ÷ (raw construction cost ÷ 1000) ^ COST_EXPONENT.
     */
    public const TREASURE_VALUE_BASE = 4.2;

    public const TREASURE_VALUE_DAY_OFFSET = 2;

    public const TREASURE_VALUE_COST_EXPONENT = 1.5;

    /** A treasure map costs this many times its rarity's median relic value: it pays out about two relics. */
    public const MAP_VALUE_MULTIPLIER = 2;

    /** Treasure value per unit of each resource a hunt brings back with what's left of its value. */
    public const TREASURE_RESOURCE_VALUES = [
        'resource_ore' => 1,
        'resource_lumber' => 1,
        'resource_gems' => 3,
    ];

    public function __construct(
        protected BuildingHelper $buildingHelper,
        protected ConstructionCalculator $constructionCalculator,
        protected LandCalculator $landCalculator,
        protected QueueService $queueService,
        protected RelicHelper $relicHelper
    ) {
    }

    /**
     * Whether shipyards are enabled in the dominion's round.
     */
    public function isWarshipsEnabled(Dominion $dominion): bool
    {
        return !$this->buildingHelper->isBuildingDisabledInRound('shipyard', $dominion);
    }

    /**
     * Whether factories ready treasure ships for treasure hunts: a `treasure_hunts` round perk
     * applies to the dominion. Like building toggles it also applies before the round starts.
     */
    public function isTreasureHuntEnabled(Dominion $dominion): bool
    {
        return $dominion->getRoundTogglePerks('treasure_hunts')->isNotEmpty();
    }

    /**
     * Whether warship information and actions are shown: shipyards are enabled, or the
     * dominion still has warships readied or away from a time they were.
     */
    public function showWarships(Dominion $dominion): bool
    {
        return $this->isWarshipsEnabled($dominion)
            || $dominion->resource_warships > 0
            || $this->getWarshipsAtWar($dominion) > 0;
    }

    /**
     * Whether treasure ship information and the hunt are shown: treasure hunts are enabled, or
     * the dominion still has treasure ships readied or at sea from a time they were.
     */
    public function showTreasureShips(Dominion $dominion): bool
    {
        return $this->isTreasureHuntEnabled($dominion)
            || $dominion->resource_ships > 0
            || $this->hasHuntAtSea($dominion);
    }

    /**
     * Shipyards that ready warships: those owned or under construction, up to
     * MAX_SHIPYARD_PERCENTAGE of total land. Shipyards under construction count fully, toward
     * both warships readied and the cap at home.
     */
    public function getEffectiveShipyards(Dominion $dominion): float
    {
        $shipyards = $dominion->building_shipyard
            + $this->queueService->getConstructionQueueTotalByResource($dominion, 'building_shipyard');

        return $this->getEffectiveBuildings($dominion, $shipyards, static::MAX_SHIPYARD_PERCENTAGE);
    }

    /**
     * Factories that ready treasure ships: those owned, up to MAX_FACTORY_PERCENTAGE of total land.
     */
    public function getEffectiveFactories(Dominion $dominion): float
    {
        if (!$this->isTreasureHuntEnabled($dominion)) {
            return 0;
        }

        return $this->getEffectiveBuildings($dominion, $dominion->building_factory, static::MAX_FACTORY_PERCENTAGE);
    }

    public function getMaxWarships(Dominion $dominion): int
    {
        return $this->getMaxShips($this->getEffectiveShipyards($dominion));
    }

    public function getMaxTreasureShips(Dominion $dominion): int
    {
        return $this->getMaxShips($this->getEffectiveFactories($dominion));
    }

    /**
     * Whole warships at home that can be sent with an invasion.
     */
    public function getWarshipsAvailable(Dominion $dominion): int
    {
        return rfloor($dominion->resource_warships);
    }

    /**
     * Whole treasure ships at home; a hunt sends all of them.
     */
    public function getTreasureShipsAvailable(Dominion $dominion): int
    {
        return rfloor($dominion->resource_ships);
    }

    public function getWarshipsAtWar(Dominion $dominion): int
    {
        return $this->queueService->getInvasionQueueTotalByResource($dominion, 'resource_warships');
    }

    public function getTreasureShipsAtSea(Dominion $dominion): int
    {
        return $this->queueService->getExpeditionQueueTotalByResource($dominion, 'resource_ships');
    }

    /**
     * Whether a treasure hunt is still at sea; only one can be at a time.
     */
    public function hasHuntAtSea(Dominion $dominion): bool
    {
        return $this->getTreasureShipsAtSea($dominion) > 0;
    }

    /**
     * Hours until the hunt at sea returns, or 0 when none is.
     */
    public function getHuntHoursRemaining(Dominion $dominion): int
    {
        $row = $this->queueService->getExpeditionQueue($dominion)
            ->where('resource', 'resource_ships')
            ->sortBy('hours')
            ->first();

        return $row === null ? 0 : (int)$row->hours;
    }

    /**
     * Warships readied this hour, stopping at the cap of warships at home.
     */
    public function getWarshipsReadiedPerHour(Dominion $dominion): float
    {
        return $this->getReadiedPerHour($this->getEffectiveShipyards($dominion), $dominion->resource_warships);
    }

    /**
     * Treasure ships readied this hour, stopping at the cap of treasure ships at home.
     */
    public function getTreasureShipsReadiedPerHour(Dominion $dominion): float
    {
        return $this->getReadiedPerHour($this->getEffectiveFactories($dominion), $dominion->resource_ships);
    }

    /**
     * Offensive power multiplier from warships sent with the attack being made.
     */
    public function getOffensivePowerMultiplier(Dominion $dominion, int $warships): float
    {
        if ($warships <= 0) {
            return 0;
        }

        return $this->getOffensivePowerMultiplierForWarshipsPercentage($this->getWarshipsPercentage($dominion, $warships));
    }

    /**
     * Offensive power multiplier for warships sent as a percentage of total land.
     */
    public function getOffensivePowerMultiplierForWarshipsPercentage(float $warshipsPercentage): float
    {
        return min(static::MAX_OFFENSE, max(0, $warshipsPercentage) * static::OFFENSE_PER_SHIP_PERCENT / 100);
    }

    /**
     * The most warships a number of shipyards can hold, as a percentage of total land, capped
     * at MAX_SHIPYARD_PERCENTAGE.
     */
    public function getMaxWarshipsPercentage(float $shipyards, float $totalLand): float
    {
        if ($totalLand <= 0) {
            return 0;
        }

        return min(static::MAX_SHIPYARD_PERCENTAGE, max(0, $shipyards) * static::MAX_PER_BUILDING / $totalLand * 100);
    }

    /**
     * Resources brought back by warships, keyed by dominion attribute.
     *
     * @return array<string, int>
     */
    public function getCargo(int $warships): array
    {
        $cargo = [];
        foreach (static::CARGO as $resource => $perShip) {
            $cargo["resource_{$resource}"] = $warships * $perShip;
        }

        return $cargo;
    }

    /**
     * Hours warships (and their cargo) take to return.
     */
    public function getReturnHours(Dominion $dominion): int
    {
        $hours = static::RETURN_HOURS
            - $dominion->getSpellPerkValue('faster_return')
            - $dominion->getWonderPerkValue('faster_return');

        return max(1, (int)$hours);
    }

    /**
     * Treasure value one factory earns per hour, in platinum. Later days are worth more; a
     * costlier dominion (raw construction platinum plus lumber, before any discount) less.
     */
    public function getTreasureFactoryValue(Dominion $dominion): float
    {
        $day = $dominion->round->daysInRound();
        $cost = $this->constructionCalculator->getPlatinumCostRaw($dominion)
            + $this->constructionCalculator->getLumberCostRaw($dominion);

        $costFactor = max(0.1, $cost / 1000) ** static::TREASURE_VALUE_COST_EXPONENT;

        return static::TREASURE_VALUE_BASE * ($day + static::TREASURE_VALUE_DAY_OFFSET) / $costFactor;
    }

    /**
     * Treasure value of a hunt: each ship took 1 / PRODUCTION_PER_BUILDING factory-hours to
     * ready, and earns a factory-hour's value for each.
     */
    public function getTreasureHaulValue(Dominion $dominion, int $ships): int
    {
        if ($ships <= 0) {
            return 0;
        }

        return (int)round($ships / static::PRODUCTION_PER_BUILDING * $this->getTreasureFactoryValue($dominion));
    }

    /**
     * Budget cost of a relic: its rarity's median market value.
     */
    public function getRelicValue(string $rarity): int
    {
        $values = $this->relicHelper->getRarity($rarity);

        return (int)round(($values['min'] + $values['max']) / 2);
    }

    /**
     * Budget cost of a treasure map.
     */
    public function getMapValue(string $rarity): int
    {
        return $this->getRelicValue($rarity) * static::MAP_VALUE_MULTIPLIER;
    }

    /**
     * Spends a hunt's value on treasure, rarities taken at the finder's rarity or the highest
     * below it that still fits:
     *
     * 1. One treasure map, if one fits and treasure maps are on.
     * 2. Relics, until not even a common fits. With $rollUpgrades, each gets the usual upgrade
     *    chance: with treasure maps on a hit is a map of the same rarity instead (if one fits),
     *    otherwise a relic one tier up (if it fits).
     * 3. Whatever is left over comes back as resources.
     *
     * Without $rollUpgrades the result is what the hunt brings back when no upgrade hits.
     *
     * @return array{value: int, maps: array<string, int>, relics: array<string, int>, leftover: int}
     */
    public function spendTreasureValue(int $value, string $finderRarity, bool $rollUpgrades): array
    {
        $mapsEnabled = $this->relicHelper->isSourceEnabled('treasure_maps');
        $maps = [];
        $relics = [];
        $remaining = $value;

        if ($mapsEnabled) {
            $mapRarity = $this->getHighestFittingRarity($finderRarity, $remaining, fn (string $rarity) => $this->getMapValue($rarity));
            if ($mapRarity !== null) {
                $maps[$mapRarity] = ($maps[$mapRarity] ?? 0) + 1;
                $remaining -= $this->getMapValue($mapRarity);
            }
        }

        while (($rarity = $this->getHighestFittingRarity($finderRarity, $remaining, fn (string $rarity) => $this->getRelicValue($rarity))) !== null) {
            if ($rollUpgrades && random_chance(config('relics.rarity_upgrade_chance'))) {
                if ($mapsEnabled) {
                    if ($this->getMapValue($rarity) <= $remaining) {
                        $maps[$rarity] = ($maps[$rarity] ?? 0) + 1;
                        $remaining -= $this->getMapValue($rarity);
                        continue;
                    }
                } else {
                    $upgraded = $this->relicHelper->getNextRarity($rarity);
                    if ($this->getRelicValue($upgraded) <= $remaining) {
                        $rarity = $upgraded;
                    }
                }
            }

            $relics[$rarity] = ($relics[$rarity] ?? 0) + 1;
            $remaining -= $this->getRelicValue($rarity);
        }

        return [
            'value' => $value,
            'maps' => $maps,
            'relics' => $relics,
            'leftover' => $remaining,
        ];
    }

    /**
     * What a hunt with every treasure ship at home would bring back, before upgrade rolls.
     *
     * @return array{ships: int, value: int, finderRarity: string, maps: array<string, int>, relics: array<string, int>, leftover: int, upgradeChance: float}
     */
    public function getTreasureHaulEstimate(Dominion $dominion): array
    {
        $ships = $this->getTreasureShipsAvailable($dominion);
        $finderRarity = $this->getRelicCalculator()->getFinderRarity($dominion);

        return array_merge(
            ['ships' => $ships, 'finderRarity' => $finderRarity, 'upgradeChance' => (float)config('relics.rarity_upgrade_chance')],
            $this->spendTreasureValue($this->getTreasureHaulValue($dominion, $ships), $finderRarity, false)
        );
    }

    /**
     * Splits treasure value at random between ore, lumber and gems, each at its own value.
     *
     * @return array<string, int> amounts keyed by dominion attribute
     */
    public function splitTreasureResources(int $value): array
    {
        $resources = array_fill_keys(array_keys(static::TREASURE_RESOURCE_VALUES), 0);

        if ($value <= 0) {
            return $resources;
        }

        $weights = [];
        foreach (static::TREASURE_RESOURCE_VALUES as $resource => $unitValue) {
            $weights[$resource] = random_int(1, 100);
        }
        $totalWeight = array_sum($weights);

        foreach (static::TREASURE_RESOURCE_VALUES as $resource => $unitValue) {
            $resources[$resource] = (int)floor($value * $weights[$resource] / $totalWeight / $unitValue);
        }

        return $resources;
    }

    /**
     * The highest rarity from the finder's rarity down whose cost still fits, or null.
     *
     * @param callable(string): int $cost
     */
    protected function getHighestFittingRarity(string $finderRarity, int $remaining, callable $cost): ?string
    {
        $rarities = array_keys($this->relicHelper->getRarities());
        $index = array_search($finderRarity, $rarities, true);

        for ($i = $index; $i >= 0; $i--) {
            if ($cost($rarities[$i]) <= $remaining) {
                return $rarities[$i];
            }
        }

        return null;
    }

    /**
     * Buildings that ready ships: those owned, up to a percentage of total land.
     */
    protected function getEffectiveBuildings(Dominion $dominion, int $owned, float $maxPercentage): float
    {
        $maxBuildings = $this->landCalculator->getTotalLand($dominion) * $maxPercentage / 100;

        return min($owned, $maxBuildings);
    }

    /**
     * Ships a number of buildings can hold at home, rounded up.
     */
    protected function getMaxShips(float $buildings): int
    {
        return rceil($buildings * static::MAX_PER_BUILDING);
    }

    /**
     * Ships readied this hour by a number of buildings, stopping at their cap of ships at home.
     */
    protected function getReadiedPerHour(float $buildings, float $shipsAtHome): float
    {
        $production = $buildings * static::PRODUCTION_PER_BUILDING;
        $room = $this->getMaxShips($buildings) - $shipsAtHome;

        return max(0, min($production, $room));
    }

    /**
     * Warships as a percentage of the dominion's total land.
     */
    protected function getWarshipsPercentage(Dominion $dominion, int $warships): float
    {
        $totalLand = $this->landCalculator->getTotalLand($dominion);
        if ($totalLand <= 0) {
            return 0;
        }

        return $warships / $totalLand * 100;
    }

    /**
     * Resolved on use: RelicCalculator depends on MilitaryCalculator, which depends on this class.
     */
    protected function getRelicCalculator(): RelicCalculator
    {
        return app(RelicCalculator::class);
    }
}
