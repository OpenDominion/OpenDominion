<?php

namespace OpenDominion\Calculators\Dominion;

use Illuminate\Support\Collection;
use OpenDominion\Calculators\Dominion\Actions\TechCalculator;
use OpenDominion\Helpers\HeroHelper;
use OpenDominion\Helpers\RelicHelper;
use OpenDominion\HeroCombat\Content\Loadouts\HeroSkillLoadouts;
use OpenDominion\HeroCombat\Content\Loadouts\HeroLoadoutOptions;
use OpenDominion\HeroCombat\Content\Loadouts\LoadoutOption;
use OpenDominion\HeroCombat\Content\Loadouts\LoadoutSlot;
use OpenDominion\HeroCombat\Engine\Stats\Stat;
use OpenDominion\HeroCombat\Registry\CombatRegistry;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\Hero;
use OpenDominion\Models\HeroUpgrade;

class HeroCalculator
{
    /**
     * @var int Renown each hero level is worth. Derived from the level, never paid out.
     */
    public const RENOWN_PER_LEVEL = 1000;

    /**
     * @var int Renown spent for each skill rank, at every rank
     */
    public const RENOWN_PER_RANK = 1000;

    /**
     * @var int Highest rank a skill can reach. A rank can never exceed the hero's level either.
     */
    public const MAX_SKILL_RANK = 10;

    /**
     * @var int Percentage added to the hero bonus multiplier and level-up Renown per 1% shrines
     */
    protected const SHRINE_MULTIPLIER_PER_PERCENT = 40;

    /**
     * @var int Maximum percentage shrines add to the hero bonus multiplier and level-up Renown
     */
    protected const SHRINE_MULTIPLIER_MAX = 200;

    /**
     * @var int Daily cap on raw spy + magic XP for a class that earns from ops but sets no
     *          cap of its own.
     */
    public const DEFAULT_OPS_XP_CAP = 60;

    /** @var HeroHelper */
    protected $heroHelper;

    /** @var LandCalculator */
    protected $landCalculator;

    /**
     * HeroHelper constructor.
     */
    public function __construct()
    {
        $this->heroHelper = app(HeroHelper::class);
        $this->landCalculator = app(LandCalculator::class);
    }

    /**
     * Returns the Dominion's raw experience gain: the value times its hero class's coefficient
     * for the source, before getExperienceMultiplier. A class earns nothing from a source it
     * doesn't list.
     */
    public function getRawExperienceGain(Dominion $dominion, int|float $value, string $source): float
    {
        return $this->getExperienceCoefficient($dominion->hero, $source) * $value;
    }

    /**
     * Experience per unit of a source for the hero's class.
     */
    public function getExperienceCoefficient(?Hero $hero, string $source): float
    {
        if ($hero === null || $hero->class === null) {
            return 0;
        }

        return (float) ($this->heroHelper->getClasses()->get($hero->class)['xp'][$source] ?? 0);
    }

    /**
     * Raw spy and magic experience the hero's class can gain per day, measured before
     * getExperienceMultiplier so racial and wonder bonuses don't reach the cap sooner.
     */
    public function getDailyOpsXpCap(?Hero $hero): int
    {
        $class = $hero?->class === null ? null : $this->heroHelper->getClasses()->get($hero->class);
        if ($class === null) {
            return 0;
        }

        return $this->getClassOpsXpCap($class);
    }

    /**
     * Flat experience (no multipliers) the hero's class earns for its first PvP battle of each
     * round day. Only Champions earn it.
     */
    public function getDailyBattleExperience(?Hero $hero): int
    {
        return $this->getClassValue($hero, 'daily_battle_xp');
    }

    /**
     * Flat experience (no multipliers) the hero's class earns for winning a tournament.
     */
    public function getTournamentWinExperience(?Hero $hero): int
    {
        return $this->getClassValue($hero, 'tournament_win_xp');
    }

    private function getClassValue(?Hero $hero, string $key): int
    {
        if ($hero === null || $hero->class === null) {
            return 0;
        }

        return (int) ($this->heroHelper->getClasses()->get($hero->class)[$key] ?? 0);
    }

