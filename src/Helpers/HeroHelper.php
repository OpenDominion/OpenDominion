<?php

namespace OpenDominion\Helpers;

use Illuminate\Support\Collection;
use OpenDominion\Calculators\Dominion\HeroCalculator;
use OpenDominion\HeroCombat\Content\Loadouts\HeroSkillLoadouts;
use OpenDominion\HeroCombat\Content\Loadouts\LoadoutOption;
use OpenDominion\HeroCombat\Content\Loadouts\LoadoutSlot;
use OpenDominion\HeroCombat\Engine\Effects\EffectInstance;
use OpenDominion\HeroCombat\Registry\CombatRegistry;
use OpenDominion\Models\Hero;
use OpenDominion\Models\HeroBattle;
use OpenDominion\Models\HeroUpgrade;

class HeroHelper
{
    /**
     * Old skill keys from before the class rework, as stored in past rounds' info ops.
     */
    public const LEGACY_SKILL_KEYS = ['scholar' => 'steward', 'scion' => 'cartographer'];

    /**
     * Hero skills: economic bonuses raised in ranks bought with Renown. Each gives
     * `coefficient` × rank to its perk. A disabled skill can't be ranked up, but stays
     * defined so past rounds' heroes still display.
     *
     * @return Collection<string, array{key: string, name: string, perk_type: string, coefficient: float, icon: string, enabled: bool}>
     */
    public function getSkills(): Collection
    {
        return collect([
            [
                'name' => 'Alchemist',
                'key' => 'alchemist',
                'perk_type' => 'platinum_production',
                'coefficient' => 0.3,
                'icon' => 'ra-gold-bar',
                'enabled' => true,
            ],
            [
                'name' => 'Architect',
                'key' => 'architect',
                'perk_type' => 'construction_cost',
                'coefficient' => -1.25,
                'icon' => 'ra-quill-ink',
                'enabled' => true,
            ],
            [
                'name' => 'Blacksmith',
                'key' => 'blacksmith',
                'perk_type' => 'military_cost',
                'coefficient' => -0.2,
                'icon' => 'ra-anvil',
                'enabled' => true,
            ],
            [
                'name' => 'Engineer',
                'key' => 'engineer',
                'perk_type' => 'invest_bonus',
                'coefficient' => 0.5,
                'icon' => 'ra-hammer',
                'enabled' => true,
            ],
            [
                'name' => 'Farmer',
                'key' => 'farmer',
                'perk_type' => 'food_production',
                'coefficient' => 1.5,
                'icon' => 'ra-sprout',
                'enabled' => true,
            ],
            [
                'name' => 'Healer',
                'key' => 'healer',
                'perk_type' => 'casualties',
                'coefficient' => -1,
                'icon' => 'ra-apothecary',
                'enabled' => true,
            ],
            [
                'name' => 'Infiltrator',
                'key' => 'infiltrator',
                'perk_type' => 'spy_power',
                'coefficient' => 2.5,
                'icon' => 'ra-hood',
                'enabled' => true,
            ],
            [
                'name' => 'Privateer',
                'key' => 'privateer',
                'perk_type' => 'prestige_gains_vs_pirate',
                'coefficient' => 1,
                'icon' => 'ra-fast-ship',
                'enabled' => true,
            ],
            [
                'name' => 'Sorcerer',
                'key' => 'sorcerer',
                'perk_type' => 'wizard_power',
                'coefficient' => 2.5,
                'icon' => 'ra-pointy-hat',
                'enabled' => true,
            ],
            [
                'name' => 'Steward',
                'key' => 'steward',
                'perk_type' => 'max_population',
                'coefficient' => 0.15,
                'icon' => 'ra-house',
                'enabled' => false,
            ],
            [
                'name' => 'Cartographer',
                'key' => 'cartographer',
                'perk_type' => 'explore_cost',
                'coefficient' => -0.25,
                'icon' => 'ra-treasure-map',
                'enabled' => false,
            ],
        ])->keyBy('key');
    }

