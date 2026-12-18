<?php

namespace OpenDominion\Factories;

use DB;
use OpenDominion\Exceptions\GameException;
use OpenDominion\Helpers\AIHelper;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\DominionSpell;
use OpenDominion\Models\Pack;
use OpenDominion\Models\Race;
use OpenDominion\Models\Realm;
use OpenDominion\Models\Round;
use OpenDominion\Models\Spell;
use OpenDominion\Models\User;
use OpenDominion\Services\Dominion\AutomationService;
use OpenDominion\Services\Dominion\QueueService;

class DominionFactory
{
    /**
     * Starting land sizes for non-player dominions using a Stratified Sampling Distribution.
     * Each bucket defines a land size range and percentage of total NPDs.
     *
     * Sample distribution for 100 NPDs:
     *   420-434: ████
     *   435-449: ██████████
     *   450-464: ████████████████████
     *   465-479: ███████████████
     *   480-494: ██████████
     *   495-509: ███████
     *   510-524: █████
     *   525-539: ████████
     *   540-554: ██████
     *   555-569: ██████
     *   570-584: █████
     *   585-599: █████
     *
     * @var array<int, array{min: int, max: int, percentage: float}>
     */
    public const NON_PLAYER_LAND_DISTRIBUTION = [
        ['min' => 420, 'max' => 434, 'percentage' => 0.04],
        ['min' => 435, 'max' => 449, 'percentage' => 0.10],
        ['min' => 450, 'max' => 464, 'percentage' => 0.20],
        ['min' => 465, 'max' => 479, 'percentage' => 0.15],
        ['min' => 480, 'max' => 494, 'percentage' => 0.10],
        ['min' => 495, 'max' => 509, 'percentage' => 0.07],
        ['min' => 510, 'max' => 524, 'percentage' => 0.05],
        ['min' => 525, 'max' => 539, 'percentage' => 0.075],
        ['min' => 540, 'max' => 554, 'percentage' => 0.0575],
        ['min' => 555, 'max' => 569, 'percentage' => 0.055],
        ['min' => 570, 'max' => 584, 'percentage' => 0.0525],
        ['min' => 585, 'max' => 599, 'percentage' => 0.05],
    ];

    /**
     * Attempts made to find an unused name when creating a non-player dominion.
     */
    protected const NON_PLAYER_NAME_ATTEMPTS = 3;

    /**
     * @var array{dominion_names: array<int, string>, race_names: array<string, array<int, string>>}|null
     */
    protected ?array $nonPlayerNames = null;

    /**
     * Returns stratified starting land sizes for a batch of non-player dominions.
     *
     * @return array<int, int>
     */
    public function getNonPlayerLandSizes(int $count): array
    {
        $landSizes = [];
        foreach (static::NON_PLAYER_LAND_DISTRIBUTION as $bucket) {
            $bucketCount = (int)round($count * $bucket['percentage']);
            for ($i = 0; $i < $bucketCount; $i++) {
                $landSizes[] = mt_rand($bucket['min'], $bucket['max']);
            }
        }

        return $landSizes;
    }

    /**
     * Returns a single starting land size weighted by the non-player land distribution.
     */
    public function getRandomNonPlayerLandSize(): int
    {
        $roll = mt_rand(1, 10000) / 10000;
        $cumulative = 0;

        foreach (static::NON_PLAYER_LAND_DISTRIBUTION as $bucket) {
            $cumulative += $bucket['percentage'];
            if ($roll <= $cumulative) {
                return mt_rand($bucket['min'], $bucket['max']);
            }
        }

        $lastBucket = last(static::NON_PLAYER_LAND_DISTRIBUTION);

        return mt_rand($lastBucket['min'], $lastBucket['max']);
    }

    /**
     * Creates a non-player dominion with randomly generated ruler and dominion names.
     *
     * Retries with new names when the generated names are already taken.
     *
     * @throws GameException
     */
    public function createRandomNonPlayer(Realm $realm, Race $race, int $landSize, ?float $specRatio = null): ?Dominion
    {
        $names = $this->getNonPlayerNames();
        $generalNames = collect($names['dominion_names']);
        // Elevated chance for race-specific names
        $racePool = isset($names['race_names'][$race->name]) ? collect($names['race_names'][$race->name]) : null;

        for ($attempt = 0; $attempt < static::NON_PLAYER_NAME_ATTEMPTS; $attempt++) {
            $rulerName = $generalNames->random();
            $dominionName = ($racePool && mt_rand(1, 100) <= 10)
                ? $racePool->random()
                : $generalNames->random();
            if (strlen($rulerName) > strlen($dominionName)) {
                $swap = $rulerName;
                $rulerName = $dominionName;
                $dominionName = $swap;
            }

            $dominion = $this->createNonPlayer($realm, $race, $rulerName, $dominionName, $landSize, $specRatio);
            if ($dominion) {
                return $dominion;
            }
        }

        return null;
    }

