<?php

namespace OpenDominion\Services\Dominion\Actions;

use DB;
use Illuminate\Support\Collection;
use LogicException;
use OpenDominion\Calculators\Dominion\HeroCalculator;
use OpenDominion\Exceptions\GameException;
use OpenDominion\Helpers\HeroHelper;
use OpenDominion\HeroCombat\Content\Loadouts\LoadoutSlot;
use OpenDominion\HeroCombat\Engine\ActionValidator;
use OpenDominion\HeroCombat\Engine\Battle;
use OpenDominion\HeroCombat\Engine\CombatantState;
use OpenDominion\HeroCombat\Registry\CombatRegistry;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\DominionSpell;
use OpenDominion\Models\DominionTech;
use OpenDominion\Models\Hero;
use OpenDominion\Models\HeroBattle;
use OpenDominion\Models\HeroCombatant;
use OpenDominion\Models\HeroHeroUpgrade;
use OpenDominion\Models\HeroUpgrade;
use OpenDominion\Models\Relic;
use OpenDominion\Models\Spell;
use OpenDominion\Services\Dominion\HeroBattleService;
use OpenDominion\Services\Dominion\HistoryService;
use OpenDominion\Traits\DominionGuardsTrait;

class HeroActionService
{
    use DominionGuardsTrait;

    /** @var HeroCalculator */
    protected $heroCalculator;

    /** @var HeroHelper */
    protected $heroHelper;

    /**
     * HeroActionService constructor.
     */
    public function __construct()
    {
        $this->heroCalculator = app(HeroCalculator::class);
        $this->heroHelper = app(HeroHelper::class);
    }

    /**
     * Does a hero upgrade unlock action for a Dominion.
     *
     * @param Dominion $dominion
     * @param string $key
     * @return array
     * @throws LogicException
     * @throws GameException
     */
    public function unlock(Dominion $dominion, string $key): array
    {
        $this->guardLockedDominion($dominion);

        if ($dominion->hero === null) {
            throw new GameException('You have not selected a hero.');
        }

        // Get the upgrade information
        $upgrade = HeroUpgrade::query()
            ->where('key', $key)
            ->first();
        if ($upgrade == null) {
            throw new LogicException('Failed to find hero upgrade ' . $key);
        }

        // Check prerequisites
        if (!$this->heroCalculator->canUnlockUpgrade($dominion->hero, $upgrade)) {
            throw new GameException('You do not meet the requirements to unlock this hero upgrade.');
        }

        DB::transaction(function () use ($dominion, $upgrade) {
            HeroHeroUpgrade::create([
                'hero_id' => $dominion->hero->id,
                'hero_upgrade_id' => $upgrade->id
            ]);

            $this->applyUpgradeEffects($dominion, $upgrade);

            $dominion->save([
                'event' => HistoryService::EVENT_ACTION_HERO,
                'action' => $upgrade->key
            ]);
        });

        return [
            'message' => sprintf(
                'You have unlocked %s.',
                $upgrade->name
            )
        ];
    }

    /**
     * Replaces the combat loadout of a Dominion's hero. The next battle the hero enters uses
     * it, whoever is piloting; battles already underway are unaffected.
     *
     * @param Dominion $dominion
     * @param string|null $technique
     * @param string|null $ability
     * @param string[] $gear
     * @return array
     * @throws GameException
     */
    public function updateLoadout(Dominion $dominion, ?string $technique, ?string $ability, array $gear): array
    {
        $this->guardLockedDominion($dominion);

        if ($dominion->hero === null) {
            throw new GameException('You have not selected a hero.');
        }

        $gearCapacity = $this->heroCalculator->getLoadoutSlotCapacity($dominion->hero, LoadoutSlot::Gear);
        if (count($gear) > $gearCapacity) {
            throw new GameException($gearCapacity === 1 ? 'You can only bring one piece of gear.' : "You can only bring {$gearCapacity} pieces of gear.");
        }

        if (count($gear) !== count(array_unique($gear))) {
            throw new GameException('You can only bring one of each piece of gear.');
        }

        $loadout = [
            LoadoutSlot::Technique->value => $technique ?: null,
            LoadoutSlot::Ability->value => $ability ?: null,
            LoadoutSlot::Gear->value => array_values($gear),
        ];

        $relicGear = $this->getRelicGear($dominion, $loadout[LoadoutSlot::Gear->value]);
        foreach ($relicGear as $relic) {
            if ($relic->is_listed) {
                throw new GameException("Unlist {$relic->name} before equipping it.");
            }
        }

        foreach ($loadout as $slotValue => $keys) {
            $slot = LoadoutSlot::from($slotValue);
            if (array_filter((array) $keys) !== [] && !$this->heroCalculator->isLoadoutSlotEnabled($slot)) {
                throw new GameException(ucfirst($this->heroHelper->getLoadoutSlotPhrase([$slotValue])) . ' are coming soon.');
            }

            $available = $this->heroCalculator->getAvailableLoadoutOptions($dominion->hero, $slot);

            foreach (array_filter((array) $keys) as $key) {
                if (!isset($available[$key])) {
                    throw new GameException('You do not meet the requirements to equip that combat upgrade.');
                }
            }
        }

        $availableGear = $this->heroCalculator->getAvailableLoadoutOptions($dominion->hero, LoadoutSlot::Gear);
        $gearOptions = array_map(fn (string $key) => $availableGear[$key], $loadout[LoadoutSlot::Gear->value]);
        if (!$this->heroCalculator->gearKeepsEvasion($gearOptions)) {
            throw new GameException('That gear would take your evasion below 0.');
        }

        DB::transaction(function () use ($dominion, $loadout, $relicGear) {
            $dominion->hero->loadout = $loadout;
            $dominion->hero->save();

            // Equipping a relic binds it for good
            foreach ($relicGear as $relic) {
                if (!$relic->is_bound) {
                    $relic->is_bound = true;
                    $relic->save();
                }
            }

            $dominion->save([
                'event' => HistoryService::EVENT_ACTION_HERO,
                'action' => 'loadout'
            ]);
        });

        return [
            'message' => 'Your combat loadout has been updated.'
        ];
    }

