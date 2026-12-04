<?php

namespace OpenDominion\Tests\Unit\Services\Dominion;

use OpenDominion\Helpers\TreasureMapHelper;
use OpenDominion\Models\Relic;
use OpenDominion\Services\Dominion\TreasureMapService;
use OpenDominion\Tests\AbstractBrowserKitTestCase;

class TreasureMapServiceTest extends AbstractBrowserKitTestCase
{
    protected TreasureMapService $treasureMapService;

    protected TreasureMapHelper $treasureMapHelper;

    protected function setUp(): void
    {
        parent::setUp();

        $this->treasureMapService = app(TreasureMapService::class);
        $this->treasureMapHelper = app(TreasureMapHelper::class);
    }

    /**
     * A fixed map: Smuggler's Cave holds the treasure (cave, dark, water, rocks), the Hanging
     * Tree is the trap, and three decoys share the treasure's tags.
     */
    protected function fixedState(): array
    {
        return [
            'status' => Relic::MAP_STATUS_UNSTARTED,
            'days' => 3,
            'sites' => [
                ['location' => 'smugglers_cave', 'role' => TreasureMapService::ROLE_TREASURE],
                ['location' => 'hanging_tree', 'role' => TreasureMapService::ROLE_TRAP],
                ['location' => 'bone_pit', 'role' => TreasureMapService::ROLE_DECOY],
                ['location' => 'sunken_galleon', 'role' => TreasureMapService::ROLE_DECOY],
                ['location' => 'lookout_cliff', 'role' => TreasureMapService::ROLE_DECOY],
            ],
            'digs' => [],
            'rewards' => [],
        ];
    }

    public function testGeneratedMapsMeetEveryConstraint(): void
    {
        $config = config('relics.treasure_maps');

        for ($i = 0; $i < 200; $i++) {
            $state = $this->treasureMapService->generateMapState();

            $this->assertEquals(Relic::MAP_STATUS_UNSTARTED, $state['status']);
            $this->assertEquals($config['supplies'], $state['days']);
            $this->assertCount($config['sites'], $state['sites']);
            $this->assertCount($config['sites'], array_unique(array_column($state['sites'], 'location')));

            $byRole = collect($state['sites'])->groupBy('role');
            $this->assertCount(1, $byRole[TreasureMapService::ROLE_TREASURE]);
            $this->assertCount(1, $byRole[TreasureMapService::ROLE_TRAP]);

            $treasureTags = $this->treasureMapHelper->getLocation($byRole[TreasureMapService::ROLE_TREASURE][0]['location'])['tags'];
            $trapTags = $this->treasureMapHelper->getLocation($byRole[TreasureMapService::ROLE_TRAP][0]['location'])['tags'];
            $decoyTags = $byRole[TreasureMapService::ROLE_DECOY]
                ->map(fn ($site) => $this->treasureMapHelper->getLocation($site['location'])['tags']);

            $this->assertGreaterThanOrEqual($config['min_treasure_tags'], count($treasureTags));
            $this->assertEmpty(array_intersect($treasureTags, $trapTags));
            foreach ($treasureTags as $tag) {
                $this->assertGreaterThanOrEqual($config['min_others_per_tag'], $decoyTags->filter(fn ($tags) => in_array($tag, $tags, true))->count());
            }
            $this->assertTrue($decoyTags->contains(fn ($tags) => count(array_intersect($tags, $trapTags)) > 0));
        }
    }

    public function testDecoyDigRevealsAnUnrevealedTreasureTagAndSpendsADay(): void
    {
        $state = $this->fixedState();
        $treasureTags = $this->treasureMapHelper->getLocation('smugglers_cave')['tags'];

        $first = $this->treasureMapService->applyDig($state, 2);
        $second = $this->treasureMapService->applyDig($first['state'], 3);

        $this->assertEquals(TreasureMapService::RESULT_EMPTY, $first['dig']['result']);
        $this->assertEquals(Relic::MAP_STATUS_ACTIVE, $second['state']['status']);
        $this->assertEquals(1, $second['state']['days']);
        $this->assertContains($first['dig']['tag'], $treasureTags);
        $this->assertContains($second['dig']['tag'], $treasureTags);
        $this->assertNotEquals($first['dig']['tag'], $second['dig']['tag']);
        $this->assertNotEmpty($this->treasureMapHelper->getClue($first['dig']['tag'], $first['dig']['hint']));
    }