    /**
     * @return array{dominion_names: array<int, string>, race_names: array<string, array<int, string>>}
     */
    protected function getNonPlayerNames(): array
    {
        if ($this->nonPlayerNames === null) {
            $namesJson = json_decode(file_get_contents(base_path('app/data/dominion_names.json')), true);
            $this->nonPlayerNames = [
                'dominion_names' => $namesJson['dominion_names'],
                'race_names' => $namesJson['race_names'] ?? [],
            ];
        }

        return $this->nonPlayerNames;
    }

    /**
     * Splits a non-player dominion's incoming defense into hourly training batches.
     *
     * One to three batches arrive between hours 5 and 10 and one or two arrive between hours 11 and 13.
     * The same 40-60% share of each unit type is held back for the late batches, so the late share of
     * total defense stays within that range regardless of the spec/elite mix.
     *
     * @return array<int, array<string, int>> Training queue resources keyed by hour
     */
    public function getNonPlayerIncomingDefenseSchedule(int $incSpecs, int $incElites): array
    {
        $earlyHours = collect(range(5, 10))->random(mt_rand(1, 3));
        $lateHours = collect(range(11, 13))->random(mt_rand(1, 2));
        $lateFraction = mt_rand(40, 60) / 100;

        $late = [
            'military_unit2' => (int) round($incSpecs * $lateFraction),
            'military_unit3' => (int) round($incElites * $lateFraction),
        ];
        $early = [
            'military_unit2' => $incSpecs - $late['military_unit2'],
            'military_unit3' => $incElites - $late['military_unit3'],
        ];

        $schedule = $this->splitIncomingUnitsAcrossHours($early, $earlyHours->all())
            + $this->splitIncomingUnitsAcrossHours($late, $lateHours->all());
        ksort($schedule);

        return $schedule;
    }

    /**
     * Spreads incoming units across the given hours. Each hour but the last takes a fifth to a third of
     * the remaining amount of one unit type, and the last hour takes whatever is left.
     *
     * @param array<string, int> $units
     * @param array<int, int> $hours
     * @return array<int, array<string, int>>
     */
    protected function splitIncomingUnitsAcrossHours(array $units, array $hours): array
    {
        $bulkHour = array_pop($hours);

        $schedule = [];
        foreach ($hours as $hour) {
            $unitType = ($units['military_unit3'] > 0 && random_chance(0.5)) ? 'military_unit3' : 'military_unit2';
            $amount = mt_rand(intdiv($units[$unitType], 5), intdiv($units[$unitType], 3));
            $units[$unitType] -= $amount;
            $schedule[$hour] = [$unitType => $amount];
        }

        $schedule[$bulkHour] = $units;

        return $schedule;
    }

