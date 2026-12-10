<?php

namespace OpenDominion\Services\Dominion;

use OpenDominion\Calculators\Dominion\RelicCalculator;
use OpenDominion\Calculators\Dominion\ShipCalculator;
use OpenDominion\Helpers\RelicHelper;
use OpenDominion\Helpers\TreasureMapHelper;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\Relic;
use OpenDominion\Models\RelicTracking;

class RelicService
{
    public function __construct(
        protected RelicCalculator $relicCalculator,
        protected RelicHelper $relicHelper,
        protected ShipCalculator $shipCalculator,
        protected TreasureMapHelper $treasureMapHelper,
        protected TreasureMapService $treasureMapService,
    ) {
    }

    /**
     * Whether a dominion can receive a relic right now: a human dominion past the round lock
     * with a free inventory slot (unless the cap is ignored, as for treasure map rewards).
     */
    public function canReceive(Dominion $dominion, bool $ignoreInventoryCap = false): bool
    {
        if ($dominion->user_id === null) {
            return false;
        }

        if ($this->relicCalculator->isRoundLocked($dominion->round)) {
            return false;
        }

        return $ignoreInventoryCap || !$this->relicCalculator->isInventoryFull($dominion);
    }

    /**
     * Creates a relic in the dominion's inventory. Every find goes through here. Returns null
     * when the dominion can't receive one.
     *
     * A rolled rarity gets the upgrade chance. For info-op and Search finds with treasure maps
     * on, that roll grants a treasure map of the unupgraded rarity instead of a tier up: a map
     * always pays out at least one upgraded relic, so it takes the upgrade's place.
     *
     * @param string|null $rarity the rarity to grant; rolled from the finder when null
     * @param bool $ignoreInventoryCap grant even into a full inventory (treasure map rewards)
     */
    public function grant(Dominion $dominion, string $source, ?string $rarity = null, bool $ignoreInventoryCap = false): ?Relic
    {
        if (!$this->canReceive($dominion, $ignoreInventoryCap)) {
            return null;
        }

        if ($rarity === null) {
            $rarity = $this->relicCalculator->getFinderRarity($dominion);

            if (random_chance(config('relics.rarity_upgrade_chance'))) {
                if ($this->canBeTreasureMap($source)) {
                    return $this->grantTreasureMap($dominion, $source, $rarity);
                }

                $rarity = $this->relicHelper->getNextRarity($rarity);
            }
        }

        $category = Relic::CATEGORIES[array_rand(Relic::CATEGORIES)];
        $equipment = $this->relicHelper->getEquipmentOfRarity($rarity);

        $relic = new Relic();
        $relic->round_id = $dominion->round_id;
        $relic->dominion_id = $dominion->id;
        $relic->rarity = $rarity;
        $relic->source = $source;
        $relic->acquired_at = now();
        $relic->is_bound = false;
        $relic->is_listed = false;

        if ($category === Relic::CATEGORY_EQUIPMENT && !empty($equipment)) {
            $item = $equipment[array_rand($equipment)];
            $relic->category = Relic::CATEGORY_EQUIPMENT;
            $relic->item_key = $item['key'];
            $relic->name = $item['name'];
        } else {
            $category = $category === Relic::CATEGORY_EQUIPMENT ? Relic::CATEGORY_ARTIFACT : $category;
            $relic->category = $category;
            $relic->name = $this->relicHelper->generateName($category, $rarity);
        }

        $relic->save();

        return $relic;
    }

    /**
     * Whether a find from this source turns into a treasure map when its upgrade roll hits:
     * info-op and Search finds, while treasure maps are on.
     */
    public function canBeTreasureMap(string $source): bool
    {
        return $this->relicHelper->isSourceEnabled('treasure_maps')
            && in_array($source, [Relic::SOURCE_INFO_OP, Relic::SOURCE_SEARCH], true);
    }

