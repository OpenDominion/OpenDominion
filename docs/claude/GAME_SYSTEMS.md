# Game Systems Reference

## Hourly Tick System

The game tick (`php artisan game:tick`) runs every hour and is the core game engine.

### Tick Flow (TickService::tickHourly)

```
1. Reset daily bonuses (platinum/land/actions) if round start hour
2. For each active round:
   a. performTick() — batch SQL updates from dominion_tick table:
      - Resources: platinum, food, lumber, mana, ore, gems, tech, boats
      - Military: draftees, units 1-4, spies, assassins, wizards, archmages
      - Land: plain, mountain, swamp, cavern, forest, hill, water
      - Buildings: 16+ types (home, farm, smithy, tower, etc.)
      - Status: prestige, morale, spy_strength, wizard_strength, resilience
      - Meters: fireball_meter, lightning_bolt_meter, relic_search_meter
      - Stats: production stats, networth, highest_land_achieved
   b. Decrement spell durations by 1
   c. Decrement queue hours by 1
   d. For each dominion:
      - performSpellEffects() — special spell conversions (burning→rejuvenation, cull the weak, etc.)
      - processRelics() — resolve a full relic Search meter, queue relic_found / relic_max_value
      - cleanupActiveSpells() — delete expired spells, queue notifications
      - cleanupQueues() — apply completed queue resources, queue notifications
      - precalculateTick() — compute next hour's dominion_tick values + save history
      - sendNotifications() — dispatch all queued notifications
3. Expire wars exceeding 120h
4. Check abandoned dominions (move to graveyard)
5. Process hero battles (HeroBattleService)
6. Process hero tournaments (HeroTournamentService)
7. Process completed raids (RaidService)
8. Assign realms for rounds ready for assignment
9. Spawn NPDs for active-soon rounds
```

### Daily Tasks (within tick, at round start hour)
- Move inactive dominions to graveyard (3+ days old, 3+ days offline)
- Spawn wonders every 3 days
- Update active player counts for realms/raids
- Update daily rankings (human dominions only; bots — `user_id` null — are excluded and any existing bot rows are purged)
- Update Valor rankings

### Pre-calculation System
Each dominion has a `dominion_tick` record that stores projected changes for the next hour.
- Created/updated after every action and after each tick
- Used for batch SQL updates during tick (performance: one UPDATE per column, not per dominion)
- Transaction with 5-retry pessimistic locking

## Queue System

Resources are queued with a delivery delay (typically 12 hours).

| Source | What's Queued | Default Hours | Processing |
|--------|--------------|---------------|------------|
| construction | Building types | 12 | Buildings added to dominion |
| exploration | Land types | 12 | Land added to dominion |
| training | Unit types, spies, wizards, etc. | 12 (9 for basic) | Units added to military |
| invasion | Land, units, resources returning | 12; units and the plunder/prestige/RP travelling with them: minus unit, spell and wonder `faster_return`; land: minus wonder `faster_return` only (`InvasionService::getResourceReturnHours()`) | Land/units/resources return |
| operations | Spell/spy operation tracking | varies | NOT auto-dequeued |
| expedition | Treasure hunt: `resource_ships` plus leftover ore/lumber/gems | 12 (`ShipCalculator::HUNT_HOURS`) | Ships retired, not delivered; resources delivered; `processTreasureHunt` grants the stored haul and sends `expedition_completed` |

Each tick: hours decrement by 1. When hours reach 0, resources are applied and queue row deleted.

**Exception:** queued `resource_ships` (`expedition`) and `resource_warships` (`invasion`) are never delivered. `TickService::precalculateTick` skips them, so ships away are used up and the row just expires. `InfoMapper::mapResources` also skips them, so they never show as returning.

## Event System

### Laravel Events

| Event | Listeners | Trigger |
|-------|-----------|---------|
| `DominionSavedEvent` | `DominionSaved` → recalc networth + precalculate tick | Any dominion save |
| `InfoOpCreatingEvent` | `InfoOpCreating` → marks previous ops as non-latest | New info op created |
| `UserRegisteredEvent` | `SetUserDefaultSettings`, `SendUserRegistrationNotification` | User registration |
| `UserLoggedInEvent` | `ActivitySubscriber` | Login |
| `UserLoggedOutEvent` | `ActivitySubscriber` | Logout |
| `UserFailedLoginEvent` | `ActivitySubscriber` | Failed login |
| `UserActivatedEvent` | `ActivitySubscriber` | Account activation |