    /**
     * Raw spy and magic experience a class can gain per day: its own cap, else the default
     * for a class that earns from operations, else 0.
     */
    public function getClassOpsXpCap(array $class): int
    {
        if (isset($class['ops_xp_cap'])) {
            return $class['ops_xp_cap'];
        }

        $earnsFromOps = ($class['xp']['spy'] ?? 0) > 0 || ($class['xp']['magic'] ?? 0) > 0;

        return $earnsFromOps ? self::DEFAULT_OPS_XP_CAP : 0;
    }

    /**
     * Raw spy or magic experience for a value (strength spent), limited to what's left of the
     * hero's daily ops cap. Add it to `dominions.daily_xp`; the hero gains it times
     * getExperienceMultiplier().
     */
    public function getCappedRawOpsExperience(Dominion $dominion, int|float $value, string $source): float
    {
        if ($dominion->hero === null || $value <= 0) {
            return 0;
        }

        $remainingCap = max(0, $this->getDailyOpsXpCap($dominion->hero) - $dominion->daily_xp);

        return min($this->getRawExperienceGain($dominion, $value, $source), $remainingCap);
    }

    /**
     * Returns the Dominion's experience gain (raw value amplified by the racial, wonder and
     * round perk experience multiplier).
     */
    public function getExperienceGain(Dominion $dominion, int|float $value, string $source): float
    {
        return $this->getRawExperienceGain($dominion, $value, $source) * $this->getExperienceMultiplier($dominion);
    }

    /**
     * Returns the Dominion's experience gain multiplier.
     *
     * @param Dominion $dominion
     * @return float
     */
    public function getExperienceMultiplier(Dominion $dominion): float
    {
        $multiplier = 1;

        // Racial
        $multiplier += $dominion->race->getPerkMultiplier('hero_experience');

        // Wonders
        $multiplier += $dominion->getWonderPerkMultiplier('hero_experience');

        // Round Perks
        $multiplier += $dominion->getRoundPerkMultiplier('hero_experience');

        return $multiplier;
    }

    /**
     * Returns the Dominion's passive hero perk multiplier.
     *
     * @param Dominion $dominion
     * @param string $perkType
     * @return float
     */
    public function getHeroPerkMultiplier(Dominion $dominion, string $perkType): float
    {
        if (!$dominion->hero) {
            return 0;
        }

        $bonus = $this->getPassiveBonus($dominion->hero, $perkType) / 100;
        $bonus *= $this->getPassiveBonusMultiplier($dominion);

        return $bonus;
    }

    /**
     * The bonus, in percent, from the skill that raises this perk: its coefficient times the
     * hero's rank in it. Every skill gives its full bonus; there is no active skill.
     */
    public function getPassiveBonus(Hero $hero, string $perkType): float
    {
        $skill = $this->heroHelper->getSkills()->firstWhere('perk_type', $perkType);

        if ($skill === null) {
            return 0;
        }

        return $this->calculatePassiveBonus($perkType, $this->getSkillRank($hero, $skill['key']));
    }

    /**
     * The bonus, in percent, a skill gives its perk at a rank.
     */
    public function calculatePassiveBonus(string $perkType, int $rank): float
    {
        if ($rank == 0) {
            return 0;
        }

        return $this->getPassiveCoefficient($perkType) * $rank;
    }

    /**
     * Returns the Dominion's passive hero perk multiplier.
     *
     * @param Dominion $dominion
     * @return float
     */
    public function getPassiveBonusMultiplier(Dominion $dominion): float
    {
        $multiplier = 1;

        // Shrines
        $multiplier += $this->getShrineMultiplierBonus($dominion);

        // Racial
        $multiplier += $dominion->race->getPerkMultiplier('hero_bonus');

        // Wonders
        $multiplier += $dominion->getWonderPerkMultiplier('hero_bonus');

        return $multiplier;
    }

    /**
     * Returns the current level of the hero.
     *
     * @param Hero $hero
     * @return float
     */
    public function getHeroLevel(Hero $hero): float
    {
        return $this->getExperienceLevel($hero->experience);
    }

