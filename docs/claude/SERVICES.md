# Services & Business Logic Reference

## Action Services (`src/Services/Dominion/Actions/`)

Every game action has a dedicated service class. All follow the same pattern:
- Use `DominionGuardsTrait` for locked/tick/disabled checks
- Inject relevant calculators via constructor
- Accept `Dominion` + action params, return `['message' => ..., 'alert-type' => ...]`
- Throw `GameException` on validation failure
- Record history, queue notifications

| Service | Action | Key Validations |
|---------|--------|-----------------|
| `ExploreActionService` | Land exploration | Affordability, land type limits, max explore during protection |
| `ConstructActionService` | Build buildings | Barren land availability, affordability, land type allocation, disabled buildings (`BuildingHelper::isBuildingDisabled()`: race `housing_disabled` blocks homes/barracks, plus round building toggles; also enforced for starting buildings) |
| `DestroyActionService` | Destroy buildings | Owns buildings to destroy |
| `RezoneActionService` | Convert land types | Barren land of source type available |
| `ShipActionService` | Send every treasure ship on a treasure hunt (`sendExpedition`); rolls the haul at departure | Treasure hunts on; offensive actions enabled; past the relic round lock; not under protection; no hunt at sea (`ShipCalculator::hasHuntAtSea()`); at least 1 whole ship. Queues `resource_ships` and leftover ore/lumber/gems on `expedition` for 12h; stores maps and relics with `RelicService::storeTreasureHunt()` |
| `ImproveActionService` | Castle improvements | Resource availability (platinum, lumber, ore, gems) |
| `BankActionService` | Resource exchange | Exchange rates, resource availability |
| `TechActionService` | Research tech | Tech points available, prerequisites met |
| `TrainActionService` | Train military | Affordability (incl. unit `cost_boats`, spent from `resource_boats`, not reduced by cost modifiers), barracks capacity, draft rate |
| `ChangeDraftRateActionService` | Set draft rate | Range 0-90% |
| `ReleaseActionService` | Release draftees | Has draftees to release |
| `InvadeActionService` | **Military invasion** | 50% rule, 40% rule, 5:4 ratio, morale >= 80, boats, defense, `InvasionService::canInvade()` (a hero with `cannot_invade`, i.e. Scion's Disarmament) |
| `SpellActionService` | Cast spells | Mana cost, wizard strength, cooldown, spell availability |
| `EspionageActionService` | Spy operations | Spy strength >= 30%, target in range |
| `GovernmentActionService` | Government actions | Monarch authority, war timing rules |
| `GuardMembershipActionService` | Join/leave guards | Timing requirements, range eligibility |
| `HeroActionService` | Hero management: `create()` (enabled basic class), upgrades, loadout, `rankUpSkill()` (locks the hero row, spends 1,000 Renown per rank), `changeClass()` (locks the hero row and applies `HeroCalculator::getClassChangePreview()`: after round start drops XP to the level's threshold, resets skills, cuts `heroes.renown` by `CLASS_CHANGE_RENOWN_LOSS` (25%), sets `class_changed_at`; always grants the class's level-0 directives, plus any optional level-0 upgrades passed in `$upgradeKeys` such as Scion's Revised Strategy; `applyUpgradeEffects()` runs status effects and the tech refund for both unlocks and class changes) | Hero exists; rank ≤ hero level and ≤ 10, enough Renown, enabled skill; class change per `HeroCalculator::getClassChangeBlocker()` |
| `WonderActionService` | Wonder attacks | Units available, wonder exists |
| `DailyBonusesActionService` | Claim daily bonus | Not already claimed today |
| `RaidActionService` | Raid participation; espionage and magic tactics give hero ops XP like operations (`grantOpsExperience()`) | Active raid, valid tactic |
| `RelicActionService` | Sell, salvage, list, unlist, buy relics; Search settings | Owner holds it; sell/list only unbound; salvage only bound and unequipped; treasure maps never sold or salvaged; purchase from realmmate listing, free inventory slot, round lock |
| `TreasureMapActionService` | Dig at a site of a treasure map (`dig`) | Owner holds the map, expedition not over, site on the map and not dug yet; locks the relic row. First dig binds and unlists; a win grants 2 relics past the cap; win or loss uses the map up |

### InvadeActionService (most complex)

Key invasion rules enforced:
- **50% rule**: Attacking OP must exceed 50% of defender DP (scales 40-60% by land ratio)
- **40% rule**: Home DP after attack must be >= 40% of total DP (home + returning)
- **5:4 ratio rule**: Attacking OP cannot exceed home DP * 1.25
- **Morale**: Must be >= 80%
- **Boats**: Water-based units need boats (30 units per boat)
- Constants: `BOATS_SUNK_BASE` = 5%, attacker casualties 8.5% base, defender 3.6-4.8%
- **Plunder** (`handleAfterInvasionUnitPerks`, successful hits, surviving units only): caps are hours of target raw production (`PLUNDER_HOURS_*`: platinum 1, mana 1, gems 6, boats 6). Platinum/gems/mana are not taken from the target; `plunder_boats` takes boats from the target's home stockpile (also capped by boats at home, ignores dock protection, added to defender `boatsLost`), so targets without docks lose none. All return with the slowest unit
- **Unit upgrades** (`handleConversions`, successful hits at 75%+ range only, no `conversion_rate` multiplier): `upgrade_survivors: slot,%` moves that % of a unit's survivors into another slot (Dark Elf Swordsman → Spellblade). `upgrade_casualties: slot,%` brings that % of a unit's own casualties back as another unit (Undead Zombie → Abomination). Both return through the invasion queue as `attacker.conversion`. `handleConversions` only runs for the races listed at its top
- **Bot invasions** (`isBotInvasion()`: attacker and target both non-player in realm 0): the target loses only `MilitaryCalculator::BOT_INVASION_LAND_LOSS_RATIO` (50%) of normal land loss while the attacker's total gain (`acresLost × (1 + LAND_GEN_RATIO)`) is unchanged, the difference becoming generated land (`handleLandGrabs`)
- **Skirmish** (`invade(..., bool $skirmish = false)`, bot invasions only, otherwise a `GameException`): skips the 50% rule, records real OP/DP but always succeeds, and caps units needed to break at the units sent so casualties (and Vampire conversions) never exceed a normal share; flagged in event data as `result.skirmish`. Used by attacker NPDs whose scheduled attack is due (see GAME_SYSTEMS.md)
- **Warships** (`invade(..., int $warships = 0)`, `handleWarships`): validated against whole warships readied before the rule checks, then set on the transient `Dominion::$warshipsSent`, so every OP check includes the warships bonus. The transaction body runs in `runInvasion()`, and `invade()` resets `warshipsSent` in a `finally`. Warships are always used: deducted and queued as `resource_warships` on `invasion` at `ShipCalculator::getReturnHours()`, with created cargo on success. Event data: `warshipsSent`, `warshipsOffense` (%), `warshipsCargo`
- **Land re-zoning spells** (`rezoneLandGained` / `rezoneLand`, end of `handleLandGrabs`): run once on the final land gained per type (conquered + generated, so repeat invasions re-zone only conquered acres). Low Tide (`auto_rezone_water_to_home`, every race whose home isn't water; `SpellHelper::getSpells` hides it from water-home races) re-zones its % of water gained into the home land type and takes precedence on water. The racial spell, Verdant Bloom (`auto_rezone_forest`) or else Erosion (`auto_rezone_water`), re-zones its % of every other land type (all but water while Low Tide applies). Land already of the target type is never counted. Each spell's total is rounded once (within half an acre of exact) and split between land types by largest remainder. Totals go in the event data as `landLowTide` / `landVerdantBloom` / `landErosion`; `landGenerated` stays under the original land type

## Domain Services (`src/Services/Dominion/`)

### TickService - Game Engine
The hourly heartbeat. See GAME_SYSTEMS.md for full details.

### QueueService
Manages deferred resource delivery queues.
- **Sources**: construction, exploration, training, invasion, operations
- **Key methods**: `queueResources()`, `dequeueResource()`, `getQueueTotal()`, `getQueueAmount()`
- **Magic method**: `get{Source}Queue()`, `get{Source}QueueTotal()` via `__call`
- **Tick mode**: `setForTick(true)` excludes next-hour resources from calculations

### HistoryService
Records dominion state deltas for every action.
- `record(Dominion, deltaAttributes, event)` - Saves changed attributes
- `getDominionStateAtTime(Dominion, DateTime)` - Reconstructs past state
- 50+ event type constants (EXPLORE, CONSTRUCT, TRAIN, INVADE, CAST_SPELL, etc.)
- Tracks IP + device for security

### GovernmentService
Realm governance mechanics.
- Monarch election (>1/3 votes needed)
- Court positions: general, spymaster, magister, mage, jester
- War lifecycle constants:
  - `WAR_ACTIVE_WAIT` = 24h (declaration to active)
  - `WAR_CANCEL_WAIT` = 24h (request to cancel)
  - `WAR_INACTIVE_WAIT` = 12h (after cancellation)
  - `WAR_REDECLARE_WAIT` = 48h
  - `MAX_DURATION` = 120h (5 days)

### GuardMembershipService
Three guard types with membership rules:
- **Royal Guard**: Range 0.6, 24h join delay
- **Elite Guard**: Range 0.75, 24h join delay
- **Black Guard**: 12h join/leave delays
- All require 48h into round

### ProtectionService
New-dominion safety period.
- `WAIT_PERIOD_DURATION_IN_HOURS` = 24
- `isUnderProtection()`, `canLeaveProtection()`, `getUnderProtectionHoursLeft()`

### InvasionService
Validates invasion rules (separate from InvadeActionService which executes them).
- `passes50PercentRule()`, `passes40PercentRule()`, `passes54RatioRule()`
- `hasEnoughBoats()`, `hasEnoughMorale()`, `hasEnoughDefense()`
- `getBoatsNeeded()` (units needing boats ÷ boat capacity, rounded up) and `getBoatsNeededByReturnHours()` (the same boats split by return time, summing to `getBoatsNeeded()`); `hasEnoughBoats()` and every `handleBoats()` (invade, raid, wonder) use these so the boats checked are the boats sent
- `getUnitReturnHoursForSlot()` (base 12h minus perks)

### SelectorService
Session-based dominion selection.
- `selectUserDominion()` / `getUserSelectedDominion()` / `unsetUserSelectedDominion()`
- `tryAutoSelectDominionForAuthUser()` - auto-selects if user has only one active dominion

### AIService
NPC and player automation.
- `executeAI()` - processes all AI dominions
- `performActions()` - executes tick-based instructions or NPC routines (branches on `ai_config['strategy']`)
- `performAttackerActions()` - attacker NPD routine; invasions via `attemptInvasion()` (natural hits plus scheduled skirmishes: `getTargetCandidates()`, `ensureAttackSchedule()`, `recordAttack()`, `rollAttackInterval()`); helpers `getUnitsToSend()`, `getAvailableOffensiveUnits()`, `getHomeGuardDefense()`, `trainAttackerMilitary()`, `trainOffense()` (boat-cost units limited by `getSpareBoats()`), `applyUnitSwap()`, `rezoneForBuildPlan()`; `constructBuildings()` / `exploreLand()` / `rezoneForBuildPlan()` honor `AIHelper::BARREN` instructions (`getBarrenLandToKeep()`) and skip disabled buildings
- Supports player-defined automation via `ai_config` (tick-based action instructions)

### BountyService
Realm bounty board system.
- Max 40 bounties per dominion, max 15 observations
- Daily limits: 8 RP reward collections, 8 XP-only collections
- Rewards: 10 tech + 10 XP (if successful op), otherwise just XP

### HeroBattleService / HeroBattleOutcomeService / HeroTournamentService
Entry points for hero combat; the rules live in `src/HeroCombat` (see [HERO_COMBAT.md](HERO_COMBAT.md)).
- `createBattle()` (1v1 or 2v2 PvP; a 2v2 adds a templated ally per dominion), `createTeamBattle()`, `createPracticeBattle()`, `createEncounterBattle()` (PvE, used by raids)
- `processTurn()` locks the battle row, advances the engine while everyone is ready, persists, and finalizes outcomes
- `joinQueue($dominion, $size)` matches the same size within the round (1-hour expiry); `queueWaiting()` and `battleStatus()` feed the battles page and its polling endpoint
- `availableCompanions()` / `$companions` on encounter battles - borrow realmmates' heroes for party-enabled encounters; `hasBattleInProgress()` checks battles the dominion pilots
- `HeroBattleOutcomeService::finalize()` - per-team W/L/D, Elo vs opposing team average, tournament standings, daily flat PvP experience (off by config), raid contributions (one per controlling dominion)
- Time bank 2h (`CombatantFactory::DEFAULT_TIME_BANK`), default strategy 'balanced'
- Processed during hourly tick

### RelicService
The one path that creates relics and moves them between owners.
- `grant()` — every find goes through it: human dominion, past `relics.round_lock_hours`, free inventory slot; rolls category, equipment item or generated name, and rarity (finder's land + offensive SPA, 5 bands, `rollUpgrade()` chance)
- `attemptInfoOpFind()` (info ops and info spells on fresh/stale intel), `attemptPlunder()` (successful invasions at 75%+ range when `relics.sources.attacks` is on; rarity from the attacker like other finds), `completeSearch()` (tick, meter at 100)
- `transfer()` — purchase and theft: unbinds, unlists, resets `acquired_at`, sets `previous_owner_dominion_id`
- `stopSearchIfFull()` — turns Search off once the inventory is full
- `storeTreasureHunt()` / `completeTreasureHunt()` — keep a hunt's rolled maps and relics in `relic_tracking.treasure_hunt`, then grant them on return (maps first), paying out what doesn't fit as ore/lumber/gems
- `grant()` can ignore the inventory cap (treasure map rewards); with treasure maps on, an info-op or Search find whose upgrade roll hits becomes a treasure map of the unupgraded rarity (`canBeTreasureMap()`, `grantTreasureMap()`) instead of rising a tier

### TreasureMapService
Rules of the treasure map dig game on `map_state` arrays; never saves. `generateMapState()` (fair layout, retries up to 1000 times), `applyDig()` (treasure/trap/decoy, supplies, win/loss), `chooseHintTag()` (`random` or `smart` hint mode), `getRewardRarities()`. Text and client-safe views (sites without hidden roles, the captain's log) come from `TreasureMapHelper`

### InfoOpService
Manages espionage/magic intelligence results.
- `hasActiveInfoOp(Realm, Dominion, type)` - checks for valid (non-stale) op
- Ops become stale after current hour, invalid after 12h

### InfoOpAssemblerService
Builds the public API's op-center payloads from stored info ops (`/api/v1/dominions/me/op-center*`).
- `assembleForTarget(Dominion $viewer, Dominion $target, Collection, bool $liveAdvisors = false)` - latest op per type, keyed by stored type (`clear_sight`, `barracks_spy`, ...), `null` for missing types
- `assembleHistory(Dominion $viewer, Dominion $target, type, Collection)` - every op of one type, same per-op format
- `assembleFromAdvisors(Dominion $viewer, Dominion $target)` - same payload built from live `InfoMapper` data (own dominion / realmies sharing advisors); callers must check `inRealmAndSharesAdvisors()` first
- `getTypes()` / `isValidType()` - the eight exposed types (clairvoyance excluded)
- Per-op format mirrors Copy Ops in `op-center/show.blade.php`; revelation casters filtered for the viewer via `SpellHelper::visibleRevelationSpells()` (a hostile caster is shown only if in the viewer's realm, or on live advisors when the target is in the viewer's realm and has Surreal Perception)

### RankingsService
Daily ranking snapshots by category (land, networth, conquered, explored, etc.).

## Top-Level Services (`src/Services/`)

### RealmAssignmentService (largest service)
Sophisticated pre-round realm assignment algorithm.
- Constants: `MAX_PACKS_PER_REALM` = 3, `MAX_PACKED_PLAYERS_PER_REALM` = 8, realms 8-14
- Uses nested classes: Player, PlaceholderPack, PlaceholderRealm; Player keeps distinct dominion and user IDs so feedback matches users and explicitly tracks whether its affinity profile is known
- Resolves the database's unrated-player sentinel to rating 1000 before assignment scoring
- Scoring: compatibility (favorability + weighted projected playstyle averages over known affinity profiles only) + rating deviation + size bonus; unknown profiles have zero playstyle weight
- Optimization: 50 iterations of random solo-player swapping

### NotificationService
Two-phase: queue then send.
- `queueNotification(type, data)` - buffers in memory
- `sendNotifications(Dominion, category)` - dispatches based on user settings
- Channels: WebNotification (in-game), HourlyEmailDigest, IrregularDominionEmail
- Categories: general, hourly_dominion, irregular_dominion, irregular_realm

### GameEventService
Town Crier event retrieval.
- `getTownCrier()` - paginated events filtered by realm/type; `all` remains the initial default; `all_without_bots` and `invasions_without_bots` exclude bot-initiated invasions before pagination. Direct history and Clairvoyance retrieval continue to include bots.
- `TOWN_CRIER_TYPES` defines the available filters. `MiscController::postTownCrierDefault()` saves `settings.town_crier_default_type`; changing the current filter does not change this default.
- `getUnreadCounts()` splits ordinary events from bot invasions in one aggregate query using the same `town_crier_last_seen` timestamp, falling back to round creation, and ignores events dated in the future. The existing Town Crier read update clears both categories together.
- `createStoryline(Round, text, ?postAt)` posts staff-written story text (`storyline` type, sourced from the Round, no target). Line breaks become `<br />` and HTML is allowed. A future `postAt` schedules it: every Town Crier query only lists events created before now. `created_at` is guarded on all models, so it is set on the model before saving rather than passed to `create()`. Managed on the staff round page (`RoundStorylineController`).
- `getRecentAttackTimes(Round, ticks = 12)` returns `[dominion_id => Carbon]`: each dominion's latest `ATTACK_EVENT_TYPES` event (invasion, raid_attacked, wonder_attacked) fewer than `ticks` ticks ago, in one grouped query on the `(round_id, created_at)` index. The cutoff is `now()->subHours(ticks)->endOfHour()`, the same one `MilitaryCalculator` uses; 12 ticks is the longest return time, so after that troops are always home. It drives the "Out" column on the Search page. It uses public Town Crier events only, never return queues, so it reveals nothing new
- Dominion Settings can hide the bot badge independently with `hide_bot_attack_badge`
- Event types: invasion, war_declared/canceled, wonder_spawned/attacked/destroyed, raid_attacked, abandoned, storyline

### UserRatingService
Player skill ratings from round performance.
- Default rating: 1000 (shared with `User::DEFAULT_RATING`)
- Formula: 2000 * exp(-0.005 * (rank - 1)) + bonuses (land, ops, bounties, activity)
- Playstyle affinities: attacker, converter, explorer, ops; a missing or all-zero sentinel profile is treated as unknown by realm assignment
- Averages best 3 finishes + feedback score

### WonderService
Wonder lifecycle management.
- Tier2 (days 0-8), S-tier (day 9 only), Tier1 (day 10+)
- Max 6 concurrent wonders
- Sentient wonders attack top 3 damage-dealing realms

### RoundPerkService
Admin CRUD for round perks (`create()`, `update()`, `delete()`) and `getPerksForDominion()`, which returns every round perk with a status (active / upcoming / expired / not_applicable) for the Status page; every applicable perk is upcoming before the round starts.

### RaidService
Raid completion and reward distribution.
- `processCompletedRaids()` - triggered during hourly tick
- `distributeRaidRewards()` - transactional reward distribution via RaidCalculator

### PackService
Player group management for realm assignment.
- Race limits: max 3 of same race per realm
- Alignment checking for non-mixed rounds

### DiscordService
Discord OAuth + guild/role management.
- Creates per-realm channels: general, top-op, ops-request, strategy-advice, war-room

### CouncilService / ForumService / MessageBoardService
Discussion forums at realm/round/global scope.
- Community flagging: content removed after 5 flags from 3 realms (forum) or 5 users (message board)

### JournalService
Post-round personal journals.
- 7-day creation window, 30-day edit window after round end

### ValorService
Awards valor for game achievements.
- Sources: largest_hit (5 + days*0.4), war_hit (10), wonder (amount*25), wonder_neutral (amount*10)
