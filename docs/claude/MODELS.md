# Data Model Reference

## Entity Relationship Overview

```
User ──has many──→ Dominion ──belongs to──→ Round
                   Dominion ──belongs to──→ Realm ──belongs to──→ Round
                   Dominion ──belongs to──→ Race ──has many──→ Unit
                   Dominion ──belongs to──→ Pack
                   Dominion ──has one────→ Hero ──has many──→ HeroUpgrade
                   Dominion ──has many──→ Dominion\Queue
                   Dominion ──has one────→ Dominion\Tick (next-hour precalculation)
                   Dominion ──has many──→ Dominion\History (delta audit trail)
                   Dominion ──btm──────→ Spell (via dominion_spells pivot: duration, cast_by)
                   Dominion ──btm──────→ Tech (via dominion_techs pivot: source morph)
```

## Base Classes

- **AbstractModel** - Sets `$guarded = ['id', 'created_at', 'updated_at']`
- **AbstractPivot** - Same guarding for pivot models

## Core Models

### User (`users`)
- **Traits**: Authenticatable, Authorizable, HasRoles (Spatie), Notifiable
- **Casts**: settings (array), affinities (array)
- **Relations**: dominions, activities, identities, origins, discordUser, feedback, endorsements, achievements
- **Key methods**: `isStaff()`, `isOnline()` (5min), `isInactive()` (72h), `getSetting()`, `getAffinity()`, `hasKnownAffinities()` (complete, non-zero profile), `getEffectiveRating()` (uses 1000 for unrated users)