    /**
     * Shrines' share of the dominion's total land.
     */
    public function getShrineRatio(Dominion $dominion): float
    {
        return $dominion->building_shrine / $this->landCalculator->getTotalLand($dominion);
    }

    /**
     * What shrines add to the hero bonus multiplier and to the Renown of each level gained:
     * 40% per 1% shrines, up to 200%.
     */
    public function getShrineMultiplierBonus(Dominion $dominion): float
    {
        return min(
            self::SHRINE_MULTIPLIER_PER_PERCENT * $this->getShrineRatio($dominion),
            self::SHRINE_MULTIPLIER_MAX / 100
        );
    }

    /**
     * The hero's rank in a skill (0 if never ranked up).
     */
    public function getSkillRank(Hero $hero, string $skill): int
    {
        return (int) ($hero->skills[$skill] ?? 0);
    }

    /**
     * Keys of the skills the hero has reached: rank 1 or higher.
     *
     * @return string[]
     */
    public function getReachedSkills(Hero $hero): array
    {
        return array_keys(array_filter($hero->skills ?? [], fn ($rank) => $rank >= 1));
    }

    /**
     * The highest rank any skill can have at the hero's current level.
     */
    public function getMaxSkillRank(Hero $hero): int
    {
        return (int) min($this->getHeroLevel($hero), self::MAX_SKILL_RANK);
    }

    /**
     * Renown the hero's level is worth. It follows the level, so losing a level removes it.
     */
    public function getLevelRenown(Hero $hero): int
    {
        return (int) $this->getHeroLevel($hero) * self::RENOWN_PER_LEVEL;
    }

    /**
     * Renown spent on the hero's skill ranks.
     */
    public function getSpentRenown(Hero $hero): int
    {
        return array_sum($hero->skills ?? []) * self::RENOWN_PER_RANK;
    }

    /**
     * Renown the hero can spend: its level Renown plus shrine Renown earned, less Renown spent.
     */
    public function getAvailableRenown(Hero $hero): float
    {
        return $this->getLevelRenown($hero) + $hero->shrine_renown - $this->getSpentRenown($hero);
    }

    /**
     * Renown gained for this many levels at the dominion's current shrines: RENOWN_PER_LEVEL
     * each, plus the shrine bonus (up to 3,000 per level at 5% shrines).
     */
    public function getLevelUpRenown(Dominion $dominion, int $levels = 1): int
    {
        return $levels * self::RENOWN_PER_LEVEL + $this->getShrineLevelUpRenown($dominion, $levels);
    }

    /**
     * The shrine bonus on the Renown for this many levels. The hero keeps it as shrine Renown,
     * fixed at the shrines it had when it gained the levels.
     */
    public function getShrineLevelUpRenown(Dominion $dominion, int $levels = 1): int
    {
        return (int) round($levels * self::RENOWN_PER_LEVEL * $this->getShrineMultiplierBonus($dominion));
    }

    /**
     * Whether the hero can buy the next rank of a skill: an enabled skill, below the rank cap
     * for its level, with enough Renown.
     */
    public function canRankUpSkill(Hero $hero, string $skill): bool
    {
        return $this->getRankUpBlocker($hero, $skill) === null;
    }

    /**
     * Whether the hero can buy a rank in any enabled skill.
     */
    public function canRankUpAnySkill(Hero $hero): bool
    {
        return $this->heroHelper->getEnabledSkills()->contains(fn (array $skill) => $this->canRankUpSkill($hero, $skill['key']));
    }

    /**
     * Why the hero can't buy the next rank of a skill, or null if it can.
     */
    public function getRankUpBlocker(Hero $hero, string $skill): ?string
    {
        $definition = $this->heroHelper->getSkills()->get($skill);

        if ($definition === null || !$definition['enabled']) {
            return 'That skill cannot be learned.';
        }

        $rank = $this->getSkillRank($hero, $skill);

        if ($rank >= self::MAX_SKILL_RANK) {
            return sprintf('%s is already at the highest rank.', $definition['name']);
        }

        if ($rank >= $this->getMaxSkillRank($hero)) {
            return sprintf('Your hero must reach level %d before %s can reach rank %d.', $rank + 1, $definition['name'], $rank + 1);
        }

        if ($this->getAvailableRenown($hero) < self::RENOWN_PER_RANK) {
            return sprintf('You need %s Renown to rank up a skill.', number_format(self::RENOWN_PER_RANK));
        }

        return null;
    }