    /**
     * Keeps a treasure hunt's rolled maps and relics until its ships return.
     *
     * @param array{value: int, maps: array<string, int>, relics: array<string, int>} $haul
     */
    public function storeTreasureHunt(Dominion $dominion, int $ships, array $haul): void
    {
        $tracking = RelicTracking::firstOrCreate(['dominion_id' => $dominion->id], ['progress' => 0]);
        $tracking->treasure_hunt = [
            'ships' => $ships,
            'value' => $haul['value'],
            'maps' => $haul['maps'],
            'relics' => $haul['relics'],
        ];
        $tracking->save();
    }

    /**
     * Grants a returning treasure hunt's maps, then its relics. Any that don't fit the inventory
     * are paid out as resources at their treasure value. Clears the stored hunt and saves the
     * dominion.
     *
     * @return array{ships: int, maps: array<int, Relic>, relics: array<int, Relic>, overflow: array<string, int>, searchStopped: bool}
     */
    public function completeTreasureHunt(Dominion $dominion): array
    {
        $result = ['ships' => 0, 'maps' => [], 'relics' => [], 'overflow' => [], 'searchStopped' => false];

        $tracking = RelicTracking::where('dominion_id', $dominion->id)->first();
        if ($tracking === null || $tracking->treasure_hunt === null) {
            return $result;
        }

        $hunt = $tracking->treasure_hunt;
        $result['ships'] = (int)($hunt['ships'] ?? 0);
        $overflowValue = 0;

        foreach ($hunt['maps'] ?? [] as $rarity => $count) {
            for ($i = 0; $i < $count; $i++) {
                if ($this->canReceive($dominion)) {
                    $result['maps'][] = $this->grantTreasureMap($dominion, Relic::SOURCE_EXPEDITION, $rarity);
                } else {
                    $overflowValue += $this->shipCalculator->getMapValue($rarity);
                }
            }
        }

        foreach ($hunt['relics'] ?? [] as $rarity => $count) {
            for ($i = 0; $i < $count; $i++) {
                $relic = $this->grant($dominion, Relic::SOURCE_EXPEDITION, $rarity);
                if ($relic !== null) {
                    $result['relics'][] = $relic;
                } else {
                    $overflowValue += $this->shipCalculator->getRelicValue($rarity);
                }
            }
        }

        $result['overflow'] = array_filter($this->shipCalculator->splitTreasureResources($overflowValue));
        foreach ($result['overflow'] as $resource => $amount) {
            $dominion->{$resource} += $amount;
        }

        $tracking->treasure_hunt = null;
        $tracking->save();

        $result['searchStopped'] = $this->stopSearchIfFull($dominion);
        $dominion->save();

        return $result;
    }

    /**
     * Creates an unstarted treasure map of the given rarity in the dominion's inventory.
     */
    public function grantTreasureMap(Dominion $dominion, string $source, string $rarity): Relic
    {
        $relic = new Relic();
        $relic->round_id = $dominion->round_id;
        $relic->dominion_id = $dominion->id;
        $relic->category = Relic::CATEGORY_TREASURE_MAP;
        $relic->name = $this->treasureMapHelper->generateName();
        $relic->rarity = $rarity;
        $relic->source = $source;
        $relic->acquired_at = now();
        $relic->is_bound = false;
        $relic->is_listed = false;
        $relic->map_state = $this->treasureMapService->generateMapState();
        $relic->save();

        return $relic;
    }

    /**
     * Rolls the chance for a find to rise one rarity tier.
     */
    public function rollUpgrade(string $rarity): string
    {
        if (random_chance(config('relics.rarity_upgrade_chance'))) {
            return $this->relicHelper->getNextRarity($rarity);
        }

        return $rarity;
    }

    /**
     * Turns Search off once the dominion's inventory is full, so it stops draining strength.
     * Returns whether it did. The caller saves the dominion.
     */
    public function stopSearchIfFull(Dominion $dominion): bool
    {
        if ($this->relicCalculator->getSearchIntensity($dominion) === 0) {
            return false;
        }

        if (!$this->relicCalculator->isInventoryFull($dominion)) {
            return false;
        }

        $this->setSearchIntensity($dominion, 0);

        return true;
    }

    public function setSearchIntensity(Dominion $dominion, int $intensity): void
    {
        $settings = $dominion->settings ?? [];
        $settings['relics']['search_intensity'] = $intensity;
        $dominion->settings = $settings;
    }