### Game Events (GameEvent model)
Persistent records displayed in Town Crier:
- **Types**: invasion, war_declared, war_canceled, wonder_spawned, wonder_attacked, wonder_destroyed, raid_attacked, abandoned, storyline
- **Polymorphic source/target**: Dominion, RoundWonder, Realm, RealmWar, Round
- **Storylines**: staff-written story text posted from the staff round page, now or scheduled for later. They appear only in the round-wide Town Crier under All (not in the type filters, realm or dominion views, or Clairvoyance), and count as unread once their time arrives
- **Invasion land** (`partials/dominion/game-event.blade.php`): the land count shown is what the defender lost (`attacker.landConquered`); hovering it shows the attacker's total gain (`attacker.landGained`, falling back to conquered + generated), since bot-vs-bot hits take less land than they give. The public API exposes both as `land_lost` / `land_gained` (`GameEventMapper::mapInvasion()`)

## Notification System

Two-phase delivery via NotificationService:
1. **Queue phase**: `queueNotification(type, data)` buffers in memory during action processing
2. **Send phase**: `sendNotifications(Dominion, category)` dispatches all queued notifications

### Channels
- **WebNotification** - In-game notification display
- **HourlyEmailDigestNotification** - Batched hourly email
- **IrregularDominionEmailNotification** - Immediate email for urgent events

### Categories
- `general` - System notifications
- `hourly_dominion` - Tick-related (resource production, spell expiry, queue completion)
- `irregular_dominion` - Action-triggered (invasion results, bounty collected)
- `irregular_realm` - Realm events (war declared, wonder destroyed)

User settings control per-type, per-channel delivery: `notifications.{category}.{type}.{ingame|email}`

## Guard System

Three tiers restricting attack range for competitive balance:

| Guard | Range Restriction | Join Delay | Leave Delay | Requirements |
|-------|-------------------|------------|-------------|--------------|
| Royal Guard | 60% | 24h | - | 48h into round |
| Elite Guard | 75% | 24h | - | Royal Guard member |
| Black Guard | None (war ops) | 12h | 12h + 12h | 48h into round |

## War System

```
Declare War → 24h wait → War Active → (up to 120h total)
                                     ↓
                              Cancel Request → 24h wait → War Inactive → 12h cooldown
                                                                        ↓
                                                                 Can Redeclare (48h total wait)
```

War bonuses: increased prestige, OP/DP multipliers, tech gain bonuses during active wars.

## Protection System

New dominions start in protection:
- Cannot be attacked or targeted by hostile ops
- Cannot attack or perform hostile actions
- Can leave protection after 24h (`WAIT_PERIOD_DURATION_IN_HOURS`)
- Daily bonuses available during protection (platinum, land, automated actions)

## Wonder System

Realm-level PvE objectives that grant bonuses:

### Lifecycle
1. **Spawn**: 3 initial wonders at round start (2 Tier1, 1 Tier2)
2. **Growth**: New wonders spawn every 3 days (max 6 concurrent)
3. **Attack**: Dominions deal damage, tracked per-dominion and per-realm
4. **Capture**: When power reaches 0, attacking realm claims wonder
5. **Rebuild**: Wonder rebuilds with new power based on round progress
6. **Sentient**: Some wonders attack back (top 3 damage-dealing realms lose land)

### Tiers
- **Tier2** (75,000 power): Days 0-8
- **S-tier** (150,000 power): Day 9 only (city_of_gold, fountain_of_youth, horn_of_plenty)
- **Tier1** (150,000 power): Day 10+

## Round Perks

Storyline-driven bonuses applied to every dominion in a round, configured per round in the admin UI (Staff → Rounds → show page).
- Stored in `round_perks`; each row = key + value, optionally limited by race alignment and an inclusive `from_day`/`until_day` window (`Round::daysInRound()`)
- Never active before `start_date` (`RoundPerk::appliesTo()` checks `Round::hasStarted()`), since `daysInRound()` reports day 1 pre-round and pre-round protection ticks would otherwise get the bonus; perks show as upcoming until the round starts
- Calculators add `$dominion->getRoundPerkMultiplier('key')` / `getRoundPerkValue('key')` as an explicit `// Round Perks` line next to the racial bonus
- Supported keys live in `RoundPerkHelper::getPerkTypes()`; a new perk type = registry entry + calculator call site. Current keys: offense, defense, platinum/food/lumber/mana/ore/gem/tech_production, wartime_platinum_production (flat %, once if the realm has any active incoming/outgoing war), construction_cost, explore_platinum_cost, invest_bonus, max_population, hero_experience, alchemy_platinum_production_raw, farm_food_production_raw, tower_mana_production_raw, unprotected_boat_platinum_production (flat platinum per unprotected boat — home + returning invasion queue − `getBoatsProtected()` — added to raw platinum, so the platinum multiplier applies; none while a Royal or Elite Guard member, applicants still earn it), sabotage_boats_black_op (flag: Sabotage Boats becomes a black op, see `EspionageCalculator`; flag keys from `RoundPerkHelper::getFlagPerkKeys()` render as "Enabled"), enable_building, disable_building (see below), treasure_hunts (flag: factories ready treasure ships and hunts are allowed; a toggle perk like the building ones, see below)
- Status page shows the round description + all perks (wide card) and active perk values under racial perks in the Information card