    /**
     * Whether the hero's one class change after round start has been used.
     */
    public function hasChangedClass(Hero $hero): bool
    {
        return $hero->class_changed_at !== null;
    }

    /**
     * Why the hero can't change to a class, or null if it can. Before the round starts any
     * enabled basic class is free; after it, one change per round, to an enabled basic class
     * or to an advanced class whose requirement is met. Scion is final.
     */
    public function getClassChangeBlocker(Hero $hero, string $class): ?string
    {
        $definition = $this->heroHelper->getClasses()->get($class);

        if ($definition === null || !$definition['enabled']) {
            return 'That class is not available.';
        }

        if ($hero->class === $class) {
            return sprintf('Your hero is already a %s.', $definition['name']);
        }

        if ($hero->class === 'scion') {
            return 'A Scion cannot change class.';
        }

        if (!$hero->dominion->round->hasStarted()) {
            return $definition['type'] === 'basic' ? null : sprintf('Your hero cannot become a %s before the round starts.', $definition['name']);
        }

        if ($this->hasChangedClass($hero)) {
            return 'Your hero has already changed class this round.';
        }

        if ($definition['type'] !== 'basic' && $hero->dominion->{$definition['requirement_stat']} < $definition['requirement_value']) {
            return sprintf('Your hero needs %s to become a %s.', $this->heroHelper->getRequirementDisplay($definition), $definition['name']);
        }

        return null;
    }

    public function canChangeClass(Hero $hero, string $class): bool
    {
        return $this->getClassChangeBlocker($hero, $class) === null;
    }

    /**
     * Enabled classes the hero could change to now.
     *
     * @return Collection<string, array>
     */
    public function getAvailableClassChanges(Hero $hero): Collection
    {
        return $this->heroHelper->getEnabledClasses()->filter(fn (array $class) => $this->canChangeClass($hero, $class['key']));
    }

    /**
     * The hero's level after changing class: halved, rounded down, once the round has started.
     */
    public function getLevelAfterClassChange(Hero $hero): int
    {
        $level = (int) $this->getHeroLevel($hero);

        return $hero->dominion->round->hasStarted() ? intdiv($level, 2) : $level;
    }