    /**
     * Hero classes: the playstyle that decides where a hero earns experience. A disabled
     * class is never offered, but stays defined so past rounds' heroes still display.
     *
     * `xp` holds experience per unit for each source the class earns from (invasion and
     * exploration per acre, spy and magic per point of strength, on operations and raid
     * tactics alike); a source that isn't listed gives the class nothing. `ops_xp_cap` limits
     * raw spy and magic experience per day. `daily_battle_xp` is flat experience for the first PvP battle
     * of each round day, and `tournament_win_xp` flat experience for winning a tournament.
     *
     * @return Collection<string, array{key: string, name: string, icon: string, type: string, enabled: bool, xp: array<string, float>, ops_xp_cap?: int, daily_battle_xp?: int, tournament_win_xp?: int, requirement_stat?: string, requirement_value?: int}>
     */
    public function getClasses(): Collection
    {
        return collect([
            [
                'key' => 'vanguard',
                'name' => 'Vanguard',
                'icon' => 'ra-knight-banner',
                'type' => 'basic',
                'enabled' => true,
                'xp' => ['invasion' => 2.0, 'exploration' => 1.6],
            ],
            [
                'key' => 'shadow',
                'name' => 'Shadow',
                'icon' => 'ra-cloak-and-dagger',
                'type' => 'basic',
                'enabled' => true,
                'xp' => ['invasion' => 1.0, 'exploration' => 0.8, 'spy' => 1.0, 'magic' => 2.0],
                'ops_xp_cap' => 120,
            ],
            [
                'key' => 'champion',
                'name' => 'Champion',
                'icon' => 'ra-trophy',
                'type' => 'basic',
                'enabled' => true,
                'xp' => ['invasion' => 1.0, 'exploration' => 0.8, 'spy' => 0.5, 'magic' => 1.0],
                'ops_xp_cap' => 30,
                'daily_battle_xp' => 70,
                'tournament_win_xp' => 500,
            ],
            [
                'key' => 'scion',
                'name' => 'Scion',
                'icon' => 'ra-ankh',
                'type' => 'advanced',
                'enabled' => true,
                'xp' => ['exploration' => 1.6, 'spy' => 1.0, 'magic' => 2.0],
                'ops_xp_cap' => 120,
                'requirement_stat' => 'stat_total_land_conquered',
                'requirement_value' => 500,
            ],
        ])->keyBy('key');
    }

    /**
     * Classes a hero can be created as or change to.
     */
    public function getEnabledClasses(): Collection
    {
        return $this->getClasses()->where('enabled', true);
    }

    /**
     * Enabled classes a hero can be created as.
     */
    public function getBasicClasses(): Collection
    {
        return $this->getEnabledClasses()->where('type', 'basic');
    }

    /**
     * What a class earns experience from, e.g. "invasion and exploration".
     */
    public function getClassExperienceSourcesDisplay(array $class): string
    {
        $labels = [
            'invasion' => 'invasion',
            'exploration' => 'exploration',
            'spy' => 'espionage',
            'magic' => 'magic',
        ];

        $sources = array_map(
            fn (string $source) => $labels[$source] ?? $source,
            array_keys(array_filter($class['xp'], fn ($coefficient) => $coefficient > 0))
        );
        if (($class['daily_battle_xp'] ?? 0) > 0) {
            $sources[] = 'PvP battles';
        }
        if (($class['tournament_win_xp'] ?? 0) > 0) {
            $sources[] = 'tournaments';
        }

        if (count($sources) < 2) {
            return $sources[0] ?? 'nothing';
        }

        return implode(', ', array_slice($sources, 0, -1)) . ' and ' . end($sources);
    }

    /**
     * How much experience a class earns from each source, one line per source.
     *
     * @return string[]
     */
    public function getClassExperienceRates(array $class): array
    {
        $units = [
            'invasion' => 'per acre conquered from targets at least 75% your size',
            'exploration' => 'per acre explored',
            'spy' => 'per point of spy strength on successful operations and raid espionage tactics',
            'magic' => 'per point of wizard strength on successful hostile spells and raid magic tactics',
        ];

        $rates = [];
        foreach (array_filter($class['xp'], fn ($coefficient) => $coefficient > 0) as $source => $coefficient) {
            $rates[] = sprintf('%s XP %s', rtrim(rtrim(number_format($coefficient, 2), '0'), '.'), $units[$source] ?? "from {$source}");
        }

        if (($class['daily_battle_xp'] ?? 0) > 0) {
            $rates[] = sprintf('%s XP for the first PvP battle (queue or tournament) each round day, win or lose', number_format($class['daily_battle_xp']));
        }
        if (($class['tournament_win_xp'] ?? 0) > 0) {
            $rates[] = sprintf('%s XP for winning a tournament', number_format($class['tournament_win_xp']));
        }

        return $rates;
    }