    /**
     * Does a create hero action for a Dominion. A hero starts as an enabled basic class.
     *
     * @throws LogicException
     * @throws GameException
     */
    public function create(Dominion $dominion, string $name, string $class): array
    {
        $this->guardLockedDominion($dominion);

        if (!$dominion->heroes->isEmpty()) {
            throw new GameException('You can only have one hero at a time.');
        }

        $selectedClass = $this->heroHelper->getBasicClasses()->get($class);
        if ($selectedClass === null) {
            throw new LogicException('Failed to find hero class ' . $class);
        }

        DB::transaction(function () use ($dominion, $name, $selectedClass) {
            $dominion->heroes()->create([
                'name' => $name,
                'class' => $selectedClass['key'],
                'skills' => [],
            ]);

            $dominion->save([
                'event' => HistoryService::EVENT_ACTION_HERO_CREATE,
                'action' => $selectedClass['key']
            ]);
        });

        return [
            'message' => sprintf(
                'You have selected the %s hero.',
                $selectedClass['name']
            )
        ];
    }

    /**
     * Applies an upgrade's one-off effects when the hero gains it: a status effect spell, or an
     * immediate effect such as Revised Strategy's tech reset and refund. The caller saves the
     * dominion.
     */
    protected function applyUpgradeEffects(Dominion $dominion, HeroUpgrade $upgrade): void
    {
        if ($upgrade->type === 'effect') {
            $statusEffectSpell = Spell::where('key', $upgrade->key)->first();
            if ($statusEffectSpell !== null) {
                DominionSpell::create([
                    'dominion_id' => $dominion->id,
                    'spell_id' => $statusEffectSpell->id,
                    'duration' => $statusEffectSpell->duration,
                    'cast_by_dominion_id' => $dominion->id,
                ]);
            }
        }

        if ($upgrade->type === 'immediate' && $upgrade->getPerkValue('tech_refund')) {
            $dominion->resource_tech += $this->heroCalculator->getTechRefund($dominion, $upgrade);
            DominionTech::where('dominion_id', $dominion->id)->whereNull('source_id')->delete();
            $dominion->unsetRelation('techs');
        }
    }