    /**
     * What changing to a class would do. The class change page shows it and
     * HeroActionService::changeClass() applies it, so the two can't disagree.
     *
     * Before the round starts only the class changes. Either way the class's level-0
     * directives are granted (Scion's Disarmament), and its other level-0 upgrades are offered
     * as optional extras the player can pick with the change (Scion's Revised Strategy). After
     * the round starts, the level halves, experience drops to that level's threshold, non-directive
     * upgrades above the new level are cleared, every skill rank is refunded, and loadout
     * options the hero can no longer use are unequipped.
     *
     * @return array{
     *     level: int,
     *     experience: float,
     *     clearedUpgrades: Collection<int, HeroUpgrade>,
     *     keptUpgrades: Collection<int, HeroUpgrade>,
     *     grantedUpgrades: Collection<int, HeroUpgrade>,
     *     optionalUpgrades: Collection<int, HeroUpgrade>,
     *     refundedRanks: array<string, int>,
     *     refundedRenown: int,
     *     availableRenown: float,
     *     maxSkillRank: int,
     *     unequippedLoadout: LoadoutOption[],
     * }
     */
    public function getClassChangePreview(Hero $hero, string $class): array
    {
        $resets = $hero->dominion->round->hasStarted();
        $level = $this->getLevelAfterClassChange($hero);

        $clearedUpgrades = $resets
            ? $hero->upgrades->filter(fn (HeroUpgrade $upgrade) => $upgrade->type !== 'directive' && $upgrade->level > $level)->values()
            : collect();
        $keptUpgrades = $hero->upgrades->diff($clearedUpgrades)->values();
        $classUpgrades = HeroUpgrade::query()
            ->where('level', 0)
            ->where('active', true)
            ->get()
            ->filter(fn (HeroUpgrade $upgrade) => in_array($class, $upgrade->classes ?? [], true) && !$hero->upgrades->contains('id', $upgrade->id));
        $grantedUpgrades = $classUpgrades->where('type', 'directive')->values();
        $optionalUpgrades = $classUpgrades->where('type', '!=', 'directive')->values();

        $after = clone $hero;
        $after->class = $class;
        if ($resets) {
            $after->experience = min($hero->experience, $this->getExperienceLevels()->firstWhere('level', $level)['xp']);
            $after->skills = [];
        }
        $after->setRelation('dominion', $hero->dominion);
        $after->setRelation('upgrades', $keptUpgrades->concat($grantedUpgrades));

        $equippedAfter = collect($this->getLoadout($after))->flatten()->pluck('key')->all();
        $unequippedLoadout = collect($this->getLoadout($hero))
            ->flatten()
            ->reject(fn (LoadoutOption $option) => in_array($option->key, $equippedAfter, true))
            ->values()
            ->all();

        $refundedRanks = $resets ? array_filter($hero->skills ?? [], fn ($rank) => $rank > 0) : [];
        arsort($refundedRanks);

        return [
            'level' => $level,
            'experience' => (float) $after->experience,
            'clearedUpgrades' => $clearedUpgrades,
            'keptUpgrades' => $keptUpgrades,
            'grantedUpgrades' => $grantedUpgrades,
            'optionalUpgrades' => $optionalUpgrades,
            'refundedRanks' => $refundedRanks,
            'refundedRenown' => array_sum($refundedRanks) * self::RENOWN_PER_RANK,
            'availableRenown' => $this->getAvailableRenown($after),
            'maxSkillRank' => $this->getMaxSkillRank($after),
            'unequippedLoadout' => $unequippedLoadout,
        ];
    }

    /**
     * Returns the level by experience total.
     *
     * @param float $experience
     * @return float
     */
    public function getExperienceLevel(float $experience): float
    {
        $xpLevels = $this->getExperienceLevels();

        return $xpLevels->filter(function ($level) use ($experience) {
            return $level['xp'] <= $experience;
        })->max('level');
    }

    /**
     * Returns the experience required for a specific level.
     *
     * @param int $level
     * @return int
     */
    protected function getXpForLevel(int $level): int
    {
        $xpLevels = $this->getExperienceLevels();
        $levelData = $xpLevels->firstWhere('level', $level);
        return $levelData ? $levelData['xp'] : 0;
    }

    /**
     * Returns the minimum experience required for the hero's current level.
     *
     * @param Hero $hero
     * @return int
     */
    public function getCurrentLevelXP(Hero $hero): int
    {
        $currentLevel = $this->getHeroLevel($hero);
        return $this->getXpForLevel($currentLevel);
    }

    /**
     * Returns the experience required to reach the next level.
     *
     * @param Hero $hero
     * @return int
     */
    public function getNextLevelXP(Hero $hero): int
    {
        $currentLevel = $this->getHeroLevel($hero);
        $nextLevel = $currentLevel + 1;
        return $this->getXpForLevel($nextLevel) ?: 99999;
    }

    /**
     * Returns the experience required for each level.
     *
     * @return Collection
     */
    public function getExperienceLevels(): Collection
    {
        return collect([
            [
                'level' => 0,
                'xp' => 0,
            ],
            [
                'level' => 1,
                'xp' => 200,
            ],
            [
                'level' => 2,
                'xp' => 700,
            ],
            [
                'level' => 3,
                'xp' => 1200,
            ],
            [
                'level' => 4,
                'xp' => 1750,
            ],
            [
                'level' => 5,
                'xp' => 2300,
            ],
            [
                'level' => 6,
                'xp' => 2900,
            ],
            [
                'level' => 7,
                'xp' => 3500,
            ],
            [
                'level' => 8,
                'xp' => 4250,
            ],
            [
                'level' => 9,
                'xp' => 5000,
            ],
            [
                'level' => 10,
                'xp' => 6000,
            ],
            [
                'level' => 11,
                'xp' => 7500,
            ],
            [
                'level' => 12,
                'xp' => 10000,
            ],
        ]);
    }