    /**
     * Skill points for display, rounded down to one decimal with a trailing .0 dropped
     * ("3", "1.4"), so a shown amount is never more than the hero has.
     */
    public function formatSkillPoints(float $points): string
    {
        $tenths = floor(round($points * 10, 6)) / 10;

        return rtrim(rtrim(number_format($tenths, 1), '0'), '.');
    }

    /**
     * Falls back to the key for a class that no longer exists (such as Scholar).
     */
    public function getClassDisplayName(string $key): string
    {
        return $this->getClasses()[$key]['name'] ?? ucfirst($key);
    }

    public function getClassIcon(string $key): string
    {
        return $this->getClasses()[$key]['icon'] ?? 'ra-player';
    }

    /**
     * Skills a hero can rank up.
     */
    public function getEnabledSkills(): Collection
    {
        return $this->getSkills()->where('enabled', true);
    }

    /**
     * The current key for a skill key, which may be one stored before the class rework.
     */
    public function resolveSkillKey(string $key): string
    {
        return self::LEGACY_SKILL_KEYS[$key] ?? $key;
    }

    public function getSkillDisplayName(string $key): string
    {
        return $this->getSkills()[$this->resolveSkillKey($key)]['name'];
    }

    public function getSkillIcon(string $key): string
    {
        return $this->getSkills()[$this->resolveSkillKey($key)]['icon'];
    }

    /**
     * The perk a skill raises, for a current or legacy skill key.
     */
    public function getPassivePerkType(string $skill): string
    {
        return $this->getSkills()[$this->resolveSkillKey($skill)]['perk_type'];
    }

    public function getPassiveHelpString(string $perkType)
    {
        $helpStrings = [
            'casualties' => '%+.2f%% casualties',
            'construction_cost' => '%+.2f%% construction cost',
            'explore_cost' => '%+.2f%% exploring platinum cost',
            'food_production' => '%+.2f%% food production',
            'gem_production' => '%+.2f%% gem production',
            'invest_bonus' => '%+.2f%% castle investment bonus',
            'max_population' => '%+.2f%% maximum population',
            'military_cost' => '%+.2f%% military training cost',
            'platinum_production' => '%+.2f%% platinum production',
            'prestige_gains_vs_pirate' => '%+.2f%% prestige gains against Pirates',
            'tech_production' => '%+.2f%% research point production',
            'ops_power' => '%+.2f%% spy and wizard power',
            'spy_power' => '%+.2f%% spy power',
            'wizard_power' => '%+.2f%% wizard power',
        ];

        return $helpStrings[$perkType] ?? null;
    }

    public function getHeroUpgrades()
    {
        return HeroUpgrade::with('perks')->get()->sortBy(['level', 'type', 'classes'])->keyBy('key');
    }

    public function getHeroUpgradesByName(array $keys)
    {
        return HeroUpgrade::whereIn('key', $keys)->get()->sortBy('name');
    }

    /**
     * Upgrades open to every class, plus those limited to this class.
     */
    public function getHeroUpgradesByClass(?string $class)
    {
        return $this->getHeroUpgrades()->filter(function ($upgrade) use ($class) {
            return $upgrade->classes === [] || in_array($class, $upgrade->classes);
        })->sortBy(['level', 'name']);
    }

    /**
     * Returns the upgrade types offered at each slot level for a class. Directives are free
     * picks and never take a slot.
     *
     * @return array<int, string[]>
     */
    public function getUpgradeTypesByLevel(?string $class): array
    {
        return $this->getHeroUpgradesByClass($class)
            ->where('active', true)
            ->where('type', '!=', 'directive')
            ->groupBy('level')
            ->map(fn (Collection $upgrades) => $upgrades->pluck('type')->unique()->sort()->values()->all())
            ->sortKeys()
            ->all();
    }

