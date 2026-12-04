<?php

namespace OpenDominion\Tests\Unit\Services\Dominion\Actions;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use OpenDominion\Exceptions\GameException;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\Relic;
use OpenDominion\Models\Round;
use OpenDominion\Services\Dominion\Actions\TreasureMapActionService;
use OpenDominion\Services\Dominion\TreasureMapService;
use OpenDominion\Tests\AbstractBrowserKitTestCase;

class TreasureMapActionServiceTest extends AbstractBrowserKitTestCase
{
    use DatabaseTransactions;

    protected const TREASURE = 0;
    protected const TRAP = 1;
    protected const DECOY = 2;

    protected Round $round;

    protected Dominion $dominion;

    protected TreasureMapActionService $treasureMapActionService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->round = $this->createRound('-5 days midnight');
        $this->dominion = $this->createDominionWithLegacyStats($this->createUser(), $this->round);
        $this->treasureMapActionService = app(TreasureMapActionService::class);
    }

    protected function createMap(array $overrides = [], int $days = 3): Relic
    {
        return Relic::factory()->ownedBy($this->dominion)->treasureMap([
            'status' => Relic::MAP_STATUS_UNSTARTED,
            'days' => $days,
            'sites' => [
                ['location' => 'smugglers_cave', 'role' => TreasureMapService::ROLE_TREASURE],
                ['location' => 'hanging_tree', 'role' => TreasureMapService::ROLE_TRAP],
                ['location' => 'bone_pit', 'role' => TreasureMapService::ROLE_DECOY],
                ['location' => 'sunken_galleon', 'role' => TreasureMapService::ROLE_DECOY],
                ['location' => 'lookout_cliff', 'role' => TreasureMapService::ROLE_DECOY],
            ],
            'digs' => [],
            'rewards' => [],
        ])->create(array_merge(['rarity' => 'rare'], $overrides));
    }

    public function testDecoyDigRevealsAClueAndStartsTheExpedition(): void
    {
        $map = $this->createMap(['is_listed' => true]);

        $result = $this->treasureMapActionService->dig($this->dominion, $map, static::DECOY);

        $map->refresh();
        $this->assertEquals(TreasureMapService::RESULT_EMPTY, $result['result']);
        $this->assertEquals(2, $result['days']);
        $this->assertEquals(Relic::MAP_STATUS_ACTIVE, $map->mapStatus());
        $this->assertEquals('clue', $result['log'][0]['type']);
        $this->assertNotEmpty($result['log'][0]['quote']);
        $this->assertTrue($map->is_bound);
        $this->assertFalse($map->is_listed);
        $this->assertTrue($map->isHeld());
        $this->assertEquals(TreasureMapService::ROLE_DECOY, $result['sites'][static::DECOY]['role']);
    }

    public function testRolesStayHiddenUntilDugOrFinished(): void
    {
        $map = $this->createMap();

        $result = $this->treasureMapActionService->dig($this->dominion, $map, static::DECOY);

        $this->assertNull($result['sites'][static::TREASURE]['role']);
        $this->assertNull($result['sites'][static::TRAP]['role']);
    }

    public function testTrapCostsSuppliesWithoutAClue(): void
    {
        $map = $this->createMap();

        $result = $this->treasureMapActionService->dig($this->dominion, $map, static::TRAP);

        $this->assertEquals(TreasureMapService::RESULT_TRAP, $result['result']);
        $this->assertEquals(3 - config('relics.treasure_maps.trap_cost'), $result['days']);
        $this->assertEquals('trap', $result['log'][0]['type']);
    }

    public function testFirstDigWinGrantsTwoRelicsOneTierUp(): void
    {
        $map = $this->createMap();

        $result = $this->treasureMapActionService->dig($this->dominion, $map, static::TREASURE);

        $map->refresh();
        $this->assertEquals(Relic::MAP_STATUS_WON, $result['status']);
        $this->assertFalse($map->isHeld());
        $this->assertCount(2, $result['rewards']);

        $rewards = Relic::query()->whereIn('id', $map->map_state['rewards'])->get();
        $this->assertCount(2, $rewards);
        $this->assertEquals(['epic', 'epic'], $rewards->pluck('rarity')->all());
        $this->assertTrue($rewards->every(fn (Relic $relic) => $relic->dominion_id === $this->dominion->id && $relic->source === Relic::SOURCE_TREASURE_MAP && !$relic->isTreasureMap()));
    }

    public function testLaterWinGrantsOneUpgradedAndOneSameTier(): void
    {
        $map = $this->createMap();

        $this->treasureMapActionService->dig($this->dominion, $map, static::DECOY);
        $this->treasureMapActionService->dig($this->dominion, $map, static::TREASURE);

        $rarities = Relic::query()->whereIn('id', $map->refresh()->map_state['rewards'])->orderBy('id')->pluck('rarity')->all();
        $this->assertEquals(['epic', 'rare'], $rarities);
    }

    public function testRewardsArriveInAFullInventory(): void
    {
        $map = $this->createMap();
        Relic::factory()->ownedBy($this->dominion)->count(config('relics.inventory_cap') - 1)->create();

        $result = $this->treasureMapActionService->dig($this->dominion, $map, static::TREASURE);

        $this->assertCount(2, $result['rewards']);
        $this->assertEquals(config('relics.inventory_cap') + 1, $this->dominion->relics()->held()->count());
    }

    public function testRunningOutOfSuppliesLosesTheMap(): void
    {
        $map = $this->createMap([], 1);

        $result = $this->treasureMapActionService->dig($this->dominion, $map, static::DECOY);

        $map->refresh();
        $this->assertEquals(Relic::MAP_STATUS_LOST, $result['status']);
        $this->assertFalse($map->isHeld());
        $this->assertEmpty($result['rewards']);
        $this->assertEquals('lost', last($result['log'])['type']);
        $this->assertEquals(TreasureMapService::ROLE_TREASURE, $result['sites'][static::TREASURE]['role']);
        $this->assertEquals(1, $this->dominion->relics()->count());
    }

    public function testCannotDigTheSameSiteTwice(): void
    {
        $map = $this->createMap();
        $this->treasureMapActionService->dig($this->dominion, $map, static::DECOY);

        $this->expectException(GameException::class);

        $this->treasureMapActionService->dig($this->dominion, $map, static::DECOY);
    }

    public function testCannotDigAFinishedMap(): void
    {
        $map = $this->createMap();
        $this->treasureMapActionService->dig($this->dominion, $map, static::TREASURE);

        $this->expectException(GameException::class);

        $this->treasureMapActionService->dig($this->dominion, $map, static::DECOY);
    }

    public function testCannotDigSomeoneElsesMap(): void
    {
        $other = $this->createDominionWithLegacyStats($this->createUser(), $this->round);
        $map = Relic::factory()->ownedBy($other)->treasureMap()->create();

        $this->expectException(GameException::class);

        $this->treasureMapActionService->dig($this->dominion, $map, static::DECOY);
    }

    public function testCannotDigAnOrdinaryRelic(): void
    {
        $relic = Relic::factory()->ownedBy($this->dominion)->create();

        $this->expectException(GameException::class);

        $this->treasureMapActionService->dig($this->dominion, $relic, 0);
    }

    public function testCannotDigOutsideTheMap(): void
    {
        $map = $this->createMap();

        $this->expectException(GameException::class);

        $this->treasureMapActionService->dig($this->dominion, $map, 9);
    }
}
