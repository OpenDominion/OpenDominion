# Calculators Reference

## Design Principles

- **Pure computation**: Calculators never modify state - they only compute values
- **Raw + Multiplier pattern**: `getX() = getXRaw() * getXMultiplier()`
- **Constructor injection**: Dependencies injected via constructor (type-hinted properties)
- **Perk aggregation**: Most multipliers sum perks from race + round perks + spells + techs + wonders + hero + improvements (round perks only for keys listed in `RoundPerkHelper::getPerkTypes()`)
- **Tick mode**: `setForTick(true)` excludes next-hour queue resources (prevents double-counting)

## Dependency Graph

```
                    ┌─────────────────────┐
                    │   LandCalculator    │ ← Used by 13+ other calculators
                    │  (core dependency)  │
                    └────────┬────────────┘
                             │
        ┌────────────────────┼────────────────────┐
        │                    │                    │
  BuildingCalc         MilitaryCalc          PopulationCalc
        │              (8+ dependents)       (5+ dependents)
        │                    │                    │
        │              ┌─────┼─────┐              │
        │              │     │     │              │
        │          SpellCalc │  ImprovementCalc   │
        │          (6+ deps) │     │              │
        │              │     │     │              │
        │              HeroCalc                   │
        │              (8+ deps)                  │
        │                                         │
  ConstructionCalc  ExplorationCalc  TrainingCalc  ProductionCalc
  (Action)          (Action)         (Action)      (Production)
```

## Top-Level Calculators

### NetworthCalculator
Dominion and realm networth for rankings.
- Land = 20/acre, Buildings = 5 each, Spies/Wizards/etc = 5 each
- Unit networth = max(offense, defense) elite points * 2

### ValorCalculator
Round-end valor rankings.
- `FIXED_VALOR_LAND_RANK` = 6000, `LAND_TOTAL` = 3000, `LAND_CONQUERED` = 1500, `BOUNTIES` = 1500

### WonderCalculator
Wonder combat mechanics.
- `PRESTIGE_BASE_GAIN` = 25, `PRESTIGE_CONTRIBUTION_MULTIPLIER` = 50
- `MIN_SPAWN_POWER` = 150000, `MAX_SPAWN_POWER` = 500000
- Methods: `getCurrentPower()`, `getDamageDealt()`, `getCycloneDamage()`, `getPrestigeGainForDominion()`
- Cyclone damage includes wonder-damage tech, Cyclone hero perks, neutral-wonder doubling, and the per-wonder power cap. The tech/hero multiplier raises the cap as well as the damage; neutral-wonder doubling does not raise the cap.

### RaidCalculator
Raid scoring, objectives, rewards, leaderboards.
- `MAX_REALM_REWARD_RATIO` = 0.15, `MAX_PLAYER_REWARD_RATIO` = 0.15
- 40+ methods for tactic scoring, objective tracking, contributions, rewards

## Dominion Calculators (`src/Calculators/Dominion/`)

### LandCalculator (most depended-on)
- `getTotalLand()`, `getTotalBarrenLand()`, `getBarrenLandByLandType()`
- `getTotalLandIncoming()` (includes exploration + invasion queues)
- `getLandLostByLandType()` - distribution of land loss from invasion
- **Deps**: BuildingCalculator, BuildingHelper, LandHelper, QueueService

### MilitaryCalculator (most complex)
- **Power**: `getOffensivePower()`, `getDefensivePower()` (raw + multiplier)
- **Battle DP**: `getDefensivePowerWithTemples(attacker, target)` - target DP after attacker temples/wonders and `ignore_draftees` (used by invasions and attacker NPDs)
- **Multiplier sources**: buildings, spells, techs, wonders, improvements, hero, morale, prestige
- **Ratios**: `getSpyRatio()`, `getWizardRatio()`
- **Boats**: `getBoatsNeeded()`, `getBoatCapacity()` (UNITS_PER_BOAT = 30, BOATS_PROTECTED_PER_DOCK = 2.25); `getBoatsProtected()` = docks × (2.25 + 0.05/day) × (1 + harbor + racial `boat_protection`)
- **Land loss**: `getLandLossRatio()` (LAND_LOSS_MULTIPLIER = 0.75)
- **Deps**: GovernmentService, HeroCalc, ImprovementCalc, LandCalc, QueueService, SpellCalc