    public function getHeroUpgradePerkStrings()
    {
        return [
            // Doctrine
            'xp_from_land_gain_bonus' => 'Experience gains from invasion and exploration are doubled',
            'xp_from_ops_bonus' => 'Experience gains from magic and espionage are doubled',
            'xp_from_ops_penalty' => 'Experience cannot be gained from magic and espionage',

            // Magic
            'enemy_lightning_bolt_damage' => '%+g%% enemy lightning bolt damage',
            'enemy_spy_losses' => '%+g%% enemy spy losses on failed operations',
            'espionage_fails_hide_identity' => 'Failed spy ops no longer reveal your identity',
            'exchange_mana' => 'Mana can be converted into other resources',
            'fireball_damage' => '%+g%% fireball damage',
            'improved_energy_mirror' => '%+g%% additional damage reduction from Energy Mirror',
            'info_spell_cost' => '%+g%% cost of info spells',
            'self_spell_strength_cost' => '%+g wizard strength cost of self spells',
            'spell_fails_hide_identity' => 'Failed spells no longer reveal your identity',

            // Items
            'assassinate_draftees_damage' => '%+g%% assassinate draftee damage',
            'cyclone_damage' => '%+g%% cyclone damage',
            'enemy_spell_duration' => '%+g enemy spell duration',
            'invasion_morale' => '%+g%% morale loss from invasion',
            'land_spy_strength_cost' => 'Survey Dominion and Land Spy now cost 1%% spy strength',
            'sabotage_boats_black_op' => 'Sabotage Boats outside of war',
            'retal_prestige' => '%+g prestige gains from invasion if the target realm has attacked your realm (doubled if in the last 24 hours)',
            'tech_production_invasion' => '%+g%% research point gains from invasion',
            'wonder_attack_damage' => '%+g%% attack damage against wonders',

            // Advanced
            'cannot_invade' => 'Cannot invade other dominions',
            'invest_bonus' => '%+g%% castle investment bonus',
            'martyrdom' => 'Reduces the cost of spy and wizard training by 1%% per %g prestige (max 50%%) for 24 hours',
            'offense' => '%+g%% offensive power',
            'raze_mod_building_discount' => 'Destroying military buildings (Docks, Gryphon Nests, Guard Towers, Smithies, and Temples) awards discounted land',
            'tech_production' => '%+g%% research point production',
            'tech_refund' => 'Reset all techs, then gain RP to unlock up to 5 techs lost plus  %g%% of the remaining techs lost',
        ];
    }

    /**
     * A class's unlock requirement, e.g. "500 acres conquered".
     */
    public function getRequirementDisplay(array $class): string
    {
        $stat = str_replace('stat_', '', $class['requirement_stat']);
        $value = $class['requirement_value'];

        return sprintf(
            '%s %s',
            number_format($value),
            dominion_attr_display($stat, $value)
        );
    }

    public function getUpgradeDescription(HeroUpgrade $heroUpgrade, string $separator = ', '): string
    {
        $perkTypeStrings = $this->getHeroUpgradePerkStrings();

        $perkStrings = [];
        foreach ($heroUpgrade->perks as $perk) {
            if (isset($perkTypeStrings[$perk->key])) {
                $perkValue = (float)$perk->value;
                $perkStrings[] = sprintf($perkTypeStrings[$perk->key], $perkValue);
            }
        }

        return implode($separator, $perkStrings);
    }

    /**
     * Every option for a loadout slot, whether or not a given hero can equip it.
     *
     * @return array<string, LoadoutOption>
     */
    public function getLoadoutOptions(LoadoutSlot $slot): array
    {
        return app(CombatRegistry::class)->loadoutOptions($slot);
    }

    /**
     * The names of a hero's equipped technique and ability, e.g. "Backstab, Forge". Gear is
     * left out, and so are empty slots.
     */
    public function getLoadoutSummary(Hero $hero): string
    {
        $loadout = app(HeroCalculator::class)->getLoadout($hero);

        return collect([LoadoutSlot::Technique, LoadoutSlot::Ability])
            ->flatMap(fn (LoadoutSlot $slot) => $loadout[$slot->value])
            ->map(fn (LoadoutOption $option) => $this->getLoadoutOptionName($option))
            ->implode(', ');
    }

