<?php

namespace OpenDominion\Helpers;

use OpenDominion\Calculators\Dominion\ShipCalculator;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\Race;
use OpenDominion\Models\RoundPerk;

class BuildingHelper
{
    /**
     * Buildings that are off unless a round enables them with an `enable_building` round perk.
     */
    public const DISABLED_BY_DEFAULT = ['forest_haven', 'shipyard'];

    /**
     * Buildings constructed on the race's home land type rather than a fixed one.
     */
    public const HOME_LAND_BUILDINGS = ['home', 'shrine'];

    public function getBuildingTypes(): array
    {
        return [
            'home',
            'alchemy',
            'farm',
            'smithy',
            'masonry',
            'ore_mine',
            'gryphon_nest',
            'tower',
            'wizard_guild',
            'temple',
            'diamond_mine',
            'school',
            'lumberyard',
            'forest_haven',
            'factory',
            'guard_tower',
            'shrine',
            'barracks',
            'dock',
            'shipyard',
        ];
    }

    public function getBuildingName(string $buildingType): string
    {
        return ucwords(str_replace('_', ' ', $buildingType));
    }

    public function getBuildingTypesByRace(Race|null $race = null): array
    {
        $return = [
            'plain' => [
                'alchemy',
                'farm',
                'smithy',
                'masonry',
            ],
            'mountain' => [
                'ore_mine',
                'gryphon_nest',
            ],
            'swamp' => [
                'tower',
                'wizard_guild',
                'temple',
            ],
            'cavern' => [
                'diamond_mine',
                'school',
            ],
            'forest' => [
                'lumberyard',
                'forest_haven',
            ],
            'hill' => [
                'factory',
                'guard_tower',
                'barracks',
            ],
            'water' => [
                'dock',
                'shipyard',
            ],
        ];

        if ($race !== null) {
            array_unshift($return[$race->home_land_type], ...static::HOME_LAND_BUILDINGS);
        }

        return $return;
    }

    /**
     * Returns the building types a race is not allowed to construct.
     *
     * @param Race $race
     * @return string[]
     */
    public function getDisabledBuildingTypes(Race $race): array
    {
        if ($race->getPerkValue('housing_disabled')) {
            return ['home', 'barracks'];
        }

        return [];
    }

    /**
     * Whether the dominion cannot construct the building, either because of
     * its race or because the building is off in its round.
     */
    public function isBuildingDisabled(string $buildingType, Dominion $dominion): bool
    {
        return in_array($buildingType, $this->getDisabledBuildingTypes($dominion->race), true)
            || $this->isBuildingDisabledInRound($buildingType, $dominion);
    }

    public function isDisabledByDefault(string $buildingType): bool
    {
        return in_array($buildingType, static::DISABLED_BY_DEFAULT, true);
    }

    /**
     * Whether the building is off in the dominion's round. Default-off
     * buildings need an `enable_building` round perk; any building can be
     * turned off with `disable_building`, which wins over enabling.
     *
     * Unlike other round perks these also apply before the round starts, so
     * they govern starting building selection.
     */
    public function isBuildingDisabledInRound(string $buildingType, Dominion $dominion): bool
    {
        if (in_array($buildingType, $this->getRoundBuildingToggles($dominion, 'disable_building'), true)) {
            return true;
        }

        return $this->isDisabledByDefault($buildingType)
            && !in_array($buildingType, $this->getRoundBuildingToggles($dominion, 'enable_building'), true);
    }

    /**
     * Buildings the dominion can construct, grouped by land type.
     *
     * @return array<string, string[]>
     */
    public function getConstructableBuildingTypesByRace(Dominion $dominion): array
    {
        return array_map(function (array $buildingTypes) use ($dominion) {
            return array_values(array_filter($buildingTypes, function (string $buildingType) use ($dominion) {
                return !$this->isBuildingDisabled($buildingType, $dominion);
            }));
        }, $this->getBuildingTypesByRace($dominion->race));
    }

    /**
     * Building keys named by the dominion's round perks of the given key, one per perk.
     *
     * @return string[]
     */
    protected function getRoundBuildingToggles(Dominion $dominion, string $perkKey): array
    {
        $round = $dominion->round;
        if ($round === null) {
            return [];
        }

        $day = $round->daysInRound();

        return $round->perks
            ->filter(function (RoundPerk $perk) use ($perkKey, $dominion, $day) {
                return $perk->key === $perkKey
                    && $perk->matchesAlignment($dominion)
                    && $perk->isActiveOnDay($day);
            })
            ->map(function (RoundPerk $perk) {
                return trim($perk->value);
            })
            ->values()
            ->all();
    }