    /**
     * Creates and returns a new Dominion instance.
     *
     * @param User $user
     * @param Realm $realm
     * @param Race $race
     * @param string $rulerName
     * @param string $dominionName
     * @param Pack|null $pack
     * @return Dominion
     * @throws GameException
     */
    public function create(
        User $user,
        Realm $realm,
        Race $race,
        string $rulerName,
        string $dominionName,
        string $protectionType = 'advanced',
        ?Pack $pack = null
    ): Dominion {
        $this->guardAgainstMultipleDominionsInARound($user, $realm->round);
        $this->guardAgainstMismatchedAlignments($race, $realm, $realm->round);

        $startingBuildings = $this->getStartingBuildings($protectionType);

        $startingLand = $this->getStartingLand(
            $race,
            $this->getStartingBarrenLand($protectionType),
            $startingBuildings
        );

        $startingAttributes = $this->getStartingAttributes($protectionType);

        $additionalAttributes = $this->getLateStartAttributes($realm->round);
        foreach ($additionalAttributes as $attribute => $value) {
            $startingAttributes[$attribute] += $value;
        }

        $dominion = Dominion::create([
            'user_id' => $user->id,
            'round_id' => $realm->round->id,
            'realm_id' => $realm->id,
            'race_id' => $race->id,
            'pack_id' => $pack->id ?? null,

            'ruler_name' => $rulerName,
            'name' => $dominionName,
            'prestige' => 250,

            'peasants' => $startingAttributes['peasants'],
            'peasants_last_hour' => 0,

            'draft_rate' => 90,
            'morale' => 100,
            'spy_strength' => 100,
            'wizard_strength' => 100,

            'daily_platinum' => $startingAttributes['daily_platinum'],
            'daily_land' => $startingAttributes['daily_land'],
            'daily_actions' => $startingAttributes['daily_actions'],
            'ai_enabled' => $startingAttributes['ai_enabled'],
            'ai_config' => $startingAttributes['ai_config'],

            'resource_platinum' => $startingAttributes['resource_platinum'],
            'resource_food' => $startingAttributes['resource_food'],
            'resource_lumber' => $startingAttributes['resource_lumber'],
            'resource_mana' => $startingAttributes['resource_mana'],
            'resource_ore' => $startingAttributes['resource_ore'],
            'resource_gems' => $startingAttributes['resource_gems'],
            'resource_tech' => $startingAttributes['resource_tech'],
            'resource_boats' => $startingAttributes['resource_boats'],
            'resource_ships' => 0,
            'resource_warships' => 0,

            'improvement_science' => 0,
            'improvement_keep' => 0,
            'improvement_spires' => 0,
            'improvement_forges' => 0,
            'improvement_walls' => 0,
            'improvement_harbor' => 0,

            'military_draftees' => $startingAttributes['military_draftees'],
            'military_unit1' => $startingAttributes['military_unit1'],
            'military_unit2' => $startingAttributes['military_unit2'],
            'military_unit3' => $startingAttributes['military_unit3'],
            'military_unit4' => $startingAttributes['military_unit4'],
            'military_spies' => $startingAttributes['military_spies'],
            'military_assassins' => $startingAttributes['military_assassins'],
            'military_wizards' => $startingAttributes['military_wizards'],
            'military_archmages' => $startingAttributes['military_archmages'],

            'land_plain' => $startingLand['land_plain'],
            'land_mountain' => $startingLand['land_mountain'],
            'land_swamp' => $startingLand['land_swamp'],
            'land_cavern' => $startingLand['land_cavern'],
            'land_forest' => $startingLand['land_forest'],
            'land_hill' => $startingLand['land_hill'],
            'land_water' => $startingLand['land_water'],

            'building_home' => $startingBuildings['building_home'],
            'building_alchemy' => $startingBuildings['building_alchemy'],
            'building_farm' => $startingBuildings['building_farm'],
            'building_smithy' => 0,
            'building_masonry' => 0,
            'building_ore_mine' => 0,
            'building_gryphon_nest' => 0,
            'building_tower' => 0,
            'building_wizard_guild' => 0,
            'building_temple' => 0,
            'building_diamond_mine' => 0,
            'building_school' => 0,
            'building_lumberyard' => $startingBuildings['building_lumberyard'],
            'building_forest_haven' => 0,
            'building_factory' => 0,
            'building_guard_tower' => 0,
            'building_shrine' => 0,
            'building_barracks' => 0,
            'building_dock' => 0,
            'building_shipyard' => 0,

            'protection_type' => $startingAttributes['protection_type'],
            'protection_ticks' => $startingAttributes['protection_ticks'],
            'protection_ticks_remaining' => $startingAttributes['protection_ticks_remaining'],
            'protection_finished' => $startingAttributes['protection_finished'],
        ]);

        if ($protectionType == 'quick') {
            // Add incoming land for quick start
            $queueService = app(QueueService::class);
            $queueService->queueResources('exploration', $dominion, ['land_plain' => 60], 12);
        }

        if (!$realm->round->hasStarted()) {
            $realmPlayers = $realm->dominions()
                ->human()
                ->with('user')
                ->get();

            $realm->rating = (int) round(
                $realmPlayers->avg(
                    fn (Dominion $realmDominion): float => $realmDominion->user->getEffectiveRating()
                ) ?? 0
            );
            $realm->save();
        }

        return $dominion;
    }