    /**
     * What opens a loadout slot, e.g. "Reach level 9". $index picks a later slot of the same
     * kind, such as the second piece of gear.
     */
    public function getLoadoutSlotRequirement(LoadoutSlot $slot, int $index = 0): string
    {
        $level = $slot->slotLevel($index) ?? min(array_map(fn (LoadoutOption $option) => $option->level, $this->getLoadoutOptions($slot)));

        return sprintf('Reach level %d', $level);
    }

    /**
     * The display name of a loadout option. Gear names itself; techniques and abilities take
     * their name from the ability or effect they share a key with.
     */
    public function getLoadoutOptionName(LoadoutOption $option): string
    {
        if ($option->name !== null) {
            return $option->name;
        }

        $registry = app(CombatRegistry::class);

        return $registry->hasAbility($option->key)
            ? $registry->ability($option->key)->name()
            : $registry->effect($option->key)->name();
    }

    /**
     * What a loadout option does: its ability or effect description, or its gear stats.
     */
    public function getLoadoutOptionDescription(LoadoutOption $option, string $separator = ', '): string
    {
        $registry = app(CombatRegistry::class);

        if ($registry->hasAbility($option->key)) {
            return $registry->ability($option->key)->description();
        }

        if ($registry->hasEffect($option->key)) {
            return $registry->effect($option->key)->description(new EffectInstance($option->key));
        }

        $statStrings = [];
        foreach ($option->stats as $stat => $value) {
            $statStrings[] = sprintf('%+d %s', $value, ucwords($stat));
        }

        return implode($separator, $statStrings);
    }

    /**
     * An ability's or technique's rule clarifications as tooltip HTML, one per line, or null if
     * it has none (gear, and anything not yet reviewed).
     */
    public function getLoadoutOptionRulesTooltip(LoadoutOption $option): ?string
    {
        $registry = app(CombatRegistry::class);
        $notes = match (true) {
            $registry->hasAbility($option->key) => $registry->ability($option->key)->rulesNotes(),
            $registry->hasEffect($option->key) => $registry->effect($option->key)->rulesNotes(),
            default => [],
        };

        return $notes === [] ? null : implode('<br>', array_map('e', $notes));
    }

    /**
     * Whether an option is a signature: a skill's, or a class's.
     */
    public function isSignatureLoadoutOption(LoadoutOption $option): bool
    {
        $loadouts = app(HeroSkillLoadouts::class);

        return $loadouts->skillFor($option->key) !== null || $loadouts->classFor($option->key) !== null;
    }

    /**
     * What the hero needs to equip an option, e.g. "Requires Infiltrator rank 5".
     */
    public function getLoadoutOptionRequirement(LoadoutOption $option): string
    {
        $loadouts = app(HeroSkillLoadouts::class);

        $skill = $loadouts->skillFor($option->key);
        if ($skill !== null) {
            return sprintf('Requires %s rank %d', $this->getSkillDisplayName($skill), $option->level);
        }

        $class = $loadouts->classFor($option->key);
        if ($class !== null) {
            return sprintf('Requires the %s class and level %d', $this->getClassDisplayName($class), $option->level);
        }

        return sprintf('Requires level %d', $option->level);
    }

    /**
     * Joins slot values into a phrase for messages, e.g. "techniques and gear".
     *
     * @param string[] $slots
     */
    public function getLoadoutSlotPhrase(array $slots): string
    {
        $labels = [
            LoadoutSlot::Technique->value => 'techniques',
            LoadoutSlot::Ability->value => 'abilities',
            LoadoutSlot::Gear->value => 'gear',
        ];

        return collect($slots)
            ->map(fn (string $slot) => $labels[$slot])
            ->join(', ', ' and ');
    }

    public function getCombatStatTooltip(string $stat): string
    {
        $combatStats = [
            'health' => 'Current and maximum health',
            'attack' => 'Attack damage, reduced by defense of opponent',
            'defense' => 'Reduce incoming attack damage by this amount, doubled while defending',
            'evasion' => 'Chance to evade an attack is equal to this percentage',
            'focus' => 'Focus increases attack damage by this amount',
            'counter' => 'Counter attack damage is increased by this amount',
            'recover' => 'Heal damage equal to this amount',
        ];

        return $combatStats[$stat];
    }

