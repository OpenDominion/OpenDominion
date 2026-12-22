<?php

namespace OpenDominion\Services\Dominion;

use DB;
use OpenDominion\Calculators\Dominion\MilitaryCalculator;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\DominionSpell;
use OpenDominion\Models\Spell;
use OpenDominion\Services\Dominion\QueueService;

class InvasionService
{
    /**
     * @var int The minimum morale required to initiate an invasion
     */
    protected const MIN_MORALE = 80;

    /** @var MilitaryCalculator */
    protected $militaryCalculator;

    /** @var QueueService */
    protected $queueService;

    /**
     * InvasionService constructor.
     */
    public function __construct()
    {
        $this->militaryCalculator = app(MilitaryCalculator::class);
        $this->queueService = app(QueueService::class);
    }

    /**
     * Check if dominion is sending out at least *some* OP.
     *
     * @param Dominion $dominion
     * @param array $units
     * @return bool
     */
    public function hasAnyOP(Dominion $dominion, array $units): bool
    {
        return ($this->militaryCalculator->getOffensivePower($dominion, null, null, $units) !== 0.0);
    }

    /**
     * Check if all units being sent have positive OP.
     *
     * @param Dominion $dominion
     * @param array $units
     * @return bool
     */
    public function allUnitsHaveOP(Dominion $dominion, array $units): bool
    {
        foreach ($dominion->race->units as $unit) {
            if (!isset($units[$unit->slot]) || ((int)$units[$unit->slot] === 0)) {
                continue;
            }

            if ($unit->power_offense === 0.0) {
                return false;
            }
        }

        return true;
    }

    /**
     * Check if dominion has enough units at home to send out.
     *
     * @param Dominion $dominion
     * @param array $units
     * @return bool
     */
    public function hasEnoughUnitsAtHome(Dominion $dominion, array $units): bool
    {
        foreach ($dominion->race->units as $unit) {
            if (!isset($units[$unit->slot]) || ((int)$units[$unit->slot] === 0)) {
                continue;
            }

            if ($units[$unit->slot] > $dominion->{'military_unit' . $unit->slot}) {
                return false;
            }
        }

        return true;
    }

    /**
     * Check if dominion has enough boats to send units out.
     *
     * @param Dominion $dominion
     * @param array $units
     * @return bool
     */
    public function hasEnoughBoats(Dominion $dominion, array $units): bool
    {
        return ($dominion->resource_boats >= $this->getBoatsNeeded($dominion, $units));
    }

    /**
     * Boats needed to send units out: one for every boat capacity's worth of units that need
     * boats, a partly filled boat included.
     *
     * @param array<int, int> $units
     */
    public function getBoatsNeeded(Dominion $dominion, array $units): int
    {
        return array_sum($this->getBoatsNeededByReturnHours($dominion, $units));
    }

    /**
     * Boats needed to send units out, keyed by the hours until they return with their units.
     * Units returning at different times share boats, so the boats add up to getBoatsNeeded()
     * rather than rounding up once for each return time.
     *
     * @param array<int, int> $units
     * @return array<int, int>
     */
    public function getBoatsNeededByReturnHours(Dominion $dominion, array $units): array
    {
        $unitsThatNeedBoatsByReturnHours = [];

        foreach ($dominion->race->units as $unit) {
            if (!isset($units[$unit->slot]) || ((int)$units[$unit->slot] === 0)) {
                continue;
            }

            if (!$this->militaryCalculator->getUnitNeedBoats($dominion, $unit)) {
                continue;
            }

            $hours = $this->getUnitReturnHoursForSlot($dominion, $unit->slot);
            $unitsThatNeedBoatsByReturnHours[$hours] = ($unitsThatNeedBoatsByReturnHours[$hours] ?? 0) + (int)$units[$unit->slot];
        }

        ksort($unitsThatNeedBoatsByReturnHours);

        $boatCapacity = $this->militaryCalculator->getBoatCapacity($dominion);
        $boatsByReturnHours = [];
        $unitsCounted = 0;
        $boatsCounted = 0;

        foreach ($unitsThatNeedBoatsByReturnHours as $hours => $amountUnits) {
            $unitsCounted += $amountUnits;
            $boatsByReturnHours[$hours] = rceil($unitsCounted / $boatCapacity) - $boatsCounted;
            $boatsCounted += $boatsByReturnHours[$hours];
        }

        return $boatsByReturnHours;
    }