    /**
     * Changes the hero's class. Before the round starts this is free. After it, the one change
     * per round halves the hero's level, clears upgrade picks above the new level, returns every
     * skill to rank 0 (refunding its Renown, which is derived from ranks) and grants the new
     * class's directives, such as the Scion's Disarmament.
     *
     * @param string[] $upgradeKeys optional level-0 upgrades of the new class to take with the
     *     change (Scion's Revised Strategy); offered only here
     * @throws GameException
     */
    public function changeClass(Dominion $dominion, string $class, array $upgradeKeys = []): array
    {
        $this->guardLockedDominion($dominion);

        if ($dominion->hero === null) {
            throw new GameException('You have not selected a hero.');
        }

        $definition = $this->heroHelper->getClasses()->get($class);

        $newLevel = DB::transaction(function () use ($dominion, $class, $upgradeKeys) {
            $hero = Hero::query()->whereKey($dominion->hero->id)->lockForUpdate()->firstOrFail();
            $hero->setRelation('dominion', $dominion);

            $blocker = $this->heroCalculator->getClassChangeBlocker($hero, $class);
            if ($blocker !== null) {
                throw new GameException($blocker);
            }

            $preview = $this->heroCalculator->getClassChangePreview($hero, $class);

            $chosenUpgrades = $preview['optionalUpgrades']->whereIn('key', $upgradeKeys);
            if ($chosenUpgrades->count() !== count(array_unique($upgradeKeys))) {
                throw new GameException('That upgrade is not offered with this class change.');
            }

            HeroHeroUpgrade::query()
                ->where('hero_id', $hero->id)
                ->whereIn('hero_upgrade_id', $preview['clearedUpgrades']->pluck('id'))
                ->delete();

            foreach ($preview['grantedUpgrades']->concat($chosenUpgrades) as $upgrade) {
                HeroHeroUpgrade::create([
                    'hero_id' => $hero->id,
                    'hero_upgrade_id' => $upgrade->id,
                ]);
                $this->applyUpgradeEffects($dominion, $upgrade);
            }

            if ($dominion->round->hasStarted()) {
                $hero->experience = $preview['experience'];
                $hero->skills = [];
                $hero->class_changed_at = now();
            }

            $hero->class = $class;
            $hero->save();

            $dominion->setRelation('hero', $hero->refresh());
            $dominion->save([
                'event' => HistoryService::EVENT_ACTION_HERO_CLASS_CHANGE,
                'action' => $class,
            ]);

            return $preview['level'];
        });

        return [
            'message' => sprintf(
                'Your hero is now a level %d %s.',
                $newLevel,
                $definition['name']
            ),
        ];
    }

    /**
     * Buys the next rank of a skill with Renown. Ranks are permanent: there is no respec.
     *
     * @throws GameException
     */
    public function rankUpSkill(Dominion $dominion, string $skill): array
    {
        $this->guardLockedDominion($dominion);

        if ($dominion->hero === null) {
            throw new GameException('You have not selected a hero.');
        }

        $rank = DB::transaction(function () use ($dominion, $skill) {
            // Lock the hero so two rank-ups at once can't both spend the same Renown
            $hero = Hero::query()->whereKey($dominion->hero->id)->lockForUpdate()->firstOrFail();
            $hero->setRelation('dominion', $dominion);

            $blocker = $this->heroCalculator->getRankUpBlocker($hero, $skill);
            if ($blocker !== null) {
                throw new GameException($blocker);
            }

            $skills = $hero->skills ?? [];
            $skills[$skill] = $this->heroCalculator->getSkillRank($hero, $skill) + 1;
            $hero->skills = $skills;
            $hero->save();

            $dominion->setRelation('hero', $hero);
            $dominion->save([
                'event' => HistoryService::EVENT_ACTION_HERO,
                'action' => $skill,
            ]);

            return $skills[$skill];
        });

        return [
            'message' => sprintf(
                '%s is now rank %d.',
                $this->heroHelper->getSkillDisplayName($skill),
                $rank
            ),
        ];
    }

    public function updateCombatant(Dominion $dominion, HeroCombatant $combatant, string $strategy, bool $automated)
    {
        $this->guardLockedDominion($dominion);

        if (!$combatant->isControlledBy($dominion)) {
            throw new GameException('You cannot change settings for another hero.');
        }

        if ($combatant->battle->finished) {
            throw new GameException('You cannot change settings for a battle that has ended.');
        }

        if ($combatant->time_bank <= 0 && $automated == false) {
            throw new GameException('You ran out of time and can no longer set manual actions.');
        }

        $registry = app(CombatRegistry::class);
        if (!$registry->hasStrategy($strategy) || !$registry->strategy($strategy)->playerSelectable()) {
            throw new GameException('Invalid strategy.');
        }

        $combatant->strategy = $strategy;
        $combatant->automated = $automated;
        $combatant->save();
    }