    /**
     * Returns the passive hero perk coefficient.
     *
     * @param string $perkType
     * @return float
     */
    protected function getPassiveCoefficient(string $perkType): float
    {
        $skills = $this->heroHelper->getSkills()->keyBy('perk_type');

        if (isset($skills[$perkType])) {
            return $skills[$perkType]['coefficient'];
        }

        return 0;
    }

    /**
     * The skill bonus for a perk, after the hero bonus multiplier, e.g. "+1.50% food production".
     */
    public function getPassiveDescription(Hero $hero, string $perkType): string
    {
        $perkValue = $this->getHeroPerkMultiplier($hero->dominion, $perkType);
        $helpString = sprintf(
            $this->heroHelper->getPassiveHelpString($perkType),
            number_format($perkValue * 100, 2)
        );

        return $helpString;
    }

    public function getUnlockableUpgradeCount(Hero|null $hero): int
    {
        if ($hero === null) {
            return 0;
        }

        $heroLevel = $this->getHeroLevel($hero);
        $openLevels = array_filter(
            $this->getUpgradeSlots($hero),
            fn ($upgrade, $level) => $upgrade === null && $level <= $heroLevel,
            ARRAY_FILTER_USE_BOTH
        );

        return count($openLevels);
    }

    /**
     * Upgrade slots by level: every level with at least one active, slot-consuming upgrade
     * available to the hero's class, mapped to the upgrade chosen there (or null).
     * Directives are free picks and never take a slot.
     *
     * @return array<int, HeroUpgrade|null>
     */
    public function getUpgradeSlots(Hero $hero): array
    {
        $slotLevels = $this->heroHelper->getHeroUpgradesByClass($hero->class)
            ->where('active', true)
            ->where('type', '!=', 'directive')
            ->where('level', '>', 0)
            ->pluck('level')
            ->unique()
            ->sort()
            ->values();

        $chosen = $hero->upgrades->where('type', '!=', 'directive')->keyBy('level');

        $slots = [];
        foreach ($slotLevels as $level) {
            $slots[$level] = $chosen->get($level);
        }

        return $slots;
    }

    /**
     * Research points an upgrade with the tech_refund perk (Revised Strategy) returns: every
     * purchased tech is reset, the first five are refunded in full and the rest at the perk's
     * percentage. Techs granted by other sources stay and aren't counted.
     */
    public function getTechRefund(Dominion $dominion, HeroUpgrade $upgrade): int
    {
        $refundMultiplier = $upgrade->getPerkValue('tech_refund') / 100;
        if ($refundMultiplier <= 0) {
            return 0;
        }

        $techCount = $dominion->techs->filter(fn ($tech) => $tech->pivot->source_id === null)->count();
        $fullRefundCount = min($techCount, 5);
        $partialRefundCount = $techCount - $fullRefundCount;
        $techCost = app(TechCalculator::class)->getTechCost($dominion);

        return (int) ($techCost * ($fullRefundCount + ($partialRefundCount * $refundMultiplier)));
    }

    /**
     * Level-0 upgrades belong to a class and only come with a change to it (see
     * getClassChangePreview()), so they are never unlocked in a slot.
     */
    public function canUnlockUpgrade(Hero $hero, HeroUpgrade $upgrade): bool
    {
        if (!$upgrade->active || (int) $upgrade->level === 0) {
            return false;
        }

        if (count($upgrade->classes) && !in_array($hero->class, $upgrade->classes)) {
            return false;
        }

        $heroLevel = $this->getHeroLevel($hero);
        $levelsUnlocked = $hero->upgrades->where('type', '!=', 'directive')->pluck('level')->all();

        return $heroLevel >= $upgrade->level && !in_array($upgrade->level, $levelsUnlocked);
    }