### Building land types
- `BuildingHelper::getBuildingTypesByRace()` and `LandHelper::getLandTypesByBuildingType()` are the only building → land type maps; calculators, construct/destroy, info ops, AI and the calculator page all read them
- `BuildingHelper::HOME_LAND_BUILDINGS` (`home`, `shrine`) sit on the race's `home_land_type`; every other building has a fixed land type. With no race, `getBuildingTypesByRace()` omits them (Scribes shows them as race dependent)
- Shrines moved from hill to the home land type in `2026_12_04_040844_move_shrines_to_home_land_type` (deployed between rounds, so only constructed shrines' acres were moved; queues and stored AI configs were left alone)

### Building toggles (`enable_building` / `disable_building`)
- Value is a single building key (validated against `BuildingHelper::getBuildingTypes()` by `SaveRoundPerkRequest`, which rejects comma lists; rendered as the building name). Toggle several buildings with one perk each, so each gets its own name and description
- `BuildingHelper::DISABLED_BY_DEFAULT` (`forest_haven`, `shipyard`) are off unless enabled; `disable_building` turns anything off and wins over enable
- Resolved by `BuildingHelper::isBuildingDisabledInRound()` via `Dominion::getRoundTogglePerks()`: alignment + day window but **without** the `hasStarted()` gate, so they also govern pre-round starting buildings. `treasure_hunts` uses the same method (`ShipCalculator::isTreasureHuntEnabled()`), so pre-round protection readies treasure ships. `isBuildingDisabled()` = race-disabled (`housing_disabled`) OR round-disabled
- Data is always complete: `getBuildingTypes()` / `getBuildingTypesByRace()` list every building, so calculators, `InfoMapper::mapBuildings` (survey ops / copy ops JSON) and the API include disabled buildings
- Frontend only: construction, protection and automation inputs use `getConstructableBuildingTypesByRace()` (disabled buildings never shown); destroy shows a disabled building only if owned; survey/advisor info tables hide a row only when it's disabled in the selected dominion's round **and** has nothing constructed or incoming (so past-round ops still show buildings players had); Scribes lists every building and marks default-off ones disabled

## Ships (Shipyards and Factories)

Two kinds of ship, both fractional resources, both used up when sent (their queue rows just expire). All rules and constants are in `ShipCalculator`.
- **Readying:** 0.025 per building per hour in the tick (`PRODUCTION_PER_BUILDING`), capped at 1 per counted building (`MAX_PER_BUILDING`), rounded up so a part building left by the land cap still readies a whole ship (`getMaxShips`; the 40% offense cap still applies, and a treasure ship is worth the factory-hours spent on it), counting ships **at home only**, so production continues while ships are out. Ships above the cap (lost buildings) are kept. No production modifiers.
  - **Warships** (`resource_warships`): Shipyards (water, default-off building), built plus under construction (both count fully, for production and the cap), up to 20% of total land (`getEffectiveShipyards`). Stat `stat_total_warship_production`.
  - **Treasure ships** (`resource_ships`): Factories, counted up to 10% of total land (`getEffectiveFactories`), only while a `treasure_hunts` round perk applies (`ShipCalculator::isTreasureHuntEnabled(Dominion)`; staff add it per round in admin). Rows on the status page, Clear Sight and the Production advisor still show when the perk has stopped but the dominion holds ships or has a hunt at sea. The factory help text adds the treasure-ship paragraph only with a dominion whose round has the perk (Scribes shows the base text). Stat `stat_total_ship_production`. Bots produce them too but never hunt.
- **Warships** (`warships` input, a row in the Invade page's units table; `InvadeActionService::invade(..., $warships)`): +2% OP per 1% of land in warships sent, max 40% (at 20%). Applied through the transient `Dominion::$warshipsSent`, which `MilitaryCalculator::getOffensivePowerMultiplier` reads, so the 50%, 40% and 5:4 rules and the success check include it. The Invade page's input defaults to all whole warships readied, and its live preview (`InvadeCalculationService`, `warships_offense`) shows only the OP added, in the row's Total OP column. The offense simulator uses `calc['warships_percent']` ("Warships (% of land)"), whose current value is the target's whole warships at home ÷ land from their Clear Sight. It shows only while shipyards are on in the round, and Gryphon Nest % only while `gryphon_nest` is not off (`disable_building`); when only one shows, it shares the War row. An "Include incoming" checkbox (`#offense-use-incoming`, not submitted, on by default so the fields start on incoming when there is a Survey) swaps both fields between `data-current` and `data-incoming`, worked out in `CalculationsController::getBuildingPrefills` (the defense simulator's Guard Tower % has the same checkbox, `#defense-use-incoming`, off by default): incoming counts buildings under construction (Survey) over land plus incoming land (Land Spy); for warships it is the most the shipyards built and under construction can hold (`ShipCalculator::getMaxWarshipsPercentage`, capped at 20%). Warships are always used, even on a failed hit. On success, cargo of 30 ore, 25 lumber and 60 gems per warship is created (not taken from the target). Warships (queued as `resource_warships` on `invasion`) and cargo return in 12h, minus spell and wonder `faster_return`.
- **Treasure hunts** (`ShipActionService::sendExpedition`, Explore page): sends **every** whole treasure ship for 12h (`HUNT_HOURS`), queued as `resource_ships` on `expedition`. One hunt at sea at a time; refused during the 72h relic round lock (`RelicCalculator::isRoundLocked`), under protection, with offensive actions disabled, or with the switch off.
  - **Value:** factory value per hour `V = 4.2 × (2 + day) ÷ ((raw construction platinum + raw lumber cost) ÷ 1000)^1.5` (`getTreasureFactoryValue`; raw costs so the factory discount doesn't feed back). Hunt value = `ships ÷ 0.025 × V` = `ships × 40 × V` (`getTreasureHaulValue`).
  - **Haul** (`spendTreasureValue`, rolled at departure): relics cost their rarity's median, maps 2× that (`MAP_VALUE_MULTIPLIER`). First a guaranteed map at the finder rarity (or the highest that fits), then relics at the finder rarity (or the highest that fits) until not even a common fits; each relic gets the 10% upgrade roll, which with maps on makes it another map instead. Leftover value is split at random into ore, lumber and gems (gems worth 3, `TREASURE_RESOURCE_VALUES`) and queued with the ships. Maps and relics wait in `relic_tracking.treasure_hunt`, never as queue rows (AutomationService and ExploreActionService add every queued row onto the dominion model).
  - **Return:** `TickService::processTreasureHunt()` (before `cleanupQueues`) calls `RelicService::completeTreasureHunt()`: grants maps first, then relics (source `expedition`); any that don't fit the inventory are paid out at their value through `splitTreasureResources`. One `expedition_completed` notification lists the haul (`cleanupQueues` skips the generic one for `expedition`).
  - **Estimate:** the Explore card shows `getTreasureHaulEstimate()` (the haul with no upgrade hits).
  - Hunts no longer reduce exploration cost.
- **Visibility:** only ships at home are revealed (status, clear sight, copy ops, API `ships`/`warships`). Ships away appear only on the owner's pages. Warship UI shows when shipyards are enabled or the dominion has warships at home or away (`showWarships`); treasure ship UI when hunts are on or it has treasure ships at home or at sea (`showTreasureShips`). Old clear sights without the keys render no row.

## Raid System

Time-bound cooperative objectives with multiple tactic types:

### Structure
```
Raid → RaidObjective(s) → RaidObjectiveTactic(s)
                        → RaidContribution(s) per dominion/realm
```

### Tactic Types
hero, investment, exploration, espionage, magic, invasion

### Tactic Bonuses
`raid_objective_tactics.bonuses` holds multipliers keyed by `race`, `tech`, `alignment`, `daily_ranking`, `hero_skill` (any skill the hero has ranked) and `hero_class` (the hero's current class). Only the highest applicable multiplier counts (`RaidCalculator::getTacticBonusMultiplier()`). Before the classes rework `hero_class` held skill keys; migration `2026_12_03_125416` moved them to `hero_skill`, keeping only `scholar`/`scion` under `hero_class`

### Rewards
- Distributed when raid ends via `RaidService::processCompletedRaids()`
- Participation + completion rewards scaled by contribution
- Max 15% per realm, 15% per player

## Hero System

### Classes and Skills
- **Class** (`heroes.class`, `HeroHelper::getClasses()`): playstyle and XP source. Vanguard, Shadow, Champion and Scion; Scholar is no longer a class (`HeroHelper::getClassDisplayName()` falls back to the key for a removed class). A hero is created as a basic class and can change freely before the round starts; after it, once per round (`heroes.class_changed_at`): the level and upgrades stay but XP drops to the level's threshold, every skill rank is refunded, 25% of `heroes.renown` is lost for good (`HeroCalculator::CLASS_CHANGE_RENOWN_LOSS`), and the new class's level-0 directives are granted. The level never drops, so no level's shrine bonus can be earned twice. The class's other level-0 upgrades are optional extras offered only with the change (checkboxes named `upgrades[<class>][]` on the class change page). Scion needs 500 acres conquered, is final, and its Disarmament (`cannot_invade`) blocks invading (`InvasionService::canInvade()`); Revised Strategy (reset purchased techs, refund 5 in full plus 50% of the rest, `HeroCalculator::getTechRefund()`) is its optional extra, so a refund can never fund a surprise invasion. The change happens on its own page (`GET/POST heroes/class`, `dominion.heroes.class`), which previews each available class; the heroes page banner links to it
- **Skills** (`heroes.skills`, skill key => rank, `HeroHelper::getSkills()`): the old classes' passive perks. Every ranked skill gives its full bonus (coefficient × rank). Ranks cost 1,000 Renown each, can't exceed the hero's level, cap at 10, and are permanent (`HeroActionService::rankUpSkill()`, route `dominion.heroes.skills`). Steward and Cartographer (the old Scholar and Scion skills) are disabled but keep historic ranks
- **Renown**: available = `heroes.renown` − 1,000 × Σ ranks. `heroes.renown` is stored, not derived from the level: when a hero gains levels, `Hero::save()` adds 1,000 per level plus the shrine bonus (40% per 1% shrines, up to +200% at 5%, i.e. 3,000 per level), fixed at the shrines it had then. Only the class change takes it away (25%). The `hero_level` notification reports the full gain. Shrines generate nothing hourly. Players never see the word Renown: the frontend shows it as **skill points** (`HeroCalculator::renownToSkillPoints()`, ÷ `RENOWN_PER_RANK`), as whole points plus a progress bar toward the next, and per-level amounts through `HeroHelper::formatSkillPoints()` (one decimal, rounded down)

### Experience Sources
- Per class (`xp` in `HeroHelper::getClasses()`; invasion and exploration per acre, spy and magic per point of strength):

  | Class | Invasion | Exploration | Spy | Magic | Daily ops cap |
  |---|---|---|---|---|---|
  | Vanguard | 2.0 | 1.6 | – | – | – |
  | Shadow | 1.0 | 0.8 | 1.0 | 2.0 | 120 |
  | Champion | 1.0 | 0.8 | 0.5 | 1.0 | 30 |
  | Scion | – | 1.6 | 1.0 | 2.0 | 120 |

- Raid espionage and magic tactics count as ops: strength spent × the spy/magic rate, within the same daily cap (`RaidActionService::grantOpsExperience()`, `HeroCalculator::getCappedRawOpsExperience()`). Raid invasion tactics and wonder damage give no XP. Bounties give every class a flat 10, outside the cap
- Champion also gains a flat 70 for its first PvP battle each round day and 500 for winning a tournament (`daily_battle_xp`/`tournament_win_xp`, `HeroCalculator::getDailyBattleExperience()`/`getTournamentWinExperience()`)
- Ops XP is capped per day by the class (`getDailyOpsXpCap()`, raw XP tracked in `dominions.daily_xp`)
- Multiplied by racial perks, wonders and round perks (not shrines). Defenders no longer lose XP when invaded

### Combat
- Simultaneous-turn battles between teams (1v1 PvP, team PvP, co-op PvE vs encounters) with per-player time banks (2h default)
- Party-enabled encounters let a player bring a realmmate's hero and pilot both. Only `ullyaoth` (World-Eater raid) and the `evil_twin_2v2` practice fight are, and both require the companion (`minPartySize()` = 2)
- PvP queue for 1v1 or 2v2 (one at a time, same round only); in a 2v2 each player pilots their hero plus an identical templated Sellsword that earns nothing. The battles page shows whether someone is waiting, and polls for changes for up to 2 minutes while you're queued or waiting on your opponent's orders
- Tournaments with bracket elimination
- Processed during hourly tick and whenever a player queues an action
- Engine details: see [HERO_COMBAT.md](HERO_COMBAT.md)

### Upgrades
Hero upgrades are permanent dominion bonuses on levels 2, 4 and 6, none of which grant combat stats. The level 1 doctrines (Lead from the Front/Shadows) are inactive and kept only for history; classes replaced them. Level-0 upgrades belong to a class and never take a slot: Scion is granted Disarmament (directive) and may take Revised Strategy with the change; Martyrdom (upgrade and spell) is disabled; Pursuit of Knowledge belongs to the removed Scholar class and is unreachable for now.

### Combat Loadout
Techniques, abilities and gear are separate from upgrades. Access is automatic: Technique I at level 3, Technique II at level 7, a skill's signature at rank 5 in that skill (an ability, or a technique for Healer, Sorcerer and Farmer), a class's signature at level 5 for a hero of that class, Blade Flurry and Whirlwind for every class at level 5, and Gear at level 3 (a second piece at level 7). A hero brings 1 technique, 1 ability and 2 different pieces of gear, chosen on the heroes page and changeable at any time. Only the slots in `heroes.loadout_slots` (`app/config/heroes.php`) can be equipped; for now that's gear, and techniques and abilities show as coming soon. The loadout applies to the next battle, including when a realmmate borrows the hero. See [HERO_COMBAT.md](HERO_COMBAT.md).

### Daily PvP Experience
Champion's reward (the old `heroes.daily_pvp_experience` flag is gone): once per round day, a Champion finishing a PvP hero battle (queue or tournament) with time bank remaining gains its class's flat `daily_battle_xp` (70, no multipliers), win or lose. A Champion that wins a tournament gains a flat `tournament_win_xp` (500). Other classes earn neither.

## Relics
Items a dominion owns the moment it finds them, then keeps, sells, lists to a realmmate or equips on its hero. Code always says Relics; display names, the data file and which sources are on come from `app/config/relics.php`, so a themed round can call them "Plunder". Names and equipment live in `app/data/relics.json`: generated pools for sale-only categories (artifact, jewelry, artwork, text) and a hand-written equipment list with fixed rarity and flat stat points.

- **Sources** (all locked for the first 72h, never involve bots, blocked by the 8-relic inventory cap): info ops and info spells on fresh/stale intel (1% + 0.02% per miss, progress per dominion in `relic_tracking`); Search; plunder on successful invasions at 75%+ range (theme rounds only); treasure hunts (see Ships)
- **Search**: a setting (`settings.relics.search_intensity` 1 or 2, `search_stop_on_find`). Precalc drains that much spy strength per hour (regen is capped at 100 before the drain, so a searcher at full strength settles at 98) and adds `intensity × 4.2 × min(1, SPA / target)` to `relic_search_meter`, where target is `min(1, (day in round + 6) / 50)`. At 100 the tick grants a relic and carries the overflow. A full inventory turns Search off
- **Value**: climbs from the rarity's min to max over 72 ticks, one step per tick passed since `acquired_at` (`Relic::ticksHeld()`), so it holds steady between ticks. The `relic_max_value` notice fires at the tick it maxes out. Market sale only when unbound. Realm listings sell at the rarity min, and a purchase resets the clock
- **Binding**: equipping an equipment relic in a gear slot binds it for good: it can't be sold, listed or stolen even after unequipping, only salvaged for 25% of its min
- **Steal Relic** (theft op, 10% spy strength, theft success/loss formulas): takes one random unbound relic. A successful theft puts the target on high alert for 12h (worked out from the stolen relic's `previous_owner_dominion_id` and `acquired_at`)
- **Visibility**: Disclosure and the realm advisor list held relics under each hero entry (`InfoMapper::mapRelics()`)
- **Treasure maps** (`relics.sources.treasure_maps`, tuning in `relics.treasure_maps`, text in `app/data/treasure_maps.json`): when an info-op or Search find hits the 10% `rarity_upgrade_chance`, `RelicService::grant()` makes it a `treasure_map` relic of the unupgraded rarity instead of raising a tier (a map always pays out at least one upgraded relic). Plunder keeps the plain upgrade. Treasure hunts also bring maps back (see Ships: a guaranteed map when the hunt's value covers one, and upgrade hits become maps). Its `map_state` JSON holds 5 sites (treasure, trap, decoys; built by `TreasureMapService::generateMapState()` so the trap shares no tag with the treasure, blends in with a decoy, and every treasure tag also appears on a decoy), supplies (3 days) and the digs so far. Played at `dominion.relics.map`; each dig is a JSON POST to `dominion.relics.dig` that the server resolves, so the page only learns a site's role once it is dug or the game ends. Decoys cost 1 day and reveal an unrevealed treasure tag as a clue, the trap costs `trap_cost` with no clue. Finding the treasure grants 2 relics (source `treasure_map`, past the inventory cap): one a tier above the map, the other a tier above only on a first-dig win. Out of supplies = map lost. Finished maps get `sold_at` (no `sold_price`) and show in history. Maps can't be sold or salvaged; an unstarted map can be listed, bought and stolen, and the first dig binds it (`is_bound`) so it can't be any more

## Realm Assignment Algorithm

Pre-round player distribution (RealmAssignmentService):

1. Close/dissolve packs
2. Load players with ratings and favorability data
3. Calculate realm count (8-14) based on large pack distribution
4. Place large packs as realm seeds
5. Segregate non-Discord solo players (packed players remain with their packs)
6. Assign remaining packs by compatibility scoring
7. Fill solos by rating balance + playstyle diversity
8. Optimize via 50 iterations of random swap improvement

### Scoring
- **Compatibility**: Favorability matrix + weighted playstyle balance (attacker/converter/explorer/ops); players without a known affinity profile are excluded from playstyle sums and denominators
- **Balance**: Rating deviation from target average
- **Size**: Penalizes full realms, rewards undersize

## AI/NPC System

### Non-Player Dominions (NPDs)
- Spawned in The Graveyard (realm 0) for active-soon rounds at 80% of the human dominion count, with stratified land sizes (420-599 acres, `DominionFactory::NON_PLAYER_LAND_DISTRIBUTION`)
- `DominionFactory::createRandomNonPlayer()` handles name generation/retries; TickService only generates `ai_config` for bots that don't already have one
- Execute building/military/spell actions during `game:ai` command (hourly at :30), skipped per run by `active_chance`
- Draft rate optimized (90% max), elite guard activation at land threshold
- `ai_config['strategy']` selects behaviour; missing = `explorer`

### Explorer NPDs (default)
- Train the defensive unit up to `AIHelper::getDefenseForNonPlayer(round, totalLandIncoming)`, explore, invest, release draftees

### Build instructions (`ai_config['build']`, both strategies)
- Each instruction is `land_type` / `building` / `amount`: below 1 = share of total land, -1 = unlimited (absorbs leftover land; homes only while fully employed), otherwise a building count; processed in order, so earlier instructions claim barren land first
- `building = AIHelper::BARREN` keeps land of that type barren up to `amount` of total land, less buildings already on it (`AIService::getBarrenLandToKeep()`); construction leaves it for later instructions, exploring explores the land type itself, and rezoning treats it as needed land. While peasants outnumber jobs (counting buildings in construction and planned this run), enough is released for 20-job buildings to employ them
- Instructions for buildings the dominion can't construct (race-disabled, or off in the round like shipyards) are skipped by construction, exploring and rezoning (`AIService::isBuildCommandDisabled()`)

### Races housed on barren water (Pirate, `AIHelper::usesBarrenWater()`, `barren_water_population` perk)
- Both strategies: no farms (docks feed them), docks 20-30% (`BARREN_WATER_DOCK_PERCENTAGE_MIN/MAX`), barren water up to 60% water (`BARREN_WATER_PERCENTAGE`, which also maxes the Cannoneer's water DP perk) in place of homes/barracks, then unlimited shipyards (when the round enables them) falling back to unlimited docks
- Spawn (`DominionFactory::getNonPlayerBuildings()`): no farms, homes or guard towers; docks at 30% of land (`BARREN_WATER_STARTING_DOCK_PERCENTAGE`); land not covered by buildings is left barren on the home land type
- Pirate attackers train Cannoneers (elite) for defense; offense is Captains first then Buccaneers with what is left (`offense = ['unit4' => 1.0, 'unit1' => 0.0]`). Captains cost a boat each and only use spare boats: boats at home beyond those needed to carry every Buccaneer at home, returning and in training, with boats returning from invasions covering them first (`AIService::getSpareBoats()`, applied in `trainOffense()` to any unit with a boat cost). No attack spell

### Attacker NPDs (`strategy = attacker`)
- Supported races in `AIHelper::ATTACKER_RACE_SETTINGS` (Orc, Pirate, Spirit, Vampire); config from `AIHelper::generateAttackerConfig()`
- Unit pairing: defensive `unit2` → offensive `unit4`, defensive `unit3` → offensive `unit1` (per-race `unit_pairs` overrides)
- Orc starts unit3/unit1 (Voodoo Magi/Savages) and at 600 prestige keeps Voodoo Magi while splitting offense platinum 50/50 Bone Breakers/Savages (`unit_swap`, applied once and saved by `AIService::applyUnitSwap()`; `offense` may be a unit or ordered platinum shares, `AIHelper::getOffenseMix()`, trained by `AIService::trainOffense()` with earlier units first so draftee shortages fall on later ones). From round day 25, or earlier while military is ≥75% of population (`military_percentage`), Orc's `late_round` settings switch to elites only (Voodoo Magi + Bone Breakers); `AIService::applyLateRound()` saves a `late_round` flag to `ai_config` the first time either condition is met (later runs skip the checks and it never reverts), but reads the unit composition live from `ATTACKER_RACE_SETTINGS` every run (never saved), so setting changes reach bots already in a round. Vampire trains unit2/unit4 (Ghouls/Bloodreavers) all round and casts Feast of Blood before invading
- Build plan: smithy 18%, docks 30-50 when the offensive unit needs boats, towers 9% / ore mines 6% only when a trained unit (including `unit_swap` units) costs mana / ore, unlimited `housing` building (barracks on hill by default, homes on the home land type for Vampire) + one job building (starting homes from spawn are kept); `lumberyard_percentage` overrides the default 3.5% lumberyards (Orc 12%)
- Racial offensive spells live in `attack_spells` and are cast only once the bot will try to send (pre-check passes or a skirmish is due) and targets are in range (`AIService::castAttackSpells()`), not kept up hourly
- Spawned attackers start with 300-350 of their `starting_offense` unit (unit1 by default, unit4 for Vampire; factory networth unit1 is zeroed); another 300-350 queued in training over hours 4-9 (`AIHelper::getAttackerIncomingOffense()`), smithies topped up to 18%, lumberyards topped up to `lumberyard_percentage` when set, and races whose offense needs boats also get 36 boats and 20 docks; new buildings are converted from the most common buildings other than homes/docks/smithies/lumberyards so land totals are unchanged (`AIHelper::getAttackerStartingAttributes()`)
- `starting_spec_ratio` is passed to `DominionFactory::createRandomNonPlayer()` to fix the spec/elite defense split (0 = elites only, used by Orc and Vampire); the factory treats Orc as a no-ore race so bots no longer spawn with ore mines
- Hourly order (`game:ai` at :30): unit swap → late round → spells → rezone → construct → train → invest → release surplus draftees (above 1000, down to 500; `ATTACKER_DRAFTEES_MAX` / `_TARGET`); never explores
- Ares' Call (`AIService::ARMY_OUT_SPELLS`) is cast right after every successful invasion (`castArmyOutSpells()`), and hourly only while the bot has fewer than `ARMY_OUT_SPELLS_DEFENSIVE_OFFENSE_LIMIT` (1,000) offensive units with defense (e.g. Bone Breakers) at home or returning, not counting training (`getDefensiveOffense()`), so Savage-only Orcs keep it up
- Invasions run separately via `game:ai:invade` (every 5 minutes during :05-:25 and :35-:55, `AIService::INVASION_MINUTES`); each attacker attempts once per hour at `AIService::getInvasionMinute()` (CRC32 of dominion id + hour, computed in SQL so each run only loads attackers due in that slot), with no activity roll
- Defense goal uses home-guard DP (`AIService::getHomeGuardDefense()`: draftees + non-offensive slots + training queue), so offensive units away or at home don't count; a configured Ares' Call counts even while inactive (it's up whenever the home guard defends alone), topping up any weaker active defense spell rather than stacking (`getArmyOutSpellDefenseMultiplier()`); offense is trained only once the goal is met
- Invasion (`AIService::attemptInvasion()`): skipped below 80 morale, at `max_land` (3000-4000), or while units are still returning in the invasion queue. Two ways to hit, checked every slot:
  - **Natural hit**: after day 1, a cheap pre-check (`canBreakTypicalTarget()`) compares max sendable OP against `getDefenseForNonPlayer()` at `TARGET_RANGE_MIN` of own land as of 12 hours ago (bot goals include troops in training); if it passes, the bot invades the first target it can genuinely break
  - **Skirmish**: once `ai_config['next_attack_at']` has passed without a hit, a due bot that can't break anything sends anyway with `InvadeActionService::invade(..., skirmish: true)`, a forced win (see InvadeActionService in SERVICES.md)
- Targets (`getTargetCandidates()`): bots in the same graveyard realm between `TARGET_RANGE_MIN` and `TARGET_RANGE_MAX` (75-80%), skipping bots that invaded within the last 3 hours (`RECENT_ATTACKER_GRACE_HOURS`, `getRecentAttackerIds()`) so players get a window on them; shuffled, with targets not invaded in the last 24h tried first. When no bot is available in the band, bots above it up to `TARGET_RANGE_FALLBACK_MAX` (100%) are tried smallest first; attackers never hit below 75%. Sends the entire available offense (capped by boats) so only the home guard stays home, holding back highest DP-per-OP units only as far as the 5:4 rule requires (`getUnitsToSend()`, which only requires beating `getDefensivePowerWithTemples()` when `$mustBreak`); dry-runs 40% / 5:4 / boat rules; one hit per run
- Attack schedule: every hit (natural or skirmish) saves `last_attack_at` and rolls `next_attack_at` (`recordAttack()`), so the schedule is the longest a bot goes without a hit, not a fixed cadence. `rollAttackInterval()` samples a triangular distribution between `ATTACK_INTERVAL_MIN_HOURS` and `ATTACK_INTERVAL_MAX_HOURS` (24-72h) whose peak starts at the midpoint and swings back from the last gap by `ATTACK_INTERVAL_REVERSION` (0.75: after a 24h gap the peak is 66h, after 72h it is 30h). `game:ai:spawn` sets the first `next_attack_at`; bots without one get it lazily (`ensureAttackSchedule()`), anchored to their last invasion event or spawn, and spread over the next 24h when that is already past
- Same-realm invasions are allowed only in realm 0 (`InvadeActionService`)
- Spawn manually: `php artisan game:ai:spawn --round= --race= [--count=1] [--type=explorer|attacker] [--land=] [--prestige=]` (prestige is capped at max(land, 250) every tick, so the command warns when it is set higher). Any race can be spawned, including ones players can't pick (e.g. Pirate); `--race` matches a race name before a key, so `Spirit` is the current Spirit rather than Spirit (Classic) whose key is `spirit`

### Player Automation
- Players can define `ai_config` with tick-based action instructions
- Limited to `DAILY_ACTIONS` = 3 paid ticks per day (any tick holding a non-`daily_bonus` action)
- Supports (`AutomationService::AUTOMATABLE_ACTIONS`): bank, construct, daily_bonus, draft_rate, explore, invest, release, rezone, spell, train. Each action is `{action, key, key2, amount}`; amounts are ceilings reduced to what the dominion can afford at execution
- `bank`: key = source `resource_*` (sell > 0), key2 = target `resource_*` (buy > 0), per `BankingCalculator::getResources()`. `invest`: key = platinum/lumber/ore/gems, key2 = improvement type. For both a null/0 amount means the whole stockpile, amounts go up to 999,999,999, and `AutomationService::isValidAutomatedExchange()` / `isValidAutomatedInvestment()` check them at save and again at execution (in `AIService::performActions()`)