    /**
     * Resets a Dominion to an equivalent state as a new registration.
     *
     * @param  Dominion $dominion
     * @param  Race $race
     * @param string $name
     * @param string $rulerName
     * @param string $protectionType
     * @throws GameException
     */
    public function restart(Dominion $dominion, Race $race, string|null $name, string|null $rulerName, string|null $protectionType): void
    {
        // Reset Queues
        DB::table('dominion_queue')
            ->where('dominion_id', $dominion->id)
            ->delete();

        // Reset Spells
        DominionSpell::where('dominion_id', $dominion->id)->delete();

        // Reset Techs
        DB::table('dominion_techs')
            ->where('dominion_id', $dominion->id)
            ->delete();

        // Reset Heroes
        DB::table('heroes')
            ->where('dominion_id', $dominion->id)
            ->delete();

        // Reset Notifications
        DB::table('notifications')
            ->where('notifiable_type', Dominion::class)
            ->where('notifiable_id', $dominion->id)
            ->delete();

        // Reset History (the restart record saved below becomes the first entry)
        $dominion->history()->delete();

        // Reset starting buildings
        $startingBuildings = $this->getStartingBuildings($protectionType);
        foreach ($startingBuildings as $building_type => $value) {
            $dominion->{$building_type} = $value;
        }

        // Reset starting land
        $startingLand = $this->getStartingLand(
            $race,
            $this->getStartingBarrenLand($protectionType),
            $startingBuildings
        );
        foreach ($startingLand as $land_type => $value) {
            $dominion->{$land_type} = $value;
        }

        // Reset other starting attributes
        $startingAttributes = $this->getStartingAttributes($protectionType);
        foreach ($startingAttributes as $attribute => $value) {
            $dominion->{$attribute} = $value;
        }

        // Reset statistics
        $modelAttributes = $dominion->getAttributes();
        foreach ($modelAttributes as $attr => $value) {
            if (substr_compare($attr, 'stat_', 0, 5) === 0) {
                $dominion->{$attr} = 0;
            }
        }

        // Additional late start resources
        $additionalAttributes = $this->getLateStartAttributes($dominion->round);
        foreach ($additionalAttributes as $attribute => $value) {
            $dominion->{$attribute} += $value;
        }

        $dominion->race_id = $race->id;
        if ($name !== null) {
            $dominion->name = $name;
        }
        if ($rulerName !== null) {
            $dominion->ruler_name = $rulerName;
        }

        $dominion->updated_at = now();
        $dominion->save([
            'event' => \OpenDominion\Services\Dominion\HistoryService::EVENT_ACTION_RESTART,
            'action' => $protectionType
        ]);

        if ($protectionType == 'quick') {
            // Add incoming land for quick start
            $dominion->refresh();
            $queueService = app(QueueService::class);
            $queueService->queueResources('exploration', $dominion, ['land_plain' => 60], 12);
        }
    }

    /**
     * @param User $user
     * @param Round $round
     * @throws GameException
     */
    protected function guardAgainstMultipleDominionsInARound(User $user, Round $round): void
    {
        $dominionCount = Dominion::query()
            ->where([
                'user_id' => $user->id,
                'round_id' => $round->id,
            ])
            ->count();

        if ($dominionCount > 0) {
            throw new GameException('User already has a dominion in this round');
        }
    }

    /**
     * @param Race $race
     * @param Realm $realm
     * @param Round $round
     * @throws GameException
     */
    protected function guardAgainstMismatchedAlignments(Race $race, Realm $realm, Round $round): void
    {
        if (!$round->mixed_alignment && $race->alignment !== $realm->alignment) {
            throw new GameException('Race and realm alignment do not match');
        }
    }

    /**
     * Get amount of barren land a new Dominion starts with.
     *
     * @return array
     */
    protected function getStartingBarrenLand(string $protectionType = 'quick'): array
    {
        if ($protectionType == 'quick') {
            return [
                'land_plain' => 500,
                'land_mountain' => 0,
                'land_swamp' => 0,
                'land_cavern' => 0,
                'land_forest' => 0,
                'land_hill' => 0,
                'land_water' => 0,
            ];
        }

        return [
            'land_plain' => 350,
            'land_mountain' => 0,
            'land_swamp' => 0,
            'land_cavern' => 0,
            'land_forest' => 0,
            'land_hill' => 0,
            'land_water' => 0,
        ];
    }