    public function getBaseCombatStats(int $level = 0): array
    {
        return [
            'health' => 80 + (2 * $level),
            'attack' => 40,
            'defense' => 20,
            'evasion' => 10,
            'focus' => 10,
            'counter' => 10,
            'recover' => 20,
        ];
    }

    public function getHeroCombatStats(Hero $hero): array
    {
        $combatStats = $this->getBaseCombatStats($this->getCombatLevel($hero));

        foreach ($this->getLoadoutStatBonuses($hero) as $stat => $bonus) {
            $combatStats[$stat] += $bonus;
        }

        return $combatStats;
    }

    /**
     * The hero's level for combat purposes: its hero level.
     */
    public function getCombatLevel(Hero $hero): int
    {
        return (int) $this->getHeroLevel($hero);
    }

    /**
     * Everything the hero can currently equip. This is the only place that decides access,
     * so sources other than levels belong here.
     *
     * @return array<string, LoadoutOption> keyed by option key
     */
    public function getAvailableLoadoutOptions(Hero $hero, ?LoadoutSlot $slot = null): array
    {
        $combatLevel = $this->getCombatLevel($hero);
        $loadouts = app(HeroSkillLoadouts::class);
        $options = app(CombatRegistry::class)->loadoutOptions($slot);

        if ($slot === null || $slot === LoadoutSlot::Gear) {
            $options += $this->getRelicLoadoutOptions($hero);
        }

        return array_filter(
            $options,
            function (LoadoutOption $option) use ($hero, $combatLevel, $loadouts) {
                if (!$this->isLoadoutSlotEnabled($option->slot)) {
                    return false;
                }

                $requiredSkill = $loadouts->skillFor($option->key);
                if ($requiredSkill !== null) {
                    return $this->heroHelper->getSkills()[$requiredSkill]['enabled']
                        && $this->getSkillRank($hero, $requiredSkill) >= $option->level;
                }

                $requiredClass = $loadouts->classFor($option->key);
                if ($requiredClass !== null && ($hero->class !== $requiredClass || !($this->heroHelper->getClasses()[$requiredClass]['enabled'] ?? false))) {
                    return false;
                }

                return $combatLevel >= $option->level;
            }
        );
    }

    /**
     * Gear made from the dominion's equipment relics: held and not listed for sale. Each is
     * keyed relic_{id} and opens at the same level as crafted gear.
     *
     * @return array<string, LoadoutOption> keyed by option key
     */
    public function getRelicLoadoutOptions(Hero $hero): array
    {
        $dominion = $hero->dominion;

        if ($dominion === null) {
            return [];
        }

        $relicHelper = app(RelicHelper::class);
        $options = [];

        foreach ($dominion->relics as $relic) {
            if (!$relic->isEquipment() || !$relic->isHeld() || $relic->is_listed) {
                continue;
            }

            $item = $relicHelper->getEquipmentItem($relic->item_key);

            if ($item === null) {
                continue;
            }

            $options[$relic->loadoutKey()] = new LoadoutOption(
                $relic->loadoutKey(),
                LoadoutSlot::Gear,
                HeroLoadoutOptions::GEAR_LEVEL,
                $item['icon'],
                $relic->name,
                $item['stats'],
            );
        }

        return $options;
    }

    /**
     * How many options of a kind the hero can bring at their combat level.
     */
    public function getLoadoutSlotCapacity(Hero $hero, LoadoutSlot $slot): int
    {
        if (!$this->isLoadoutSlotEnabled($slot)) {
            return 0;
        }

        return $slot->capacityAt($this->getCombatLevel($hero));
    }

    /**
     * Whether heroes can equip this kind of option yet (config `heroes.loadout_slots`).
     * Disabled slots are shown as coming soon and nothing in them reaches a battle.
     */
    public function isLoadoutSlotEnabled(LoadoutSlot $slot): bool
    {
        return in_array($slot->value, config('heroes.loadout_slots', []), true);
    }