    /**
     * Whether anything forbids the dominion from invading at all, such as a Scion hero's
     * Disarmament.
     */
    public function canInvade(Dominion $dominion): bool
    {
        return !($dominion->hero !== null && $dominion->hero->getPerkValue('cannot_invade'));
    }

    /**
     * Check if dominion has enough morale to initiate an invasion.
     *
     */
    public function hasEnoughMorale(Dominion $dominion): bool
    {
       return ($dominion->morale >= static::MIN_MORALE);
    }

    /**
     * Check if dominion has enough defense to initiate an invasion.
     *
     * @param Dominion $dominion
     * @return bool
     */
    public function hasEnoughDefense(Dominion $dominion, array $units): bool
    {
        if ($dominion->round->daysInRound() > 1) {
            return true;
        }

        $attackingForceOP = $this->militaryCalculator->getOffensivePower($dominion, null, null, $units);
        $attackingForceDP = $this->militaryCalculator->getDefensivePower($dominion, null, null, $units, 0, true);
        if ($attackingForceDP == 0) {
            return true;
        }

        $currentHomeForcesDP = $this->militaryCalculator->getDefensivePower($dominion);
        $newHomeForcesDP = ($currentHomeForcesDP - $attackingForceDP);
        $minimumDefense = $this->militaryCalculator->getMinimumDefense($dominion);

        return ($newHomeForcesDP >= $minimumDefense);
    }

    /**
     * Check if an invasion passes the 50%-rule.
     *
     * @param Dominion $dominion
     * @param Dominion $target
     * @param array $units
     * @return bool
     */
    public function passes50PercentRule(Dominion $dominion, Dominion $target, array $units): bool
    {
        $attackingForceOP = $this->militaryCalculator->getOffensivePower($dominion, $target, null, $units);
        $defendingForceDP = $this->militaryCalculator->getDefensivePower($target, null, null, null, 0, false);

        return ($attackingForceOP > $defendingForceDP * rand(40, 60) / 100);
    }

    /**
     * Check if an invasion passes the 40%-rule.
     *
     * @param Dominion $dominion
     * @param Dominion $target
     * @param array $units
     * @return bool
     */
    public function passes40PercentRule(Dominion $dominion, Dominion|null $target, array $units): bool
    {
        $attackingForceOP = $this->militaryCalculator->getOffensivePower($dominion, $target, null, $units);
        $attackingForceDP = $this->militaryCalculator->getDefensivePower($dominion, null, null, $units, 0, true);
        if ($attackingForceDP == 0) {
            return true;
        }
        $currentHomeForcesDP = $this->militaryCalculator->getDefensivePower($dominion);

        $unitsReturning = [];
        for ($slot = 1; $slot <= 4; $slot++) {
            $unitsReturning[$slot] = $this->queueService->getInvasionQueueTotalByResource($dominion, "military_unit{$slot}");
        }

        $returningForcesDP = $this->militaryCalculator->getDefensivePower($dominion, null, null, $unitsReturning, 0, true);

        $totalDP = $currentHomeForcesDP + $returningForcesDP;

        $newHomeForcesDP = ($currentHomeForcesDP - $attackingForceDP);

        return ($newHomeForcesDP >= $totalDP * 0.40);
    }