    /**
     * Get amount of buildings a new Dominion starts with.
     *
     * @return array
     */
    protected function getStartingBuildings(string $protectionType = 'quick'): array
    {
        $startingBuildings = [
            'building_home' => 0,
            'building_alchemy' => 0,
            'building_farm' => 0,
            'building_smithy' => 0,
            'building_masonry' => 0,
            'building_ore_mine' => 0,
            'building_gryphon_nest' => 0,
            'building_tower' => 0,
            'building_wizard_guild' => 0,
            'building_temple' => 0,
            'building_diamond_mine' => 0,
            'building_school' => 0,
            'building_lumberyard' => 0,
            'building_forest_haven' => 0,
            'building_factory' => 0,
            'building_guard_tower' => 0,
            'building_shrine' => 0,
            'building_barracks' => 0,
            'building_dock' => 0,
            'building_shipyard' => 0,
        ];

        return $startingBuildings;
    }

    /**
     * Get amount of total starting land a new Dominion starts with, factoring
     * in both buildings and barren land.
     *
     * @param Race $race
     * @param array $startingBarrenLand
     * @param array $startingBuildings
     * @return array
     */
    protected function getStartingLand(Race $race, array $startingBarrenLand, array $startingBuildings): array
    {
        $startingLand = [
            'land_plain' => $startingBarrenLand['land_plain'],
            'land_mountain' => $startingBarrenLand['land_mountain'],
            'land_swamp' => $startingBarrenLand['land_swamp'],
            'land_cavern' => $startingBarrenLand['land_cavern'],
            'land_forest' => $startingBarrenLand['land_forest'],
            'land_hill' => $startingBarrenLand['land_hill'],
            'land_water' => $startingBarrenLand['land_water'],
        ];

        $startingLand["land_{$race->home_land_type}"] += $startingBuildings['building_home'];

        return $startingLand;
    }

    /**
     * Get amount of total starting non-land, non-building attributes.
     *
     * @return array
     */
    protected function getStartingAttributes(string $protectionType = 'quick'): array
    {
        $startingAttributes = [
            'prestige' => 250,
            'peasants' => 1000,
            'peasants_last_hour' => 0,

            'draft_rate' => 90,
            'morale' => 100,
            'spy_strength' => 100,
            'wizard_strength' => 100,

            'daily_platinum' => 0,
            'daily_land' => 0,
            'daily_actions' => AutomationService::DAILY_ACTIONS,
            'ai_enabled' => false,
            'ai_config' => null,

            'resource_platinum' => 120000,
            'resource_food' => 15000,
            'resource_lumber' => 15000,
            'resource_ore' => 0,
            'resource_mana' => 0,
            'resource_gems' => 0,
            'resource_tech' => 0,
            'resource_boats' => 0,
            'resource_ships' => 0,
            'resource_warships' => 0,

            'improvement_science' => 0,
            'improvement_keep' => 0,
            'improvement_spires' => 0,
            'improvement_forges' => 0,
            'improvement_walls' => 0,
            'improvement_harbor' => 0,

            'military_draftees' => 300,
            'military_unit1' => 0,
            'military_unit2' => 0,
            'military_unit3' => 0,
            'military_unit4' => 0,
            'military_spies' => 0,
            'military_assassins' => 0,
            'military_wizards' => 0,
            'military_archmages' => 0,

            'discounted_land' => 0,
            'highest_land_achieved' => 350,
            'royal_guard_active_at' => null,
            'elite_guard_active_at' => null,
            'black_guard_active_at' => null,

            'protection_type' => $protectionType,
            'protection_ticks' => 48,
            'protection_ticks_remaining' => 49,
            'protection_finished' => false,
        ];

        if ($protectionType == 'quick') {
            $startingAttributes['resource_platinum'] = 50000;
            $startingAttributes['military_draftees'] = 150;
            $startingAttributes['highest_land_achieved'] = 560;
            $startingAttributes['protection_ticks'] = 36;
            $startingAttributes['protection_ticks_remaining'] = 37;
        }

        return $startingAttributes;
    }

    /**
     * Get additional resources awarded due to late start.
     *
     * @param Round $round
     * @return array
     */
    protected function getLateStartAttributes(Round $round): array
    {
        $days = 0;
        if ($round->daysInRound() > 1) {
            // Late start resources kick in starting day 2
            $days = $round->daysInRound() - 1; // Day 2 = 1x multiplier, Day 3 = 2x, etc.
        }

        return [
            'resource_platinum' => (10000 * $days),
            'resource_food' => (1500 * $days),
            'resource_lumber' => (2500 * $days),
            'resource_ore' => (2500 * $days),
            'resource_mana' => (1000 * $days),
            'resource_gems' => (25000 * $days),
            'resource_tech' => (2500 * $days),
            'resource_boats' => (25 * $days),
            'military_draftees' => (120 * $days),
        ];
    }

