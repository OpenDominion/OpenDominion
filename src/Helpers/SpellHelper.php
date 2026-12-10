<?php

namespace OpenDominion\Helpers;

use Cache;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\Race;
use OpenDominion\Models\Spell;
use OpenDominion\Models\SpellPerkType;

class SpellHelper
{
    private const REVELATION_SPELL_ATTRIBUTES = ['dominion_id', 'spell_id', 'spell', 'duration', 'created_at', 'updated_at'];

    /**
     * Perk types that contribute to the offense section of the military calculator.
     *
     * @var string[]
     */
    public const OFFENSE_PERK_TYPES = ['offense', 'offense_from_barren_land', 'offense_from_spell', 'offense_unit1'];

    /**
     * Whether a spell is a net gain to offensive power.
     *
     * The offense section of the military calculator shows the worst case for the
     * defender, so bonuses default to on and penalties default to off.
     *
     * @param Spell $spell
     * @return bool
     */
    public function increasesOffense(Spell $spell): bool
    {
        foreach (static::OFFENSE_PERK_TYPES as $perkType) {
            if ($spell->getPerkValue($perkType) > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns spell by key its key.
     *
     * @param string $key
     * @return Spell
     */
    public function getSpellByKey(string $key): ?Spell
    {
        return $this->getAllSpells()->firstWhere('key', $key);
    }

    /**
     * Returns all spells, including inactive ones.
     *
     * Inactive spells are needed to display historical data such as old op center results.
     *
     * @return Collection
     */
    protected function getAllSpells(): Collection
    {
        return Cache::rememberForever('game:spells', static fn () => Spell::with('perks')->get());
    }

    /**
     * Whether a spell can do nothing for a race, so it is left out of that race's spells.
     * Low Tide re-zones water into the home land type, which is already water for some races.
     */
    protected function isSpellUselessForRace(Spell $spell, Race $race): bool
    {
        return $spell->hasPerk('auto_rezone_water_to_home') && $race->home_land_type === 'water';
    }

    /**
     * Returns available spells by race and category.
     *
     * @param Race|null $race
     * @param string|null $category
     * @return Collection
     */
    public function getSpells(Race|null $race = null, string|null $category = null): Collection
    {
        $spells = $this->getAllSpells()
            ->where('active', true)
            ->map(function ($spell) {
                $spell->racial = ($spell->races !== [] && $spell->races !== ['chaos-league']);
                return $spell;
            });

        if ($race !== null) {
            $spells = $spells->filter(function ($spell) use ($race) {
                if ($this->isSpellUselessForRace($spell, $race)) {
                    return false;
                }
                if (!$spell->racial || in_array($race->key, $spell->races)) {
                    return true;
                }
                return false;
            });
        }

        if ($category !== null) {
            $spells = $spells->where('category', $category);
        }

        return $spells->keyBy('key')->sortBy('races');
    }

    /**
     * Returns spells with matching perk type(s). Optionally show only racial spells.
     *
     * @param string|string[] $perks
     * @param Race|null $race
     * @param string|null $category
     * @return Collection
     */
    public function getSpellsWithPerk($perks, Race|null $race = null, string|null $category = null): Collection
    {
        if (!is_array($perks)) {
            $perks = [$perks];
        }

        $spells = SpellPerkType::with('spells')
            ->whereIn('key', $perks)
            ->get()
            ->flatMap(function ($perkType) {
                return $perkType->spells;
            });

        if ($category !== null) {
            $spells = $spells->where('category', $category);
        }

        if ($race !== null) {
            return $spells->filter(function ($spell) use ($race) {
                if (!$spell->active) {
                    return false;
                }
                if (in_array($race->key, $spell->races)) {
                    return true;
                }
                return false;
            });
        }
        return $spells;
    }

    public function isSelfSpell(Spell $spell): bool
    {
        return $spell->category == 'self';
    }

    public function isRacialSelfSpell(Spell $spell): bool
    {
        return $spell->category == 'self' && !empty($spell->races);
    }

    public function isOffensiveSpell(Spell $spell): bool
    {
        return !in_array($spell->category, ['self', 'friendly']);
    }

    public function isInfoOpSpell(Spell $spell): bool
    {
        return $spell->category == 'info';
    }

    public function isFriendlySpell(Spell $spell): bool
    {
        return $spell->category == 'friendly';
    }

    public function isHostileSpell(Spell $spell): bool
    {
        return !in_array($spell->category, ['info', 'self', 'friendly']);
    }

    public function isBlackOpSpell(Spell $spell): bool
    {
        return $spell->category == 'hostile';
    }

    public function isWarSpell(Spell $spell): bool
    {
        return $spell->category == 'war';
    }

    public function getSpellPerkStrings()
    {
        return [
            // Military related
            'defense' => '%+g%% defensive power',
            'offense' => '%+g%% offensive power',
            'faster_return' => 'Units and resources return %g hours faster from battle',
            'offense_from_barren_land' => '+1%% offensive power for every 1%% barren land (max %+g%%)',
            'apply_corruption' => 'Applies Corruption to yourself after attacking',
            'apply_satiated_thirst' => 'Applies Satiated Thirst to yourself after attacking',
            'auto_rezone_forest'=> '%d%% of captured land re-zoned into forest',
            'auto_rezone_water'=> '%d%% of captured land re-zoned into water',
            'auto_rezone_water_to_home'=> '%d%% of captured water re-zoned into your home land type',
            'cancels_immortal' => 'Military units lose all casualty reductions (including immortality)',
            'conversion_rate' => '%+g%% conversion rate (75%%+ range only)',
            'conversions_range' => 'Conversions increased by %d%% against dominions in The Graveyard under 75%% of your size',
            'convert_vampires' => 'Bloodreavers convert additional Kindred equal to %g%% of units sent (8.5%% below 75%% of your size)',
            'convert_werewolves' => 'Werewolves convert enemy peasants into Werewolves (up to one for every %d sent on attack)',
            'disable_unit_summoning' => 'Halts all racial unit summoning',
            'kills_immortal' => 'Can kill immortal units',
            'ignore_draftees' => 'Enemy draftees do not participate in battle',
            'sacrifice_peasants' => 'Sacrifice %g%% of your peasants',
            'spreads_plague' => 'afflicts your enemies with Plague',
            'upgrade_swordsmen' => '%d%% of surviving Swordsmen return from battle as Spellblades (75%%+ range only)',
            'upgrade_specs' => 'Sacrifice Skeletons and Ghouls to summon Death Knights and Necromancers (2 plus 1 per 1000 acres, hourly)',

            // Unit specific
            'offense_unit1' => '%+g offense for Infernal Imps',
            'flying_unit4' => 'Archdemons gain flying (no boats needed)',

            // Casualties related
            'casualties' => '%+d%% casualties',
            'casualties_offense' => '%+d%% offensive casualties',
            'casualties_defense' => '%+d%% defensive casualties',

            // Info ops
            'clear_sight' => 'Reveal status screen',
            'disclosure' => 'Reveal heroes',
            'revelation' => 'Reveal active spells',
            'vision' => 'Reveal technology',

            // Logistics
            'construction_cost' => '%+g%% construction costs',
            'military_cost_elite' => '%+g%% elite military training cost',
            'population_growth' => '%+g%% population growth',
            'rezone_cost' => '%+g%% rezoning platinum cost',

            // Resource related
            'alchemy_improvement_forges_raw' => '%+d forges improvement per alchemy per hour',
            'boat_production' => '%+g%% boat production',
            'food_consumption' => '%+g%% food consumption',
            'food_production' => '%+g%% food production',
            'gem_production' => '%+g%% gem production',
            'lumber_production' => '%+g%% lumber production',
            'mana_production' => '%+g%% mana production',
            'ore_production' => '%+g%% ore production',
            'platinum_production' => '%+g%% platinum production',
            'platinum_production_raw' => '%+d alchemy platinum production',
            'tech_production_raw_per_acre' => 'Generates %g research points per acre of land',
            'wizard_guilds_produce_military_unit3' => 'Each wizard guild produces %g Adepts per hour',
            'wizard_guild_mana_production_raw' => '%+g mana production from wizard guilds',

            // Spy/Wizard related
            'energy_mirror' => '%d%% chance to reflect incoming offensive spells',
            'enemy_espionage_chance' => '%+g%% chance of causing hostile spy operations to fail',
            'enemy_fireball_damage' => '%+g%% enemy fireball damage',
            'enemy_lightning_bolt_damage' => '%+g%% enemy lightning bolt damage',
            'enemy_spell_chance' => '%+g%% chance of causing hostile spells to fail',
            'enemy_spell_damage' => '%+g%% enemy spell damage',
            'enemy_spell_duration' => '%+g enemy spell duration',
            'spell_reflect' => 'Reflects the next incoming Black Op or War spell',
            'fools_gold' => 'Platinum theft protection',
            'surreal_perception' => 'Reveals the dominion casting spells or committing spy ops against you',
            'self_spell_cost' => 'Increases the mana cost of your next non-cooldown self spell by %d%%',
            'self_spell_duration' => 'but increases duration by %d%%',
            'convert_military_spies_to_military_draftees' => 'Turns %g%% of enemy spies into draftees',
            'convert_peasants_to_self_military_unit3' => 'Kills %g%% of enemy peasants, converting 5%% into Progeny',
            'convert_peasants_to_self_military_unit1' => '%g%% of peasants die from disease each hour and return as Zombies',
            'apply_burning' => 'chance to inflict Burning if at war',
            'destroy_peasants' => 'Kills %g%% unprotected peasants',
            'destroy_resource_food' => 'Destroys %g%% crops',
            'destroy_improvement_science' => 'Destroys %g%% science',
            'destroy_improvement_keep' => 'Destroys %g%% keep',
            'destroy_improvement_forges' => 'Destroys %g%% forges',
            'destroy_improvement_walls' => 'Destroys %g%% walls',
            'ore_production_damage' => 'Ore production immune to Earthquake',
            'food_decay' => '%+g%% food decay',
            'food_production_damage' => '%+g%% Insect Swarm damage',
            'lumber_decay' => '%+g%% lumber rot',
            'mana_decay' => '%+g%% mana drain',
            'martyrdom' => 'Spy, assassin, wizard, and archmage costs reduced by 1%% per 15 prestige (max 50%%)',
            'train_archmages_from_draftees' => 'Archmages are trained from draftees instead of wizards, at a cost of %d platinum',
            'spy_cost' => '%+g%% cost of spies',
            'spy_losses' => '%s%% spy losses on failed operations',
            'spy_power' => '%+g%% spy power',
            'spy_power_defense' => '%+g%% defensive spy power',
            'theft_chance' => '%+g%% chance of success for theft',
            'theft_gains' => '%+g%% resources gained from theft',
            'theft_strength_cost' => '%+g spy strength cost of theft',
            'wizard_cost' => '%+g%% cost of wizards',
            'wizard_power' => '%+g%% wizard power',
            'wizard_power_defense' => '%+g%% defensive wizard power',
            'wonder_damage' => 'Deals damage to wonders',
            'explore_cost_wizard_mastery' => 'Exploring platinum cost reduced by 1%% per %d Wizard Mastery (max 10%%)',
            'spell_refund' => 'Failed chaos spells refund %d%% of their strength and mana costs',
            'invalid_royal_guard' => 'Cannot be cast while in the Royal Guard',
            'apply_rejuvenation' => 'Applies Rejuvenation upon expiration',
            'immune_burning' => 'Immune to Burning',
            'immune_lightning_storm' => 'Immune to Lightning Storm',
            'lightning_storm' => 'Lightning Bolt deals an additional %g%% temporary damage (until this expires)',
            'war_cancels' => 'Cancelled if this realm declares war',
            'war_extends' => 'Extended if this realm declares war',
            'cancels_gaias_light' => 'Cancels and cancelled by Gaia\'s Light',
            'cancels_gaias_shadow' => 'Cancels and cancelled by Gaia\'s Shadow',
            'cancels_midas_touch' => 'Cancels and cancelled by Midas Touch',
        ];
    }

    public function getSpellDescription(Spell $spell, string $separator = ', '): string
    {
        $perkTypeStrings = $this->getSpellPerkStrings();

        $perkStrings = [];
        foreach ($spell->perks as $perk) {
            if (isset($perkTypeStrings[$perk->key])) {
                $perkValue = (float)$perk->pivot->value;
                $perkStrings[] = sprintf($perkTypeStrings[$perk->key], $perkValue);
            }
        }

        if ($spell->cooldown) {
            $perkStrings[] = "{$spell->cooldown} hour recharge";
        }

        return implode($separator, $perkStrings);
    }

    public function getChaosSpellName(Spell $spell): string
    {
        switch ($spell->key) {
            case 'fireball':
                return 'Chaos Fireball';
            case 'lightning_bolt':
                return 'Chaos Lightning';
            case 'disband_spies':
                return 'Chaos Disband';
            default:
                return $spell->name;
        }
    }

    public function getChaosSpellDescription(Spell $spell): string
    {
        switch ($spell->key) {
            case 'fireball':
                return 'Kills 7.5% unprotected peasants';
            case 'lightning_bolt':
                return 'Temporarily destroys 0.3% science, keep, forges, walls';
            case 'disband_spies':
                return 'Turns 2% of spies into random resources for yourself';
            default:
                return $this->getSpellDescription($spell);
        }
    }

    public function getSpellRaces(Spell $spell, string $separator = ', '): string
    {
        $raceStrings = [];
        foreach ($spell->races as $race) {
            if (!Str::contains($race, '-legacy') && !in_array($race, ['dark-elf', 'kobold', 'nomad', 'spirit', 'undead'])) {
                $raceStrings[] = ucwords(str_replace('-', ' ', str_replace('-rework', ' ', $race)));
            }
        }

        return implode($separator, $raceStrings);
    }

    public function getCategoryString(string $category) {
        $categories = [
            'info' => 'Information',
            'friendly' => 'Friendly',
            'hostile' => 'Offensive',
            'war' => 'War',
            'wonder' => 'Wonder',
            'self' => 'Self',
            'effect' => 'Status Effect',
        ];

        return $categories[$category];
    }

    public function getSpellType(Spell $spell) {
        return $this->getCategoryString($spell->category);
    }

    /**
     * A hostile caster is shown only when they are in the viewer's realm, or when the
     * target is in the viewer's realm and has Surreal Perception on live advisors.
     */
    public function canIdentifySpellCaster(
        Dominion $viewer,
        Dominion $target,
        ?int $casterId,
        ?int $casterRealmNumber,
        bool $liveAdvisors
    ): bool {
        if ($casterId === null || $viewer->round_id !== $target->round_id) {
            return false;
        }

        return $casterId === $target->id
            || $casterRealmNumber === $viewer->realm->number
            || ($liveAdvisors && $viewer->realm_id === $target->realm_id && $target->hasSurrealPerception());
    }

    public function visibleRevelationSpells(array $spells, Dominion $viewer, Dominion $target, bool $liveAdvisors = false): array
    {
        $missingDetails = collect($spells)
            ->filter(static fn (array $spell): bool => !isset($spell['cast_by_dominion_name'], $spell['cast_by_dominion_realm_number']))
            ->pluck('cast_by_dominion_id')->filter()->unique();
        $legacyCasters = $missingDetails->isEmpty() ? collect() : Dominion::query()
            ->where('round_id', $target->round_id)
            ->whereKey($missingDetails->all())
            ->with('realm:id,number')
            ->get(['id', 'name', 'realm_id'])->keyBy('id');

        $visible = [];
        foreach ($spells as $spell) {
            $casterId = $spell['cast_by_dominion_id'] ?? null;
            $name = $spell['cast_by_dominion_name'] ?? null;
            $realmNumber = $spell['cast_by_dominion_realm_number'] ?? null;

            if ($name === null || $realmNumber === null) {
                $caster = $legacyCasters->get($casterId);
                $name ??= $caster?->name;
                $realmNumber ??= $caster?->realm?->number;
            }

            $identified = $name !== null && $realmNumber !== null
                && $this->canIdentifySpellCaster($viewer, $target, $casterId, $realmNumber, $liveAdvisors);

            $visible[] = Arr::only($spell, self::REVELATION_SPELL_ATTRIBUTES) + [
                'cast_by_dominion_id' => $identified ? $casterId : null,
                'cast_by_dominion_name' => $identified ? $name : null,
                'cast_by_dominion_realm_number' => $identified ? $realmNumber : null,
            ];
        }

        return $visible;
    }
}