    /**
     * Whether gear leaves a hero's evasion at 0 or more. Evasion can't go negative, so gear
     * that each costs evasion (Greatsword and Plate Armor) can't be worn together.
     *
     * @param LoadoutOption[] $gear
     */
    public function gearKeepsEvasion(array $gear): bool
    {
        $evasion = $this->getBaseCombatStats()['evasion'];

        foreach ($gear as $option) {
            $evasion += $option->stats[Stat::Evasion->value] ?? 0;
        }

        return $evasion >= 0;
    }

    /**
     * The options the hero has equipped, by slot value. Anything stored that the hero can no
     * longer equip is left out, as is anything beyond a slot's capacity, and gear that would
     * take evasion below 0.
     *
     * @return array<string, LoadoutOption[]>
     */
    public function getLoadout(Hero $hero): array
    {
        $loadout = [];

        foreach (LoadoutSlot::cases() as $slot) {
            $keys = array_unique(array_filter((array) ($hero->loadout[$slot->value] ?? [])));
            $available = $this->getAvailableLoadoutOptions($hero, $slot);
            $equipped = array_values(array_intersect_key($available, array_flip($keys)));

            $equipped = array_slice($equipped, 0, $this->getLoadoutSlotCapacity($hero, $slot));

            if ($slot === LoadoutSlot::Gear) {
                $equipped = array_reduce($equipped, fn (array $kept, LoadoutOption $option) => $this->gearKeepsEvasion([...$kept, $option]) ? [...$kept, $option] : $kept, []);
            }

            $loadout[$slot->value] = $equipped;
        }

        return $loadout;
    }

    /**
     * Combat stat changes from the hero's equipped gear.
     *
     * @return array<string, int> keyed by Stat value
     */
    public function getLoadoutStatBonuses(Hero $hero): array
    {
        $bonuses = [];

        foreach ($this->getLoadout($hero) as $options) {
            foreach ($options as $option) {
                foreach ($option->stats as $stat => $value) {
                    $bonuses[$stat] = ($bonuses[$stat] ?? 0) + $value;
                }
            }
        }

        return $bonuses;
    }

    /**
     * Loadout slots sitting empty that the hero could fill right now.
     */
    public function getEmptyLoadoutSlotCount(Hero|null $hero): int
    {
        if ($hero === null) {
            return 0;
        }

        $loadout = $this->getLoadout($hero);
        $count = 0;

        foreach (LoadoutSlot::cases() as $slot) {
            $equipped = count($loadout[$slot->value]);
            $unequipped = count($this->getAvailableLoadoutOptions($hero, $slot)) - $equipped;

            $count += min($this->getLoadoutSlotCapacity($hero, $slot) - $equipped, $unequipped);
        }

        return $count;
    }

    /**
     * Slot values with options the hero can equip now but couldn't at the given experience,
     * or with room for more of them (the second gear slot). Compares options rather than
     * levels because signatures depend on skill rank.
     *
     * @return string[]
     */
    public function getNewLoadoutSlots(Hero $hero, float $previousExperience): array
    {
        $previousHero = clone $hero;
        $previousHero->experience = $previousExperience;

        $newOptions = array_diff_key(
            $this->getAvailableLoadoutOptions($hero),
            $this->getAvailableLoadoutOptions($previousHero)
        );
        $newSlots = array_map(fn (LoadoutOption $option) => $option->slot, $newOptions);

        foreach (LoadoutSlot::cases() as $slot) {
            if ($this->getLoadoutSlotCapacity($hero, $slot) > $this->getLoadoutSlotCapacity($previousHero, $slot)) {
                $newSlots[] = $slot;
            }
        }

        return array_values(array_map(
            fn (LoadoutSlot $slot) => $slot->value,
            array_filter(LoadoutSlot::cases(), fn (LoadoutSlot $slot) => in_array($slot, $newSlots, true))
        ));
    }

    public function calculateRatingChange(float $currentRating, float $opponentRating, float $result): int
    {
        $k = 32;
        $expected = 1 / (1 + pow(10, ($opponentRating - $currentRating) / 480));
        $newRating = $currentRating + $k * ($result - $expected);

        return round($newRating);
    }
}