    /**
     * Check if an invasion passes the 5:4-rule.
     *
     * @param Dominion $dominion
     * @param Dominion $target
     * @param float $landRatio
     * @param array $units
     * @param bool $rawOffense
     * @return bool
     */
    public function passes54RatioRule(Dominion $dominion, Dominion|null $target, float|null $landRatio, array $units, bool $rawOffense = false): bool
    {
        $unitsHome = [
            0 => $dominion->military_draftees,
            1 => $dominion->military_unit1 - (isset($units[1]) ? $units[1] : 0),
            2 => $dominion->military_unit2 - (isset($units[2]) ? $units[2] : 0),
            3 => $dominion->military_unit3 - (isset($units[3]) ? $units[3] : 0),
            4 => $dominion->military_unit4 - (isset($units[4]) ? $units[4] : 0)
        ];
        if ($rawOffense) {
            $attackingForceOP = $this->militaryCalculator->getOffensivePowerRaw($dominion, $target, $landRatio, $units);
        } else {
            $attackingForceOP = $this->militaryCalculator->getOffensivePower($dominion, $target, $landRatio, $units);
        }
        $newHomeForcesDP = $this->militaryCalculator->getDefensivePower($dominion, null, null, $unitsHome, 0, false, true);
        $attackingForceMaxOP = (int)rceil($newHomeForcesDP * 1.25);

        return ($attackingForceOP <= $attackingForceMaxOP);
    }

    /**
     * Returns the amount of hours a military unit (with a specific slot) takes
     * to return home after battle.
     *
     * @param Dominion $dominion
     * @param int $slot
     * @return int
     */
    public function getUnitReturnHoursForSlot(Dominion $dominion, int $slot): int
    {
        $hours = 12;

        /** @var Unit $unit */
        $unit = $dominion->race->units->filter(function ($unit) use ($slot) {
            return ($unit->slot === $slot);
        })->first();

        if ($unit->getPerkValue('faster_return') != 0) {
            $hours -= (int)$unit->getPerkValue('faster_return');
        }

        // Spells
        $hours -= (int)$dominion->getSpellPerkValue('faster_return');

        // Wonders
        $hours -= $dominion->getWonderPerkValue('faster_return');

        return $hours;
    }

    /**
     * Gets the amount of hours for the slowest unit from an array of units
     * takes to return home.
     *
     * Primarily used to bring prestige home earlier if you send only 9hr
     * attackers. (Land always takes 12 hrs)
     *
     * @param Dominion $dominion
     * @param array $units
     * @return int
     */
    public function getSlowestUnitReturnHours(Dominion $dominion, array $units): int
    {
        $hours = 0;

        foreach ($units as $slot => $amount) {
            if ($amount === 0) {
                continue;
            }

            $hoursForUnit = $this->getUnitReturnHoursForSlot($dominion, $slot);

            if ($hoursForUnit > $hours) {
                $hours = $hoursForUnit;
            }
        }

        if ($hours == 0) {
            $hours = 12;
        }

        return $hours;
    }

    /**
     * Gets the amount of hours for conquered land to return home.
     *
     * Only the wonder faster_return perk shortens this. Unit and spell
     * faster_return perks speed up units and the resources that travel with
     * them (plunder, prestige, research points), but not land.
     *
     * @param Dominion $dominion
     * @return int
     */
    public function getResourceReturnHours(Dominion $dominion) {
        $hours = 12;

        // Wonders
        $hours -= $dominion->getWonderPerkValue('faster_return');

        return $hours;
    }

    /**
     * Apply a spell to a target dominion with given duration
     *
     * @param Dominion $dominion
     * @param Dominion $target
     * @param Spell $spell
     * @param int $duration
     */
    public function applySpell(Dominion $dominion, Dominion $target, Spell $spell, $duration)
    {
        $activeSpell = $target->spells->find($spell->id);

        if ($activeSpell !== null) {
            $activeSpell->pivot->duration = $duration;
            $activeSpell->pivot->cast_by_dominion_id = $dominion->id;
            $activeSpell->pivot->save();
        } else {
            DominionSpell::create([
                'dominion_id' => $target->id,
                'spell_id' => $spell->id,
                'duration' => $duration,
                'cast_by_dominion_id' => $dominion->id,
            ]);
        }
    }
}
