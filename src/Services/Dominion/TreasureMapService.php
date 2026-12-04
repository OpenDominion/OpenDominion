<?php

namespace OpenDominion\Services\Dominion;

use OpenDominion\Helpers\RelicHelper;
use OpenDominion\Helpers\TreasureMapHelper;
use OpenDominion\Models\Relic;
use RuntimeException;

/**
 * The rules of the treasure map dig game: building a fair map, resolving a dig and choosing
 * the clue it reveals, and the rarities a win pays out. Works on map_state arrays and never
 * saves anything; TreasureMapActionService persists the result.
 */
class TreasureMapService
{
    public const ROLE_TREASURE = 'treasure';
    public const ROLE_TRAP = 'trap';
    public const ROLE_DECOY = 'decoy';

    public const RESULT_TREASURE = 'treasure';
    public const RESULT_TRAP = 'trap';
    public const RESULT_EMPTY = 'empty';

    protected const MAX_BUILD_ATTEMPTS = 1000;

    public function __construct(
        protected RelicHelper $relicHelper,
        protected TreasureMapHelper $treasureMapHelper,
    ) {
    }

    /**
     * A new, unstarted map: one treasure, one trap and decoys, shuffled. The treasure has
     * enough tags to give clues, each of its tags also appears on a decoy, and the trap shares
     * nothing with the treasure but blends in with some decoy.
     *
     * @return array{status: string, days: int, sites: array<int, array{location: string, role: string}>, digs: array, rewards: array}
     */
    public function generateMapState(): array
    {
        $config = config('relics.treasure_maps');
        $locations = array_values($this->treasureMapHelper->getLocations());
        $decoyCount = $config['sites'] - 2;

        for ($attempt = 0; $attempt < static::MAX_BUILD_ATTEMPTS; $attempt++) {
            $treasureOptions = array_values(array_filter($locations, fn ($location) => count($location['tags']) >= $config['min_treasure_tags']));
            $treasure = $treasureOptions[array_rand($treasureOptions)];

            $trapOptions = array_values(array_filter($locations, fn ($location) => $location['key'] !== $treasure['key'] && $this->sharedTagCount($location, $treasure) === 0));
            if (empty($trapOptions)) {
                continue;
            }
            $trap = $trapOptions[array_rand($trapOptions)];

            $decoyOptions = array_values(array_filter($locations, fn ($location) => !in_array($location['key'], [$treasure['key'], $trap['key']], true)));
            shuffle($decoyOptions);
            $decoys = array_slice($decoyOptions, 0, $decoyCount);

            foreach ($treasure['tags'] as $tag) {
                $decoysWithTag = count(array_filter($decoys, fn ($decoy) => in_array($tag, $decoy['tags'], true)));
                if ($decoysWithTag < $config['min_others_per_tag']) {
                    continue 2;
                }
            }

            if ($config['trap_blends_in'] && !collect($decoys)->contains(fn ($decoy) => $this->sharedTagCount($decoy, $trap) > 0)) {
                continue;
            }

            $sites = [
                ['location' => $treasure['key'], 'role' => static::ROLE_TREASURE],
                ['location' => $trap['key'], 'role' => static::ROLE_TRAP],
                ...array_map(fn ($decoy) => ['location' => $decoy['key'], 'role' => static::ROLE_DECOY], $decoys),
            ];
            shuffle($sites);

            return [
                'status' => Relic::MAP_STATUS_UNSTARTED,
                'days' => $config['supplies'],
                'sites' => $sites,
                'digs' => [],
                'rewards' => [],
            ];
        }

        throw new RuntimeException('Unable to build a valid treasure map; check the locations and treasure map config.');
    }