    /**
     * Creates and returns a new Dominion instance.
     *
     * @param Realm $realm
     * @param Race $race
     * @param string $rulerName
     * @param string $dominionName
     * @param int $landSize
     * @param float|null $specRatio Share of defense in spec units, randomized when null
     * @return Dominion
     * @throws GameException
     */
    public function createNonPlayer(
        Realm $realm,
        Race $race,
        string $rulerName,
        string $dominionName,
        int $landSize,
        ?float $specRatio = null
    ): ?Dominion {
        $this->guardAgainstMismatchedAlignments($race, $realm, $realm->round);

        // Generate random starting build
        $startingAttributes = $this->getStartingAttributes();
        $startingBuildings = $this->getNonPlayerBuildings($race, $landSize);
        $startingLand = $this->getNonPlayerLand($race, $startingBuildings, $landSize);

        $dominion = new Dominion([
            'user_id' => null,
            'round_id' => $realm->round->id,
            'realm_id' => $realm->id,
            'race_id' => $race->id,
            'pack_id' => null,

            'ruler_name' => $rulerName,
            'name' => $dominionName,
            'prestige' => 250,

            'peasants' => 10 * $landSize,
            'peasants_last_hour' => 0,

            'draft_rate' => 0,
            'morale' => 100,
            'spy_strength' => 100,
            'wizard_strength' => 100,

            'resource_platinum' => 0,
            'resource_food' => 100 * $landSize,
            'resource_lumber' => 100 * $landSize,
            'resource_mana' => 100 * $landSize,
            'resource_ore' => 100 * $landSize,
            'resource_gems' => 0,
            'resource_tech' => 0,
            'resource_boats' => 0,
            'resource_ships' => 0,
            'resource_warships' => 0,

            'improvement_science' => 0,
            'improvement_keep' => 0,
            'improvement_spires' => 0,
            'improvement_forges' => 0,
            'improvement_walls' => 0,
            'improvement_harbor' => 0,

            'military_draftees' => mt_rand(0, $landSize),
            'military_unit1' => 0,
            'military_unit2' => 0,
            'military_unit3' => 0,
            'military_unit4' => 0,
            'military_spies' => 15,
            'military_assassins' => 0,
            'military_wizards' => 15,
            'military_archmages' => 0,

            'land_plain' => $startingLand['land_plain'],
            'land_mountain' => $startingLand['land_mountain'],
            'land_swamp' => $startingLand['land_swamp'],
            'land_cavern' => $startingLand['land_cavern'],
            'land_forest' => $startingLand['land_forest'],
            'land_hill' => $startingLand['land_hill'],
            'land_water' => $startingLand['land_water'],

            'building_home' => $startingBuildings['building_home'],
            'building_alchemy' => $startingBuildings['building_alchemy'],
            'building_farm' => $startingBuildings['building_farm'],
            'building_smithy' => $startingBuildings['building_smithy'],
            'building_masonry' => 0,
            'building_ore_mine' => $startingBuildings['building_ore_mine'],
            'building_gryphon_nest' => 0,
            'building_tower' => $startingBuildings['building_tower'],
            'building_wizard_guild' => 0,
            'building_temple' => $startingBuildings['building_temple'],
            'building_diamond_mine' => 0,
            'building_school' => 0,
            'building_lumberyard' => $startingBuildings['building_lumberyard'],
            'building_forest_haven' => 0,
            'building_factory' => $startingBuildings['building_factory'],
            'building_guard_tower' => $startingBuildings['building_guard_tower'],
            'building_shrine' => 0,
            'building_barracks' => 0,
            'building_dock' => $startingBuildings['building_dock'],
            'building_shipyard' => 0,

            'royal_guard_active_at' => (clone $realm)->round->start_date->addDays(6),
            'protection_type' => 'bot',
            'protection_ticks' => 1,
            'protection_ticks_remaining' => 0,
            'protection_finished' => true,
        ]);

        // Generate Military
        if ($specRatio === null) {
            $specRatio = 1;
            if (random_chance(0.85)) {
                $specRatio = mt_rand(50, 75) / 100;
            }
        }

        $militaryCalculator = app(\OpenDominion\Calculators\Dominion\MilitaryCalculator::class);
        $defenseMod = $militaryCalculator->getDefensivePowerMultiplier($dominion) + 0.1;
        $specPower = $militaryCalculator->getUnitPowerWithPerks($dominion, null, null, $race->units[1], 'defense');
        $elitePower = $militaryCalculator->getUnitPowerWithPerks($dominion, null, null, $race->units[2], 'defense');

        if (random_chance(0.85)) {
            $accuracy = mt_rand(95, 105) * mt_rand(95, 105) / 10000;
        } else {
            // 15% spawn with 15-20% more DP
            $accuracy = 1.1 + (mt_rand(50, 100) / 1000);
        }
        if ($landSize > 500) {
            $defense = 34 * exp(0.008 * $landSize) * $accuracy;
        } else {
            $defense = 55 * exp(0.007 * $landSize) * $accuracy;
        }
        $defense -= ($dominion->military_draftees * $defenseMod);
        $dominion->military_unit2 = (int) ($defense / $defenseMod / $specPower * $specRatio);
        $dominion->military_unit3 = (int) ($defense / $defenseMod / $elitePower * (1 - $specRatio));
        if ($accuracy < 1.15) {
            // Add some spec OP to normalize networth
            $specOP = (int) (($accuracy - 0.9) / 0.2 * $landSize);
            $dominion->military_unit1 = $specOP + mt_rand(50, 100);
        }

        try {
            $dominion->save();
        } catch (\Illuminate\Database\QueryException $e) {
            return null;
        }

        // Add incoming units
        $queueService = app(QueueService::class);
        $additionalDefense = (2 * $landSize) + mt_rand(200, 500);
        $incSpecs = (int) ($additionalDefense / $defenseMod / $specPower * $specRatio);
        $incElites = (int) ($additionalDefense / $defenseMod / $elitePower * (1 - $specRatio));
        foreach ($this->getNonPlayerIncomingDefenseSchedule($incSpecs, $incElites) as $hour => $resources) {
            $queueService->queueResources('training', $dominion, $resources, $hour);
        }

        // Cast spells
        $spell = Spell::where('key', 'ares_call')->first();
        DominionSpell::insert([
            'dominion_id' => $dominion->id,
            'spell_id' => $spell->id,
            'duration' => 12,
            'cast_by_dominion_id' => $dominion->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $spell = Spell::where('key', 'midas_touch')->first();
        DominionSpell::insert([
            'dominion_id' => $dominion->id,
            'spell_id' => $spell->id,
            'duration' => 12,
            'cast_by_dominion_id' => $dominion->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $dominion;
    }

    /**
     * Get the number of buildings a non player Dominion starts with.
     *
     * @param Race $race
     * @param int $landSize
     * @return array
     */
    protected function getNonPlayerBuildings(Race $race, int $landSize): array
    {
        $startingBuildings = [
            'building_home' => 10,
            'building_alchemy' => 30,
            'building_farm' => 30,
            'building_smithy' => 0,
            'building_masonry' => 0,
            'building_ore_mine' => 0,
            'building_gryphon_nest' => 0,
            'building_tower' => mt_rand(13, 0.044 * $landSize),
            'building_wizard_guild' => 0,
            'building_temple' => 0,
            'building_diamond_mine' => 0,
            'building_school' => 0,
            'building_lumberyard' => 20,
            'building_forest_haven' => 0,
            'building_factory' => 42 * random_chance(0.75),
            'building_guard_tower' => 0,
            'building_shrine' => 0,
            'building_barracks' => 0,
            'building_dock' => 0,
            'building_shipyard' => 0,
        ];

        // Races housed on barren water get food from docks and leave remaining land as barren water
        $usesBarrenWater = app(AIHelper::class)->usesBarrenWater($race);
        if ($usesBarrenWater) {
            $startingBuildings['building_home'] = 0;
            $startingBuildings['building_farm'] = 0;
        }

        $landAvailable = $landSize - array_sum($startingBuildings);
        $racesWithoutOre = ['Firewalker', 'Lizardfolk', 'Merfolk', 'Nox', 'Orc', 'Spirit', 'Sylvan', 'Undead', 'Vampire'];
        $landBasedRaces = ['Gnome', 'Icekin', 'Nox', 'Sylvan', 'Wood Elf'];

        // Ore Mines
        if (!in_array($race->name, $racesWithoutOre)) {
            if (in_array($race->name, ['Gnome', 'Icekin'])) {
                $startingBuildings['building_ore_mine'] += min(100, $landAvailable);
            } else {
                $startingBuildings['building_ore_mine'] += 20;
                if ($race->name == 'Troll') {
                    $startingBuildings['building_ore_mine'] += 20;
                }
            }
            $landAvailable -= $startingBuildings['building_ore_mine'];
        }

        // Docks
        if ($usesBarrenWater) {
            $startingBuildings['building_dock'] += min((int) round(AIHelper::BARREN_WATER_STARTING_DOCK_PERCENTAGE * $landSize), max(0, $landAvailable));
            $landAvailable -= $startingBuildings['building_dock'];
        }

        // Temples
        if ($landAvailable > 100) {
            $startingBuildings['building_temple'] += min(mt_rand(15, max(30, 0.05 * $landSize)), $landAvailable);
            $landAvailable -= $startingBuildings['building_temple'];
        }

        // Alchemies
        $startingBuildings['building_alchemy'] += min(mt_rand(20, 170), $landAvailable);
        $landAvailable -= ($startingBuildings['building_alchemy'] - 30);

        // Smithies
        if (!in_array($race->name, $landBasedRaces) && $landAvailable > 50) {
            $maxSmithies = (int) round(0.18 * $landSize);
            $startingBuildings['building_smithy'] += min(mt_rand(20, $maxSmithies), $landAvailable);
            $landAvailable -= $startingBuildings['building_smithy'];
        }

        // Guard Towers
        if (!in_array($race->name, $landBasedRaces) && !$usesBarrenWater && $landAvailable > 150) {
            $startingBuildings['building_guard_tower'] += min(mt_rand(40, 100), $landAvailable);
            $landAvailable -= $startingBuildings['building_guard_tower'];
        }

        // Remainder into Homes
        if ($landAvailable > 0 && !$usesBarrenWater) {
            $startingBuildings['building_home'] += $landAvailable;
        }

        return $startingBuildings;
    }

    /**
     * Get amount of total starting land a non player Dominion starts with.
     *
     * Land not covered by buildings is left barren on the race's home land type.
     *
     * @param Race $race
     * @param array $startingBuildings
     * @param int $landSize
     * @return array
     */
    protected function getNonPlayerLand(Race $race, array $startingBuildings, int $landSize): array
    {
        $startingLand = [
            'land_plain' => $startingBuildings['building_alchemy'] + $startingBuildings['building_farm'] + $startingBuildings['building_smithy'],
            'land_mountain' => $startingBuildings['building_ore_mine'],
            'land_swamp' => $startingBuildings['building_temple'] + $startingBuildings['building_tower'],
            'land_cavern' => 0,
            'land_forest' => $startingBuildings['building_lumberyard'],
            'land_hill' => $startingBuildings['building_factory'] + $startingBuildings['building_guard_tower'],
            'land_water' => $startingBuildings['building_dock'],
        ];

        $startingLand["land_{$race->home_land_type}"] += $startingBuildings['building_home'];
        $startingLand["land_{$race->home_land_type}"] += max(0, $landSize - array_sum($startingBuildings));

        return $startingLand;
    }

    /**
     * Get the quick start options for all races.
     *
     * @return array
     */
    public function getQuickStartOptions(): array
    {
        $filesystem = app(\Illuminate\Filesystem\Filesystem::class);
        $files = $filesystem->files(base_path('app/data/quickstarts'));

        return collect($files)->map(function ($file) {
            $filename = $file->getFilename();
            $parts = explode('_', str_replace('.json', '', $filename));

            return [
                'filename' => $filename,
                'race' => $parts[0],
                'type' => $parts[1],
                'size' => $parts[2],
                'variant' => isset($parts[3]) ? $parts[3] : 'base'
            ];
        })->all();
    }

    /**
     * Return the quick start data from a filen.
     *
     * @param string $filename
     * @return array
     */
    public function getQuickStartData(string $filename): array
    {
        $filesystem = app(\Illuminate\Filesystem\Filesystem::class);
        $json = json_decode($filesystem->get(base_path('app/data/quickstarts/' . $filename)));
        return $json;
    }
}
