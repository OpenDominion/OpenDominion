<?php

namespace OpenDominion\Tests\Traits;

use OpenDominion\HeroCombat\Content\Loadouts\LoadoutSlot;

/**
 * Turns on every hero progression feature that config may hold back (all loadout slots),
 * for tests of those features themselves.
 */
trait EnablesFullHeroProgression
{
    protected function enableFullHeroProgression(): void
    {
        config([
            'heroes.loadout_slots' => array_map(fn (LoadoutSlot $slot) => $slot->value, LoadoutSlot::cases()),
        ]);
    }
}
