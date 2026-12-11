<?php

namespace OpenDominion\Services\Dominion\Actions;

use DB;
use OpenDominion\Exceptions\GameException;
use OpenDominion\Helpers\RelicHelper;
use OpenDominion\Helpers\TreasureMapHelper;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\Relic;
use OpenDominion\Services\Dominion\RelicService;
use OpenDominion\Services\Dominion\TreasureMapService;
use OpenDominion\Traits\DominionGuardsTrait;

class TreasureMapActionService
{
    use DominionGuardsTrait;

    public function __construct(
        protected RelicHelper $relicHelper,
        protected RelicService $relicService,
        protected TreasureMapHelper $treasureMapHelper,
        protected TreasureMapService $treasureMapService,
    ) {
    }

    /**
     * Digs at one site of a treasure map. The first dig starts the expedition, which binds the
     * map: it can no longer be listed or stolen. Finding the treasure grants two relics, even
     * into a full inventory; running out of supplies loses the map. Either way the map is used
     * up and moves to history.
     *
     * @return array{
     *     message: string,
     *     result: string,
     *     site: int,
     *     log: array<int, array{type: string, text: string, quote: string|null}>,
     *     days: int,
     *     status: string,
     *     sites: array<int, array{name: string, description: string, dug: bool, role: string|null}>,
     *     rewards: array<int, array{name: string, rarity: string, rarityClass: string, category: string}>
     * }
     */
    public function dig(Dominion $dominion, Relic $map, int $site): array
    {
        $this->guardLockedDominion($dominion);
        $this->guardActionsDuringTick($dominion);

        return DB::transaction(function () use ($dominion, $map, $site) {
            $map = Relic::query()->lockForUpdate()->findOrFail($map->id);

            if ($map->dominion_id !== $dominion->id || !$map->isHeld() || !$map->isTreasureMap()) {
                throw new GameException('That treasure map does not belong to you.');
            }

            $state = $map->map_state;

            if (!isset($state['sites'][$site])) {
                throw new GameException('There is no such place on the map.');
            }

            if (in_array($site, array_column($state['digs'], 'site'), true)) {
                throw new GameException('Ye already dug there.');
            }

            $wasUnstarted = $map->mapStatus() === Relic::MAP_STATUS_UNSTARTED;
            $resolved = $this->treasureMapService->applyDig($state, $site);
            $state = $resolved['state'];
            $rewards = [];

            if ($wasUnstarted) {
                $map->is_bound = true;
                $map->is_listed = false;
            }

            $map->map_state = $state;

            if ($state['status'] === Relic::MAP_STATUS_WON) {
                foreach ($this->treasureMapService->getRewardRarities($map) as $rarity) {
                    $reward = $this->relicService->grant($dominion, Relic::SOURCE_TREASURE_MAP, $rarity, true);
                    if ($reward !== null) {
                        $rewards[] = $reward;
                    }
                }
                $state['rewards'] = array_map(fn (Relic $reward) => $reward->id, $rewards);
                $map->map_state = $state;
            }

            if ($map->isMapFinished()) {
                $map->sold_at = now();
            }

            $map->save();

            $log = [$this->treasureMapHelper->getDigLogEntry($map, $resolved['dig'])];
            if ($state['status'] === Relic::MAP_STATUS_LOST) {
                $log = array_slice($this->treasureMapHelper->getClientLog($map), -2);
            }

            return [
                'message' => $this->getMessage($map, $rewards),
                'result' => $resolved['dig']['result'],
                'site' => $site,
                'log' => $log,
                'days' => $state['days'],
                'status' => $state['status'],
                'sites' => $this->treasureMapHelper->getClientSites($map),
                'rewards' => $this->describeRewards($rewards),
            ];
        });
    }

    /**
     * The rewards a won map paid out, for the page.
     *
     * @return array<int, array{name: string, rarity: string, rarityClass: string, category: string}>
     */
    public function getRewards(Relic $map): array
    {
        $rewardIds = $map->map_state['rewards'] ?? [];

        if (empty($rewardIds)) {
            return [];
        }

        $rewards = Relic::query()->whereIn('id', $rewardIds)->orderBy('id')->get()->all();

        return $this->describeRewards($rewards);
    }

    /**
     * @param Relic[] $rewards
     * @return array<int, array{name: string, rarity: string, rarityClass: string, category: string}>
     */
    protected function describeRewards(array $rewards): array
    {
        return array_map(fn (Relic $relic) => [
            'name' => $relic->name,
            'rarity' => $this->relicHelper->getRarityLabel($relic->rarity),
            'rarityClass' => $this->relicHelper->getRarityClass($relic->rarity),
            'category' => $this->relicHelper->getCategoryLabel($relic->category),
        ], $rewards);
    }

    /**
     * @param Relic[] $rewards
     */
    protected function getMessage(Relic $map, array $rewards): string
    {
        return match ($map->mapStatus()) {
            Relic::MAP_STATUS_WON => sprintf(
                'Treasure found! Ye haul up %s.',
                implode(' and ', array_map(fn (Relic $relic) => $relic->name, $rewards))
            ),
            Relic::MAP_STATUS_LOST => sprintf('Marooned! %s is lost.', $map->name),
            default => sprintf('%d %s o\' supplies left.', $map->map_state['days'], str_plural('day', $map->map_state['days'])),
        };
    }
}