    /**
     * Shipyard help text, built from ShipCalculator so the numbers stay in step with the rules.
     */
    protected function getShipyardHelpString(): string
    {
        return sprintf(
            'Readies %s warships per hour, up to %s warship per shipyard, even while under construction. Limited to %s%% of your total land.<br><br>'
            . 'Warships sent with an invasion increase offensive power by %s%% per 1%% warships per acre sent, up to a maximum of %s%% at %s%% warships per acre sent.<br><br>'
            . 'Warships also plunder resources and must be readied again upon return.',
            ShipCalculator::PRODUCTION_PER_BUILDING,
            ShipCalculator::MAX_PER_BUILDING,
            ShipCalculator::MAX_SHIPYARD_PERCENTAGE,
            ShipCalculator::OFFENSE_PER_SHIP_PERCENT,
            ShipCalculator::MAX_OFFENSE * 100,
            ShipCalculator::MAX_OFFENSE * 100 / ShipCalculator::OFFENSE_PER_SHIP_PERCENT
        );
    }

    /**
     * Factory help text, with treasure ships while treasure hunts are on.
     */
    protected function getFactoryHelpString(): string
    {
        $helpString = 'Construction costs reduced by 5% per 1% owned, up to a maximum of 50% at 10% owned.<br><br>Rezoning costs reduced by 5% per 1% owned, up to a maximum of 50% at 10% owned.';

        if (config('relics.sources.treasure_hunts')) {
            $helpString .= sprintf(
                '<br><br>Readies %s treasure ships per hour, up to %s treasure ship per factory owned. Limited to %s%% of your total land.'
                . '<br><br>Treasure ships are used to hunt for treasure (from the explore page), and must be readied again upon return.',
                ShipCalculator::PRODUCTION_PER_BUILDING,
                ShipCalculator::MAX_PER_BUILDING,
                ShipCalculator::MAX_FACTORY_PERCENTAGE
            );
        }

        return $helpString;
    }

    public function getBuildingHelpString(string $buildingType): ?string
    {
        $helpStrings = [
            'home' => 'Houses 30 people.<br><br>Does not employ peasants.',
            'alchemy' => 'Produces 45 platinum per hour.',
            'farm' => 'Produces 80 bushels of food per hour.<br><br>Each person eats 0.25 of one bushel of food per hour.',
            'smithy' => 'Training cost reduced by 2% per 1% owned, up to a maximum of 36% at 18% owned.<br><br>Does not affect Gnome ore costs.',
            'masonry' => 'Increases castle bonuses by 2.75% per 1% owned.',
            'ore_mine' => 'Produces 60 ore per hour.',
            'gryphon_nest' => 'Offensive power increased by 1.6% per 1% owned, up to a maximum of 32% at 20% owned.',
            'tower' => 'Produces 25 mana per hour.',
            'wizard_guild' => 'Produces 5 mana per hour.<br><br>Each Wizard Guild increases the number of peasants protected from Fireball to 20 (from 5) for up to 6 wizards (max 120 per Guild).<br><br>Reduces damage from Lightning Bolt by 10% per 1% owned, up to a maximum of 50% at 5% owned.',
            'temple' => 'Population growth increased by 6% per 1% owned.<br><br>Enemy defensive power reduced by 1.35% per 1% owned, up to a maximum of 27% at 20% owned.',
            'diamond_mine' => 'Produces 15 gems per hour.',
            'school' => 'Produces (1 - (Schools / Total Land)) research points per hour (minimum of 0.5). Limited to 50% of your total land.',
            'lumberyard' => 'Produces 50 lumber per hour.',
            'forest_haven' => 'Produces 25 lumber per hour.<br>Protects 6.25% of your vulnerable peasant population from Fireball per 1% owned, up to a maximum of 50% at 8% owned.',
            'factory' => $this->getFactoryHelpString(),
            'guard_tower' => 'Defensive power increased by 1.6% per 1% owned, up to a maximum of 32% at 20% owned.',
            'shrine' => 'Increases hero skill bonuses and skill points gained per hero level by 40% per 1% owned, up to a maximum of 200% at 5% owned.',
            'barracks' => 'Houses 36 trained or in training military units.<br><br>Does not employ peasants or increase in capacity due to population bonuses.',
            'dock' => 'Produces 40 food per hour.<br><br>Produces 0.05 boats per hour.<br><br>Each dock prevents 2.25 of your boats from being sunk (increases by 0.05 each day of the round).',
            'shipyard' => $this->getShipyardHelpString(),
        ];

        return $helpStrings[$buildingType] ?: null;
    }

    /**
     * Suggested starting buildings for the protection building phase.
     *
     * Races that cannot build homes get the same amount as barren land instead.
     *
     * @return array<string, int> amounts keyed by building type, plus 'barren'
     */
    public function getDefaultBuildings(Dominion $dominion): array
    {
        $defaultBuildings = [
            'home' => 80,
            'farm' => 30,
            'lumberyard' => 20,
        ];

        if ($dominion->protection_type == 'quick') {
            $defaultBuildings['smithy'] = 45;
            $defaultBuildings['tower'] = 20;
        }

        $defaultBuildings['barren'] = 0;
        if ($this->isBuildingDisabled('home', $dominion)) {
            $defaultBuildings['barren'] = $defaultBuildings['home'];
            unset($defaultBuildings['home']);
        }

        return $defaultBuildings;
    }
}