    /**
     * Rolls an info-op or info-spell find. Returns a sentence to append to the op message, or
     * an empty string when nothing was found. The caller saves the attacker.
     */
    public function attemptInfoOpFind(Dominion $attacker, Dominion $target, string $agent = 'spies'): string
    {
        if (!$this->relicHelper->isSourceEnabled('info_ops') || $target->user_id === null || $attacker->id === $target->id) {
            return '';
        }

        if (!$this->canReceive($attacker)) {
            return '';
        }

        $tracking = RelicTracking::firstOrCreate(['dominion_id' => $attacker->id], ['progress' => 0]);
        $chance = config('relics.info_ops.base_chance') + $tracking->progress * config('relics.info_ops.chance_per_miss');

        if (!random_chance(min(1.0, $chance))) {
            $tracking->increment('progress');

            return '';
        }

        $relic = $this->grant($attacker, Relic::SOURCE_INFO_OP);
        $tracking->update(['progress' => 0]);

        $message = sprintf(
            ' Your %s have also found %s: %s!',
            $agent,
            $this->relicHelper->discoveryPhrase($relic->rarity, $relic->category),
            $relic->name
        );

        if ($this->stopSearchIfFull($attacker)) {
            $message .= ' Your inventory is now full, so Search has been turned off.';
        }

        return $message;
    }

    /**
     * Rolls plunder from a successful invasion, in rounds with attack finds turned on. Rarity
     * comes from the attacker's land and spy ratio, like every other find.
     */
    public function attemptPlunder(Dominion $attacker, Dominion $target, float $range): ?Relic
    {
        if (!$this->relicHelper->isSourceEnabled('attacks') || $target->user_id === null) {
            return null;
        }

        if ($range < config('relics.plunder.min_range') || !$this->canReceive($attacker)) {
            return null;
        }

        if (!random_chance(config('relics.plunder.chance'))) {
            return null;
        }

        $relic = $this->grant($attacker, Relic::SOURCE_PLUNDER);
        $this->stopSearchIfFull($attacker);

        return $relic;
    }

    /**
     * Resolves a full Search meter at the tick: grants a relic, carries any overflow into the
     * next find, and turns Search off when set to stop after a find or when the inventory is
     * full. A meter that can't pay out stays full. Saves the dominion, unless a meter that
     * can't pay out was already held full with Search off: that changes nothing, and it
     * comes round every tick until the inventory has room.
     *
     * @return array{relic: Relic|null, searchStopped: bool}
     */
    public function completeSearch(Dominion $dominion): array
    {
        $meterMax = config('relics.search.meter_max');

        if ($dominion->relic_search_meter < $meterMax) {
            return ['relic' => null, 'searchStopped' => false];
        }

        $relic = $this->grant($dominion, Relic::SOURCE_SEARCH);
        $searchStopped = false;

        if ($relic !== null) {
            $dominion->relic_search_meter -= $meterMax;

            if ($this->relicCalculator->isSearchStopOnFind($dominion)) {
                $this->setSearchIntensity($dominion, 0);
                $searchStopped = true;
            }
        } else {
            $dominion->relic_search_meter = $meterMax;
        }

        $searchStopped = $this->stopSearchIfFull($dominion) || $searchStopped;

        if ($relic !== null || $dominion->isDirty()) {
            $dominion->save();
        }

        return ['relic' => $relic, 'searchStopped' => $searchStopped];
    }

    /**
     * Moves a relic to a new owner, as if just found: unbound, unlisted, clock reset.
     */
    public function transfer(Relic $relic, Dominion $newOwner, string $source): void
    {
        $relic->previous_owner_dominion_id = $relic->dominion_id;
        $relic->dominion_id = $newOwner->id;
        $relic->source = $source;
        $relic->acquired_at = now();
        $relic->is_bound = false;
        $relic->is_listed = false;
        $relic->save();
    }

    /**
     * Picks one relic a thief can take from the target, uniformly at random, or null.
     */
    public function pickStealable(Dominion $target): ?Relic
    {
        return $target->relics()->stealable()->inRandomOrder()->first();
    }
}