    public function queueAction(Dominion $dominion, HeroCombatant $combatant, ?HeroCombatant $target, string $action)
    {
        $this->guardLockedDominion($dominion);

        if (!$combatant->isControlledBy($dominion)) {
            throw new GameException('You cannot queue actions for another hero.');
        }

        if ($combatant->battle->finished) {
            throw new GameException('You cannot queue actions for a battle that has ended.');
        }

        if ($target !== null && $combatant->hero_battle_id !== $target->hero_battle_id) {
            throw new GameException('Invalid target.');
        }

        if ($combatant->time_bank <= 0) {
            throw new GameException('You ran out of time and can no longer set manual actions.');
        }

        $registry = app(CombatRegistry::class);
        if (!$registry->hasAbility($action) || !$registry->ability($action)->selectable()) {
            throw new GameException('Invalid action.');
        }

        $battle = app(HeroBattleService::class)->loadBattle($combatant->battle);
        $actor = $battle->combatant($combatant->id);
        $ability = $registry->ability($action);

        if (!(new ActionValidator($battle))->canQueue($actor, $action)) {
            throw new GameException('You cannot use that action right now.');
        }

        $targetState = $battle->combatant($target?->id);
        if (!$battle->targets->isValidChoice($actor, $ability, $targetState)) {
            throw new GameException('Invalid target.');
        }

        $actions = $combatant->actions ?? [];
        if (count($actions) >= 6) {
            throw new GameException('You cannot queue more than 6 actions.');
        }

        if ($ability->onePerTeam() && $this->allyHasQueued($battle, $actor, $action, count($actions))) {
            throw new GameException("Only one hero can use {$ability->name()} each turn.");
        }

        $actions[] = [
            'ability' => $action,
            'target' => $ability->targetRule()->needsChosenTarget() ? $targetState?->id : null,
        ];
        $combatant->actions = $actions;
        $combatant->automated = false;
        $combatant->save();
    }

    /**
     * Queues one action for each hero the dominion controls in a battle, all or none. Every
     * living hero it controls must have an order unless that hero is on autopilot; an order
     * for a hero on autopilot takes it off autopilot, as queueing a single action does.
     *
     * @param array<int, array{action: string, target?: int|null}> $orders combatant id => order
     */
    public function queueOrders(Dominion $dominion, HeroBattle $battle, array $orders): void
    {
        $this->guardLockedDominion($dominion);

        if ($battle->finished) {
            throw new GameException('You cannot queue actions for a battle that has ended.');
        }

        $controlled = $battle->combatants()
            ->where('controller_dominion_id', $dominion->id)
            ->where('current_health', '>', 0)
            ->get()
            ->keyBy('id');

        foreach (array_keys($orders) as $combatantId) {
            if (!$controlled->has($combatantId)) {
                throw new GameException('You cannot queue actions for another hero.');
            }
        }

        $missing = $controlled
            ->reject(fn (HeroCombatant $combatant) => $combatant->automated || $combatant->time_bank <= 0 || isset($orders[$combatant->id]))
            ->pluck('name');
        if ($missing->isNotEmpty()) {
            throw new GameException('Choose an action for ' . $missing->implode(' and ') . ' before locking in.');
        }

        DB::transaction(function () use ($dominion, $battle, $orders, $controlled) {
            foreach ($orders as $combatantId => $order) {
                $target = isset($order['target']) ? $battle->combatants()->find($order['target']) : null;
                if (isset($order['target']) && $target === null) {
                    throw new GameException('Invalid target.');
                }

                $this->queueAction($dominion, $controlled->get($combatantId), $target, $order['action']);
            }
        });
    }

    /**
     * Whether a teammate already has the ability queued for the same turn: the queue slot at
     * `$slot`, as the actor's next action would occupy it.
     */
    protected function allyHasQueued(Battle $battle, CombatantState $actor, string $action, int $slot): bool
    {
        foreach ($battle->alliesOf($actor, includeSelf: false) as $ally) {
            if (($ally->queue[$slot]['ability'] ?? null) === $action) {
                return true;
            }
        }

        return false;
    }

    public function dequeueAction(Dominion $dominion, HeroCombatant $combatant, int $index)
    {
        $this->guardLockedDominion($dominion);

        if (!$combatant->isControlledBy($dominion)) {
            throw new GameException('You cannot delete actions for another hero.');
        }

        if ($combatant->battle->finished) {
            throw new GameException('You cannot delete actions for a battle that has ended.');
        }

        $actions = $combatant->actions ?? [];
        if (!isset($actions[$index])) {
            throw new GameException('Invalid action.');
        }

        array_splice($actions, $index, 1);
        $combatant->actions = $actions;
        $combatant->save();
    }

    /**
     * The dominion's held relics named among the chosen gear keys.
     *
     * @param string[] $gearKeys
     * @return Collection<int, Relic>
     */
    protected function getRelicGear(Dominion $dominion, array $gearKeys): Collection
    {
        $relicIds = collect($gearKeys)
            ->filter(fn (string $key) => str_starts_with($key, Relic::LOADOUT_KEY_PREFIX))
            ->map(fn (string $key) => (int) substr($key, strlen(Relic::LOADOUT_KEY_PREFIX)))
            ->all();

        if ($relicIds === []) {
            return collect();
        }

        return $dominion->relics()->held()->whereIn('id', $relicIds)->get();
    }
}