### PopulationCalculator
- Population: `getPopulation()`, `getMaxPopulation()`, `getPopulationMilitary()`
- Raw max population: homes 30, other buildings 15 (barracks 0), constructing 15, barren 5 (+ `barren_population`), plus racial `barren_water_population` per barren water acre
- Birth: `getPopulationBirth()` (raw * multiplier)
- Employment: `getEmploymentJobs()`, `getEmploymentPercentage()`
- **Deps**: BuildingHelper, HeroCalc, ImprovementCalc, LandCalc, MilitaryCalc, PrestigeCalc, QueueService, SpellCalc

### ProductionCalculator
Per-resource production with raw + multiplier:
- Platinum: peasant tax (2.7/peasant) + alchemy (45/building)
- Food: farms (80) + docks (40). Decay: 1%
- Lumber: lumberyards (50) + forest haven (25). Decay: 1%
- Mana: towers (25) + wizard guilds (5). Decay: 2%
- Ore: mines (60)
- Gems: diamond mines (15)
- Tech: schools (variable)
- Boats: docks (1 per 20 docks); multiplier = racial `boat_production` + tech + spell + harbor
- Net change methods: `getFoodNetChange()`, `getLumberNetChange()`, `getManaNetChange()`

### SpellCalculator
- `getManaCost()`, `getStrengthCost()`, `canCast()`, `isOnCooldown()`
- `isSpellActive()`, `resolveSpellPerk()`

### OpsCalculator
Espionage/magic success rates and losses.
- `infoOperationSuccessChance()`, `theftOperationSuccessChance()`, `blackOperationSuccessChance()`
- `getSpyLosses()`, `getWizardLosses()`
- Resilience: `getResilienceGain()`, `getResilienceDecay()` (max 2000)
- Spell meters: `getSpellMeterGain()`, `getSpellMeterDecay()` (fireball, lightning_bolt)
- Mastery: `getMasteryChange()` (scales -500 to +500)

### CasualtiesCalculator
Unit losses from combat and starvation.
- `getOffensiveCasualtiesMultiplierForUnitSlot()`, `getDefensiveCasualtiesMultiplierForUnitSlot()`
- `getStarvationCasualtiesByUnitType()`
- Handles immortality, kills_immortal, conditional immortality perks

### PrestigeCalculator
Prestige gains/losses from invasions.
- `PRESTIGE_CAP` = 70, `PRESTIGE_RANGE_MULTIPLIER` = 200
- `PRESTIGE_LOSS_PERCENTAGE` = 5.0
- `getPrestigeGainMultiplier()`: morale, racial/tech/wonder `prestige_gains`, war bonus, and the hero's Privateer skill (`prestige_gains_vs_pirate`, 1% per rank) when the target is a Pirate

### ImprovementCalculator
Castle improvement effectiveness.
- Types: science (20% cap), keep (25%), spires (60%), forges (30%), walls (30%), harbor (60%)
- Coefficients: science/keep (4000), spires/harbor (5000), forges/walls (7500)