    /**
     * Resolves a dig at a site and returns the new state and the dig record. Assumes the
     * caller has checked the site is valid and undug and the expedition isn't over.
     *
     * @return array{state: array, dig: array{site: int, result: string, tag?: string|null, hint?: int, trap?: int}}
     */
    public function applyDig(array $state, int $site): array
    {
        $role = $state['sites'][$site]['role'];
        $state['status'] = Relic::MAP_STATUS_ACTIVE;

        if ($role === static::ROLE_TREASURE) {
            $dig = ['site' => $site, 'result' => static::RESULT_TREASURE];
            $state['days'] = max(0, $state['days'] - config('relics.treasure_maps.dig_cost'));
            $state['digs'][] = $dig;
            $state['status'] = Relic::MAP_STATUS_WON;

            return ['state' => $state, 'dig' => $dig];
        }

        if ($role === static::ROLE_TRAP) {
            $dig = ['site' => $site, 'result' => static::RESULT_TRAP, 'trap' => random_int(0, $this->treasureMapHelper->getTrapCount() - 1)];
            $state['days'] -= config('relics.treasure_maps.trap_cost');
        } else {
            $tag = $this->chooseHintTag($state);
            $dig = ['site' => $site, 'result' => static::RESULT_EMPTY, 'tag' => $tag];
            if ($tag !== null) {
                $dig['hint'] = random_int(0, max(0, $this->treasureMapHelper->getClueCount($tag) - 1));
            }
            $state['days'] -= config('relics.treasure_maps.dig_cost');
        }

        $state['digs'][] = $dig;

        if ($state['days'] <= 0) {
            $state['days'] = 0;
            $state['status'] = Relic::MAP_STATUS_LOST;
        }

        return ['state' => $state, 'dig' => $dig];
    }

    /**
     * Picks a treasure tag not yet revealed, or null when all have been. In smart mode it
     * picks the tag that rules out the most undug sites.
     */
    public function chooseHintTag(array $state): ?string
    {
        $treasure = $this->getTreasureLocation($state);
        $revealed = $this->getRevealedTags($state);
        $remaining = array_values(array_diff($treasure['tags'], $revealed));

        if (empty($remaining)) {
            return null;
        }

        if (config('relics.treasure_maps.hint_mode') === 'smart') {
            $dugSites = array_column($state['digs'] ?? [], 'site');
            $openLocations = [];
            foreach ($state['sites'] as $index => $site) {
                if ($site['role'] !== static::ROLE_TREASURE && !in_array($index, $dugSites, true)) {
                    $openLocations[] = $this->treasureMapHelper->getLocation($site['location']);
                }
            }

            $scores = [];
            foreach ($remaining as $tag) {
                $scores[$tag] = count(array_filter($openLocations, fn ($location) => !in_array($tag, $location['tags'], true)));
            }

            $best = max($scores);
            $remaining = array_keys(array_filter($scores, fn ($score) => $score === $best));
        }

        return $remaining[array_rand($remaining)];
    }

    /**
     * Tags revealed by clues so far, in order.
     *
     * @return string[]
     */
    public function getRevealedTags(array $state): array
    {
        return array_values(array_filter(array_column($state['digs'] ?? [], 'tag')));
    }

    /**
     * @return array{key: string, name: string, description: string, tags: string[]}
     */
    public function getTreasureLocation(array $state): array
    {
        foreach ($state['sites'] as $site) {
            if ($site['role'] === static::ROLE_TREASURE) {
                return $this->treasureMapHelper->getLocation($site['location']);
            }
        }

        throw new RuntimeException('Treasure map has no treasure site.');
    }

    /**
     * The two rarities a won map pays out: one always a tier above the map, the other a tier
     * above only when the treasure was found on the first dig, else the map's own rarity.
     *
     * @return string[]
     */
    public function getRewardRarities(Relic $map): array
    {
        $upgraded = $this->relicHelper->getNextRarity($map->rarity);
        $foundOnFirstDig = count($map->map_state['digs'] ?? []) === 1;

        return [$upgraded, $foundOnFirstDig ? $upgraded : $map->rarity];
    }

    /**
     * @param array{tags: string[]} $a
     * @param array{tags: string[]} $b
     */
    protected function sharedTagCount(array $a, array $b): int
    {
        return count(array_intersect($a['tags'], $b['tags']));
    }
}