### Round (`rounds`)
- **Relations**: dominions (through Realm), realms, packs, perks (RoundPerk), raids, tournaments, wonders, gameEvents, storylineEvents (GameEvent type `storyline`), wars (through Realm), league
- **Scopes**: `active()`, `activeSoon()`, `readyForAssignment()`
- **Key methods**: `findCached(id)` (cached forever with `perks` eager-loaded; cleared when the round or any of its perks is saved/deleted), `graveyard()` (realm #0), `hasStarted()`, `hasEnded()`, `getTick()`, `daysInRound()`, `hasOffensiveActionsDisabled()`

### Realm (`realms`)
- **Relations**: dominions, round, monarch/general/spymaster/magister/mage/jester (all Dominion), packs, roundWonders, warsIncoming, warsOutgoing, councilThreads, history
- **Scopes**: `active()` (number != 0, excludes graveyard)
- **Key methods**: `totalPackSize()`, `hasWonder()`, `getSetting()`
- **History**: Custom `save()` records deltas via RealmHistoryService

### Dominion (`dominions`) - Main game entity

Realm advisor defaults apply after assignment in numbered realms for viewers who registered by the assignment deadline. A per-player choice overrides pack and realm settings. Locked viewers can only see their own advisors.

- **Relations**: realm, round, race, user, pack, hero, heroes, spells (btm), techs (btm), queues, tick, history, journals, rankings, raidContributions, councilThreads/Posts, sourceEvents/targetEvents, infoOps
- **Scopes**: `active()`, `bot()` (user_id null), `human()`
- **Casts**: settings (array), ai_config (array)
- **Key methods**:
  - State: `isLocked()`, `isAbandoned()`, `isActive()`, `isBuildingPhase()`
  - Court: `isMonarch()`, `isGeneral()`, `isSpymaster()`, `isMagister()`, `isMage()`, `isJester()`, `isCourtMember()`
  - Perks: `getSpellPerkValue()`, `getTechPerkValue()`, `getWonderPerkValue()`, `getRoundPerkValue()`/`getRoundPerkMultiplier()`/`getRoundPerkValueParts()` (aggregate active perks), `getRoundTogglePerks(key)` (toggle perks: alignment + day window, also before the round starts)
  - `hasSurrealPerception()` checks the active spell and realm wonder for the same detection perk.
  - Abandonment: `requestAbandonment()`, `resetAbandonment()`, `cancelAbandonment()`
- **History**: Custom `save()` records deltas via HistoryService

### Race (`races`)
- **Relations**: dominions, units (ordered by slot), perks (btm with RacePerkType)
- **Scopes**: `active()` (playable = true)
- **Key methods**: `getPerkValue()`, `getPerkMultiplier()`, `getUnitPerkValueForUnitSlot()`

### Unit (`units`)
- **Relations**: race, perks (btm with UnitPerkType)
- **Fields**: slot (1-4), name, cost_platinum/ore/mana/lumber/gems, power_offense/defense, type
- **Key method**: `getPerkValue()`

## Perk System Models

All follow the same pattern: Entity ←btm→ PerkType via Perk pivot (with `value` column).

| Entity | Perk Pivot | PerkType Table | Example Perks |
|--------|-----------|----------------|---------------|
| Race | race_perks | race_perk_types | food_production, defense, spy_power |
| Unit | unit_perks | unit_perk_types | kills_immortal, immortal_vs_land_range |
| Spell | spell_perks | spell_perk_types | destroy_peasants, food_production |
| Tech | tech_perks | tech_perk_types | platinum_production, max_population |
| Wonder | wonder_perks | wonder_perk_types | prestige, spy_losses |

Hero upgrades use embedded `HeroUpgradePerk` (key/value) instead of the btm pattern.

### RoundPerk (`round_perks`)
Round-wide perks configured by admins (no perk-type table; `key` is a plain string whitelisted by `RoundPerkHelper::getPerkTypes()`).
- **Fields**: round_id, key, value (string; numeric, a single building key for enable_building/disable_building, or comma-delimited compound), alignment (nullable = everyone), from_day/until_day (nullable, inclusive), name (groups perks into a storyline event), description
- **Key methods**: `isActiveOnDay()`, `matchesAlignment()`, `appliesTo(Dominion)` (false before the round starts), `getValueParts()`
- **Events**: `saved`/`deleted` clear `game:round:{round_id}` so `Round::findCached()` picks up perk changes

## Game State Models

### Dominion\Tick (`dominion_tick`)
- Pre-calculated snapshot of next hour's changes (resources, military, land, etc.)
- Created/updated by `TickService::precalculateTick()`
- Applied during `TickService::performTick()` via batch SQL updates
- **Casts**: starvation_casualties (array), expiring_spells (array)

### Dominion\Queue (`dominion_queue`)
- Fields: dominion_id, source, resource, hours, amount
- Sources: construction, exploration, training, invasion, operations
- Hours decrement each tick; at 0, resources apply to dominion

### Dominion\History (`dominion_history`)
- **Casts**: delta (array)
- Records changed attributes as delta (new - old)
- Tracks IP and device for security audit

### GameEvent (`game_events`)
- `isBotAttack()`, `botAttacks()` and `withoutBotAttacks()` classify invasions whose source dominion has no user; player attacks on bots remain ordinary events
- **UUID primary key** (auto-generated)
- **Polymorphic**: source/target via morphTo() (Dominion, RoundWonder, Realm, RealmWar, Round)
- **Types**: invasion, war_declared, war_canceled, wonder_spawned, wonder_attacked, wonder_destroyed, raid_attacked, abandoned, storyline (`TYPE_STORYLINE`; source is the Round, text in `data.text`; `Round::storylineEvents()`)

### InfoOp (`info_ops`)
- Espionage/magic intel results cached per source realm + target dominion
- **Key methods**: `isStale()` (older than current hour), `isInvalid()` (older than 12h)
- **Dispatches**: InfoOpCreatingEvent (marks previous ops as non-latest)

### Relic (`relics`)
- An item a dominion found, bought or stole (see Relics in GAME_SYSTEMS.md). Rows stay after a market sale or salvage as history (`sold_at`, `sold_price`); `held()` scopes to `sold_at` null
- `category` (equipment, artifact, jewelry, artwork, text, plus `treasure_map`, which is never rolled from `CATEGORIES`), `rarity`, `name`, `item_key` (equipment only: key into the data file for stats), `source` (info_op, search, plunder, stolen, purchased, legacy, treasure_map, expedition), `acquired_at` (appreciation clock), `is_bound`, `is_listed`, `previous_owner_dominion_id`, `map_state` (JSON, treasure maps only: status unstarted/active/won/lost, days, sites with roles, digs, reward relic ids)
- Treasure maps: `isTreasureMap()`, `mapStatus()`, `isMapFinished()`. A started map is bound (not listable or stealable); a finished one has `sold_at` set
- Derived, not stored: equipped (`loadoutKey()` = `relic_{id}` is in `hero.loadout.gear`), salvaged (`wasSalvaged()`: sold while bound), stealable (`stealable()`: held and unbound)
- **Relations**: `owner` (Dominion via `dominion_id`), `previousOwner`, `round`; `Dominion::relics()`. Has `RelicFactory` (`ownedBy()`, `equipment()`, `treasureMap()`, `bound()`, `listed()`, `sold()`)

### RelicTracking (`relic_tracking`)
- One row per dominion: `progress` toward the next info-op relic find; `treasure_hunt` (JSON: ships, value, maps and relics by rarity) holds a treasure hunt's haul while it's at sea

## Hero & Combat Models

### Hero (`heroes`)
- **Relations**: dominion, battles (btm HeroBattle), upgrades (btm HeroUpgrade), combatants, queue
- **Columns**: `class` (playstyle: vanguard, shadow, champion, scion; definitions in `HeroHelper::getClasses()`), `skills` (skill key => rank), `class_changed_at` (the one class change after round start). The old focus-class columns (`skill`, `skill_data`, `last_skill_change_at`) were converted and dropped (`2026_12_03_141703`). `renown` is all Renown earned from levels, shrine bonus included (added in `Hero::save()`), less the class change's 25% loss
- **Casts**: skills (array), class_changed_at, loadout (array: equipped combat option keys by slot, see HERO_COMBAT.md), last_pvp_reward_at (Champion daily battle experience)
- **Key methods**: `combatActionRequired()`, `getPerkValue()`, `getPerkMultiplier()`

### HeroBattle (`hero_battles`)
- **Relations**: round, combatants, actions, winner (representative HeroCombatant), tournaments (btm), tactic
- **Scopes**: `active()` (finished = false)
- **Key fields**: `mode` (pvp/practice/raid), `encounter_key`, `seed`, `winning_team`, `effects` (team/field), `initial_state` (replay snapshot)
- **Scopes**: `controlledBy(Dominion)` (battles the dominion pilots a combatant in)
- **Key methods**: `winningCombatants()`, `isWinner()`, `isDraw()`, `hasWinningController()`, `winnerLabel()`, `matchupLabel()`

### HeroCombatant (`hero_combatants`)
- **Relations**: battle, hero, dominion
- **Key fields**: `team`, `template_key`, `controller_dominion_id` (pilot; `dominion_id` is the owner), base stats, `current_health`, `abilities`, `effects`, `cooldowns`, `charges`, `actions` (queue), `strategy`, `time_bank`, `automated`
- **Key methods**: `isControlledBy(Dominion)`, `isPiloted()` (a hero, or any combatant with a controller such as a 2v2 ally)
- Mapped to `CombatantState` by `BattleRepository`; see [HERO_COMBAT.md](HERO_COMBAT.md)

### HeroBattleTurn (`hero_battle_turns`)
- One row per resolved turn (unique on battle + turn): `events`, the turn's structured `BattleEvent` payloads in the order they happened. Turn 0 holds setup events. Kept after the battle ends
- `HeroBattleTurn::record($battle, $turn, $events)` appends to a turn's row (also used for the daily PvP `reward` event)

### HeroTournament (`hero_tournaments`)
- **Relations**: round, winner (Dominion), battles (btm with round_number), participants

## Realm & War Models

### RealmWar (`realm_wars`)
- **Relations**: sourceRealm, targetRealm
- **Scopes**: `active()` (inactive_at null or future)
- War lifecycle: declared → 24h wait → active → cancel request → 24h wait → inactive → 12h cooldown

### RoundWonder (`round_wonders`)
- **Relations**: round, realm (current holder), wonder, damage records
- Tracks power and damage from all realms/dominions

### Pack (`packs`)
- **Relations**: creatorDominion, dominions, realm, round, users (through Dominion)
- **Key methods**: `isFull()`, `isClosed()`, `remainingSlots()`

## Raid Models

### Raid → RaidObjective → RaidObjectiveTactic → RaidContribution
- Time-bound group objectives with multiple tactic types (hero/investment/exploration/espionage/magic/invasion)
- Contributions tracked per dominion per objective per tactic

## Communication Models

All use **SoftDeletes** and have `flagged_by` (array cast) for community moderation:
- **Council\Thread/Post** - Realm-only discussion (relations: dominion, realm)
- **Forum\Thread/Post** - Round-wide discussion (relations: dominion, round)
- **MessageBoard\Thread/Post** - Global discussion (relations: user, category)

## User Tracking Models

- **UserActivity** - Login/logout/action events with IP, device, status
- **UserIdentity** - Browser fingerprints with count
- **UserOrigin** - IP addresses per user/dominion with count (relations: user, dominion, lookup)
- **UserOriginLookup** - One row per IP with IPQS enrichment
- **UserFeedback** - Endorsements between users per round
- **DiscordUser** - Discord OAuth identity link
- **DailyRanking** - Daily snapshots of dominion rankings by type
- **Valor** - Prestige-like metric awarded for game actions