### HeroCalculator
Hero XP and perk computation. (Battle stats and damage live in the hero combat engine: `HeroCombat/Engine/Stats/StatCalculator` and `Damage/DamageResolver`.)
- `getRawExperienceGain()` = value × the hero class's `xp` coefficient for the source (`getExperienceCoefficient()`; 0 if the class doesn't list it). `getExperienceGain()` multiplies by `getExperienceMultiplier()` (racial, wonder and round perk `hero_experience`; shrines no longer count)
- `getDailyOpsXpCap()`: the class's `ops_xp_cap` (30 Champion, 120 Shadow/Scion; Vanguard has none and earns no ops XP), else `DEFAULT_OPS_XP_CAP` (60) for a class with ops coefficients, else 0 (also 0 for a removed class)
- `getCappedRawOpsExperience(dominion, value, source)`: raw spy/magic XP limited to what's left of the daily cap (raid ops tactics use it)
- Class change: `getClassChangeBlocker()`/`canChangeClass()`/`getAvailableClassChanges()`, `hasChangedClass()`. `getClassChangePreview(hero, class)` returns the level (unchanged) and XP (dropped to the level's threshold after round start), kept/granted upgrades, optional upgrades (the class's non-directive level-0 upgrades, e.g. Revised Strategy), refunded ranks, `renown`/`lostRenown` (the pool after losing `CLASS_CHANGE_RENOWN_LOSS` = 25%), available Renown and max rank afterwards, and loadout options lost; the class change page shows it and `HeroActionService::changeClass()` applies it
- `getClassOpsXpCap(class)`: a class definition's daily ops XP cap (`getDailyOpsXpCap()` uses it for the hero's class)
- `getDailyBattleExperience(hero)` / `getTournamentWinExperience(hero)`: the class's flat `daily_battle_xp` / `tournament_win_xp` (Champion only; 0 otherwise)
- Upgrades: `getUpgradeSlots()`/`canUnlockUpgrade()` key on `heroes.class`; inactive upgrades (the old doctrines, Martyrdom) and level-0 upgrades (class change only) can't be picked. `getTechRefund(dominion, upgrade)`: research points a `tech_refund` upgrade returns
- `getHeroPerkMultiplier()`, `getPassiveBonus()` (skill coefficient × rank; every ranked skill gives its full bonus), `getPassiveBonusMultiplier()` (shrines)
- Skills and Renown: `getSkillRank()`, `getReachedSkills()` (rank ≥ 1), `getMaxSkillRank()` (min(level, `MAX_SKILL_RANK` = 10)), `getSpentRenown()` (`RENOWN_PER_RANK` = 1000 × Σ ranks), `getAvailableRenown()` (`heroes.renown` − spent), `getLevelUpRenown()` (`RENOWN_PER_LEVEL` = 1,000 per level × (1 + shrine bonus), up to 3,000 at 5% shrines; added to `heroes.renown` on level-up), `canRankUpSkill()`/`getRankUpBlocker()`, `getAffordableRankUpCount()` (min(whole skill points, open ranks under the level cap across enabled skills); feeds the sidebar badge)
- `getShrineRatio()` → `getShrineMultiplierBonus()` (40% per 1% shrines, max 200%) feeds both the hero bonus multiplier and level-up Renown
- `getCombatLevel()` = hero level
- `getAvailableLoadoutOptions()` merges `getRelicLoadoutOptions()` (held, unlisted equipment relics as gear keyed `relic_{id}`) into the gear slot

### RelicCalculator
- `getMarketPrice()` — min→max over `relics.appreciation_hours`; `getRealmPrice()` = rarity min; `getSalvageValue()` = min × `salvage_ratio`
- `getSearchDrain()` (0 when off, under protection, inside round lock, or strength below drain), `getSearchProgress()` = intensity × rate × max(0, SPA − threshold), `getHoursUntilFind()`
- `getRarityScore()` / `getRarityForScore()` / `getFinderRarity()` (every find, plunder included)
- `isInventoryFull()`, `isRoundLocked()`, `isOnHighAlert()` (a relic stolen from the dominion within `relics.steal.high_alert_hours`)

### RangeCalculator
Attack range for invasions.
- `MINIMUM_RANGE` = 0.4
- `isInRange()`, `getDominionRange()`, `getDominionsInRange()`
- Guard ranges: Royal = 0.6, Elite = 0.75

### BuildingCalculator
- `getTotalBuildings()`, `getTotalBuildingsForLandType()`
- `getBuildingTypesToDestroy()` - which buildings lost from invasion