    public function testDecoyDigGivesNoClueOnceEveryTagIsRevealed(): void
    {
        $state = $this->fixedState();
        $state['days'] = 10;
        foreach ($this->treasureMapHelper->getLocation('smugglers_cave')['tags'] as $tag) {
            $state['digs'][] = ['site' => 99, 'result' => TreasureMapService::RESULT_EMPTY, 'tag' => $tag, 'hint' => 0];
        }

        $resolved = $this->treasureMapService->applyDig($state, 2);

        $this->assertNull($resolved['dig']['tag']);
    }

    public function testTrapSpendsTrapCostAndGivesNoClue(): void
    {
        config(['relics.treasure_maps.trap_cost' => 2]);

        $resolved = $this->treasureMapService->applyDig($this->fixedState(), 1);

        $this->assertEquals(TreasureMapService::RESULT_TRAP, $resolved['dig']['result']);
        $this->assertArrayNotHasKey('tag', $resolved['dig']);
        $this->assertEquals(1, $resolved['state']['days']);
        $this->assertNotEmpty($this->treasureMapHelper->getTrapMessage($resolved['dig']['trap']));
    }

    public function testFindingTheTreasureWins(): void
    {
        $resolved = $this->treasureMapService->applyDig($this->fixedState(), 0);

        $this->assertEquals(TreasureMapService::RESULT_TREASURE, $resolved['dig']['result']);
        $this->assertEquals(Relic::MAP_STATUS_WON, $resolved['state']['status']);
    }

    public function testRunningOutOfSuppliesLoses(): void
    {
        $state = $this->fixedState();
        $state['days'] = 1;

        $resolved = $this->treasureMapService->applyDig($state, 2);

        $this->assertEquals(0, $resolved['state']['days']);
        $this->assertEquals(Relic::MAP_STATUS_LOST, $resolved['state']['status']);
    }

    public function testSmartHintPicksTheTagThatRulesOutTheMostSites(): void
    {
        config(['relics.treasure_maps.hint_mode' => 'smart']);
        $state = $this->fixedState();
        $state['sites'] = [
            ['location' => 'smugglers_cave', 'role' => TreasureMapService::ROLE_TREASURE],
            ['location' => 'bone_pit', 'role' => TreasureMapService::ROLE_DECOY],
            ['location' => 'smoking_crater', 'role' => TreasureMapService::ROLE_TRAP],
            ['location' => 'mangrove_bog', 'role' => TreasureMapService::ROLE_DECOY],
            ['location' => 'skull_rock', 'role' => TreasureMapService::ROLE_DECOY],
        ];

        // Treasure tags: cave, dark, water, rocks. Of the four other sites, "cave" and "water"
        // each rule out three, "rocks" two and "dark" only one.
        for ($i = 0; $i < 20; $i++) {
            $this->assertContains($this->treasureMapService->chooseHintTag($state), ['cave', 'water']);
        }
    }

    public function testRewardRaritiesDependOnTheFirstDig(): void
    {
        $map = new Relic(['rarity' => 'rare']);

        $map->map_state = ['digs' => [['site' => 0, 'result' => TreasureMapService::RESULT_TREASURE]]];
        $this->assertEquals(['epic', 'epic'], $this->treasureMapService->getRewardRarities($map));

        $map->map_state = ['digs' => [['site' => 2, 'result' => 'empty'], ['site' => 0, 'result' => 'treasure']]];
        $this->assertEquals(['epic', 'rare'], $this->treasureMapService->getRewardRarities($map));
    }

    public function testRewardRaritiesCapAtLegendary(): void
    {
        $map = new Relic(['rarity' => 'legendary']);
        $map->map_state = ['digs' => [['site' => 2, 'result' => 'empty'], ['site' => 0, 'result' => 'treasure']]];

        $this->assertEquals(['legendary', 'legendary'], $this->treasureMapService->getRewardRarities($map));
    }

    public function testEveryLocationTagHasClues(): void
    {
        foreach ($this->treasureMapHelper->getLocations() as $location) {
            foreach ($location['tags'] as $tag) {
                $this->assertGreaterThan(0, $this->treasureMapHelper->getClueCount($tag), "{$location['key']} {$tag}");
            }
        }
    }
}
