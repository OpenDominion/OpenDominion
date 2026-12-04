<?php

namespace OpenDominion\HeroCombat\Content;

use OpenDominion\HeroCombat\Contracts\Encounter;
use OpenDominion\HeroCombat\Engine\Battle;
use OpenDominion\HeroCombat\Engine\CombatantState;
use OpenDominion\HeroCombat\Engine\Victory\LastTeamStanding;
use OpenDominion\HeroCombat\Engine\Victory\VictoryCondition;

abstract class AbstractEncounter implements Encounter
{
    public function source(): string
    {
        return '';
    }

    public function playerGrants(CombatantState $player, array $heroSkills, ?string $heroClass): array
    {
        return [];
    }

    public function minPartySize(): int
    {
        return 1;
    }

    public function maxPartySize(): int
    {
        return 1;
    }

    public function playerEffects(CombatantState $player, array $heroSkills, ?string $heroClass): array
    {
        return [];
    }

    public function victoryCondition(): VictoryCondition
    {
        return new LastTeamStanding();
    }

    public function onTurnEnd(Battle $battle): void
    {
    }

    public function victoryMessage(): ?string
    {
        return null;
    }
}
