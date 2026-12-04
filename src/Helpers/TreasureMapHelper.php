<?php

namespace OpenDominion\Helpers;

use OpenDominion\Models\Relic;
use RuntimeException;

/**
 * Text and data for treasure maps: locations, clue lines and trap messages, plus the views of
 * a map that are safe to send to the page (no treasure or trap until the expedition ends).
 */
class TreasureMapHelper
{
    /** @var array|null parsed data file */
    protected ?array $dataCache = null;

    /**
     * @return array<string, array{key: string, name: string, description: string, tags: string[]}>
     */
    public function getLocations(): array
    {
        return collect($this->loadData()['locations'])->keyBy('key')->all();
    }

    /**
     * @return array{key: string, name: string, description: string, tags: string[]}
     */
    public function getLocation(string $key): array
    {
        $locations = $this->getLocations();

        if (!isset($locations[$key])) {
            throw new RuntimeException("Unknown treasure map location: {$key}");
        }

        return $locations[$key];
    }

    /**
     * Number of clue lines written for a tag.
     */
    public function getClueCount(string $tag): int
    {
        return count($this->loadData()['tags'][$tag] ?? []);
    }

    public function getClue(string $tag, int $index): string
    {
        return $this->loadData()['tags'][$tag][$index] ?? '';
    }

    public function getTrapCount(): int
    {
        return count($this->loadData()['traps']);
    }

    public function getTrapMessage(int $index): string
    {
        return $this->loadData()['traps'][$index] ?? '';
    }

    public function generateName(): string
    {
        $names = $this->loadData()['names'];

        return $names[array_rand($names)];
    }

    /**
     * The map's sites as the page may see them: name and description, whether each was dug,
     * and its role only once dug or once the expedition is over.
     *
     * @return array<int, array{name: string, description: string, dug: bool, role: string|null}>
     */
    public function getClientSites(Relic $map): array
    {
        $state = $map->map_state;
        $dugSites = array_column($state['digs'] ?? [], 'site');
        $isFinished = $map->isMapFinished();

        $sites = [];
        foreach ($state['sites'] as $index => $site) {
            $location = $this->getLocation($site['location']);
            $dug = in_array($index, $dugSites, true);
            $sites[] = [
                'name' => $location['name'],
                'description' => $location['description'],
                'dug' => $dug,
                'role' => $dug || $isFinished ? $site['role'] : null,
            ];
        }

        return $sites;
    }

    /**
     * The captain's log, rebuilt from the map's digs so a reload shows the same story.
     *
     * @return array<int, array{type: string, text: string, quote: string|null}>
     */
    public function getClientLog(Relic $map): array
    {
        $state = $map->map_state;
        $log = [$this->logEntry('intro', sprintf(
            "Ye step ashore. The map's X is smudged. It could be any o' these %d places.",
            count($state['sites'])
        ))];

        foreach ($state['digs'] ?? [] as $dig) {
            $log[] = $this->getDigLogEntry($map, $dig);
        }

        if (($state['status'] ?? null) === Relic::MAP_STATUS_LOST) {
            $log[] = $this->logEntry('lost', "The last biscuit's gone. The crew mutinies and sails for home.");
        }

        return $log;
    }

    /**
     * @param array{site: int, result: string, tag?: string|null, hint?: int, trap?: int} $dig
     * @return array{type: string, text: string, quote: string|null}
     */
    public function getDigLogEntry(Relic $map, array $dig): array
    {
        $siteName = $this->getLocation($map->map_state['sites'][$dig['site']]['location'])['name'];

        if ($dig['result'] === 'treasure') {
            return $this->logEntry('treasure', "At {$siteName}, yer shovel strikes wood. A chest, heavy with plunder!");
        }

        if ($dig['result'] === 'trap') {
            $cost = config('relics.treasure_maps.trap_cost');

            return $this->logEntry('trap', sprintf(
                '%s: %s (-%d %s)',
                $siteName,
                $this->getTrapMessage($dig['trap']),
                $cost,
                str_plural('day', $cost)
            ));
        }

        if (!empty($dig['tag'])) {
            return $this->logEntry('clue', "{$siteName}: no gold, but...", $this->getClue($dig['tag'], $dig['hint']));
        }

        return $this->logEntry('empty', "{$siteName}: nothin' but sand fleas. The trail tells ye nothin' new.");
    }

    /**
     * @return array{type: string, text: string, quote: string|null}
     */
    protected function logEntry(string $type, string $text, ?string $quote = null): array
    {
        return ['type' => $type, 'text' => $text, 'quote' => $quote];
    }

    /**
     * Loads (and caches) the configured data file.
     */
    protected function loadData(): array
    {
        if ($this->dataCache !== null) {
            return $this->dataCache;
        }

        $path = base_path('app/data/' . config('relics.treasure_maps.data_file'));
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new RuntimeException("Unable to read treasure map data at {$path}");
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !isset($decoded['names'], $decoded['tags'], $decoded['locations'], $decoded['traps'])) {
            throw new RuntimeException("Treasure map data at {$path} could not be parsed.");
        }

        return $this->dataCache = $decoded;
    }
}
