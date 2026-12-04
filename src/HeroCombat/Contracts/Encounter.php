<?php

namespace OpenDominion\HeroCombat\Contracts;

use OpenDominion\HeroCombat\Engine\Battle;
use OpenDominion\HeroCombat\Engine\CombatantState;
use OpenDominion\HeroCombat\Engine\EncounterContext;
use OpenDominion\HeroCombat\Engine\Victory\VictoryCondition;

interface Encounter
{
    public function key(): string;

    public function name(): string;

    public function source(): string;

    /**
     * Enemies to spawn on the opposing team.
     *
     * @return array<int, array{template: string, name?: string, stats?: array<string, int>, effects?: array<string, array<string, mixed>>}>
     */
    public function roster(EncounterContext $context): array;

    /**
     * Extra ability keys granted to a player combatant for this encounter.
     *
     * @param string[] $heroSkills skills the hero has ranked
     * @param string|null $heroClass the hero's class
     * @return string[]
     */
    public function playerGrants(CombatantState $player, array $heroSkills, ?string $heroClass): array;

    /** Heroes required on the players' side. Above 1, a pilot must bring realmmates' heroes. */
    public function minPartySize(): int;

    /** Heroes allowed on the players' side. Above 1, a pilot may bring realmmates' heroes. */
    public function maxPartySize(): int;

    /**
     * Effects applied to a player combatant for this encounter (e.g. a skill- or class-based resistance).
     *
     * @param string[] $heroSkills skills the hero has ranked
     * @param string|null $heroClass the hero's class
     * @return array<string, array<string, mixed>> effect key => instance data
     */
    public function playerEffects(CombatantState $player, array $heroSkills, ?string $heroClass): array;

    public function victoryCondition(): VictoryCondition;

    public function onTurnEnd(Battle $battle): void;

    /** Narrative line logged when the players' team wins, if any. */
    public function victoryMessage(): ?string;
}