### EspionageCalculator
- `canPerform()` - spy/wizard strength >= 30
- Dominion-aware op classification: `isConvertedToBlackOperation()`, `isWarOperation()`, `isBlackOperation()`, `getWarOperations()`, `getBlackOperations()`. A war op becomes a black op for a dominion with a `{op_key}_black_op` round perk or hero perk (only `sabotage_boats_black_op` is registered). `EspionageActionService` and the espionage page use these instead of `EspionageHelper` so a converted op is allowed outside war and only gives mastery at war or in the Chaos League

### ShipCalculator
Warships (Shipyards) and treasure ships (Factories); see GAME_SYSTEMS.md, Ships. Constructor deps: `BuildingHelper`, `ConstructionCalculator`, `LandCalculator`, `QueueService`, `RelicHelper`. `RelicCalculator` is resolved on use (`getRelicCalculator()`), because `MilitaryCalculator` depends on this class and `RelicCalculator` on `MilitaryCalculator`.
- Constants: `PRODUCTION_PER_BUILDING` 0.025, `MAX_PER_BUILDING` 1, `MAX_SHIPYARD_PERCENTAGE` 20, `MAX_FACTORY_PERCENTAGE` 10, `CARGO`, `RETURN_HOURS` / `HUNT_HOURS` 12, `OFFENSE_PER_SHIP_PERCENT` 2, `MAX_OFFENSE` 0.40, `TREASURE_VALUE_BASE` 4.2 / `_DAY_OFFSET` 2 / `_COST_EXPONENT` 1.5, `MAP_VALUE_MULTIPLIER` 2, `TREASURE_RESOURCE_VALUES` (ore 1, lumber 1, gems 3)
- Warships: `isWarshipsEnabled()`, `showWarships()`, `getEffectiveShipyards()`, `getMaxWarships()`, `getWarshipsAvailable()`, `getWarshipsAtWar()`, `getWarshipsReadiedPerHour()`, `getOffensivePowerMultiplier(d, warships)` / `getOffensivePowerMultiplierForWarshipsPercentage(pct)`, `getCargo()`, `getReturnHours()`
- Treasure ships: `isTreasureHuntEnabled(Dominion)` (the `treasure_hunts` round perk), `showTreasureShips()`, `getEffectiveFactories()`, `getMaxTreasureShips()`, `getTreasureShipsAvailable()`, `getTreasureShipsAtSea()`, `hasHuntAtSea()`, `getHuntHoursRemaining()`, `getTreasureShipsReadiedPerHour()`
- Treasure value: `getTreasureFactoryValue()`, `getTreasureHaulValue(d, ships)`, `getRelicValue(rarity)` (median), `getMapValue(rarity)`, `spendTreasureValue(value, finderRarity, rollUpgrades)`, `getTreasureHaulEstimate()`, `splitTreasureResources(value)` (random)

## Action Calculators (`src/Calculators/Actions/`)

### ConstructionCalculator
Building costs with discounts.
- Platinum/lumber/ore/mana costs each with raw + multiplier
- `getDiscountedLandMultiplier()`, `getMaxAfford()`

### ExplorationCalculator
Exploration costs (complex scaling formula).
- `getPlatinumCost()` scales with total land
- `getDrafteeCost()` per acre
- `getMoraleDrop()` penalty

### TrainingCalculator
Unit training costs and limits.
- `getTrainingCostsPerUnit()` for all unit types
- `getMaxTrainable()` by resource availability

### RezoningCalculator
Land type conversion costs.

### BankingCalculator
Resource exchange rates with tech/wonder bonuses.

### TechCalculator
Technology research costs and unlock eligibility.
- `getTechCost()` - 2.5x highest land achieved + 50/permanent tech (min 3750), scaled by tech_cost perk
- `getUnlockableTechCount()` - affordable techs capped by `getAvailableTechCount()`, so a fully-teched Dominion never shows unlockable techs
- `getAvailableTechCount()`, `hasPrerequisites()` - techs not yet unlocked for the round's `tech_version` that the Dominion meets prerequisites for