    public function getBattleResult(HeroBattle $battle): string
    {
        if (!$battle->finished) {
            return 'The battle is still in progress.';
        }

        if ($battle->isDraw()) {
            $outcomes = collect([
                'The battle ended in a draw.',
                'Neither side could claim victory, what a nail-biter!',
                'Both heroes walked away, pride intact but egos bruised.',
                'The dust has settled, but the score remains even.',
                'It was a tie! The bards are still arguing about who was better.',
                'No winner, no loser—just a great story for the tavern.',
                'An impasse! Both heroes collapsed from exhaustion.',
                'Steel met steel until neither blade could swing again. A stalemate for the ages.',
                'The arena floor is cracked, the weapons shattered, and still no victor. Incredible.',
                'A draw so perfectly matched, the bookmakers are convinced it was rigged.',
            ]);

            $winner = null;
            $loser = null;
        } else {
            $outcomes = collect([
                '%1$s emerged victorious, basking in the glory of battle!',
                '%2$s was utterly defeated, their dreams dashed upon the battlefield.',
                'With a mighty roar, %1$s crushed their foe beneath their heel.',
                'The crowd cheered as %1$s claimed a legendary triumph!',
                '%1$s outwitted and outlasted their opponent, seizing the day!',
                'A stunning upset! %2$s never saw it coming.',
                'Victory was sweet for %1$s, who now stands tall among heroes.',
                '%2$s will remember this loss for ages to come.',
                'A tale of defeat for %2$s, sung by bards as a warning.',
                '%1$s\'s cunning and strength proved too much to overcome.',
                'The fates smiled on %1$s, granting them a glorious win.',
                'A crushing blow! %2$s was left reeling in the aftermath.',
                '%1$s\'s legend grows with every victory.',
                'The gods turned their backs on %2$s today.',
                'A masterful display by %1$s, leaving no doubt of their prowess.',
                'The dust settles, and %1$s stands alone as the victor.',
                'A bitter defeat for %2$s, but perhaps a lesson learned.',
                'In a shocking twist, %2$s tripped over their own feet and handed victory to %1$s.',
                '%1$s won so convincingly, the spectators asked for an autograph.',
                'Rumor has it %2$s is still looking for their dignity somewhere on the battlefield.',
                '%1$s carved their name into the arena stone with %2$s\'s own weapon.',
                'The crowd fell silent as %1$s delivered the final, merciless strike.',
                '%2$s put up a valiant fight, but %1$s was simply on another level today.',
                '%1$s fought with the fury of a thousand storms. %2$s never stood a chance.',
                'They say %2$s was seen weeping into their ale at the tavern afterward.',
                '%1$s dismantled %2$s so thoroughly, the healers weren\'t sure where to start.',
                'A flawless performance by %1$s. The scribes ran out of superlatives.',
                '%1$s made it look effortless, but the marks on their shield tell a different story.',
                '%2$s\'s squire has already posted a notice seeking new employment.',
                'The court jester declared %2$s the funniest act he\'s seen all season.',
            ]);

            $winner = $battle->winnerLabel();
            $loser = $battle->combatants
                ->where('team', '!=', $battle->winning_team)
                ->groupBy('team')
                ->map(fn ($members) => $members->pluck('name')->implode(' & '))
                ->implode(' and ');
        }

        // Use deterministic selection
        $seconds = $battle->updated_at->second;
        $index = $seconds % $outcomes->count();

        return sprintf(
            $outcomes->get($index),
            $winner,
            $loser
        );
    }

    /**
     * Returns a list of race-specific hero names.
     *
     * @param string $race
     * @return array
     */
    public function getNamesByRace(string $race): array
    {
        $race = str_replace('-', '', str_replace('-legacy', '', str_replace('-rework', '', $race)));
        $filesystem = app(\Illuminate\Filesystem\Filesystem::class);
        try {
            $names_json = json_decode($filesystem->get(base_path("app/data/heroes/{$race}.json")));
        } catch (\Illuminate\Contracts\Filesystem\FileNotFoundException $e) {
            return [];
        }
        return $names_json->names;
    }
}
