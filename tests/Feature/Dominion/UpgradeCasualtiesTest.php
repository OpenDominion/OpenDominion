<?php

namespace OpenDominion\Tests\Feature\Dominion;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\Race;
use OpenDominion\Models\Round;
use OpenDominion\Services\Dominion\Actions\InvadeActionService;
use OpenDominion\Tests\AbstractBrowserKitTestCase;

class UpgradeCasualtiesTest extends AbstractBrowserKitTestCase
{
    use DatabaseTransactions;

    /** @var Round */
    protected $round;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createAndImpersonateUser();
        $this->round = $this->createRound('last week');

        global $mockRandomChance;
        $mockRandomChance = false;
    }

    public function testZombieCasualtiesReturnAsAbominationsInRange(): void
    {
        $result = $this->invade(1.0, 12000);

        $this->assertTrue($result['result']['success'], 'Fixture assumption: the invasion lands');
        $this->assertGreaterThanOrEqual(75, $result['result']['range'], 'Fixture assumption: the target is in range');

        $zombiesLost = $result['attacker']['unitsLost'][1];
        $this->assertGreaterThan(0, $zombiesLost, 'Fixture assumption: zombies died');

        $this->assertGreaterThan(0, $result['attacker']['conversion'][4]);
        $this->assertEquals((int)floor($zombiesLost * 0.25), $result['attacker']['conversion'][4]);
    }

    public function testZombieCasualtiesDoNotConvertWhenBottomFeeding(): void
    {
        $result = $this->invade(0.6, 7000);

        $this->assertTrue($result['result']['success'], 'Fixture assumption: the invasion lands');
        $this->assertLessThan(75, $result['result']['range'], 'Fixture assumption: this is a bottom feed');
        $this->assertGreaterThan(0, $result['attacker']['unitsLost'][1], 'Fixture assumption: zombies died');

        $this->assertEquals(0, $result['attacker']['conversion'][4] ?? 0);
    }

    public function testZombieCasualtiesDoNotConvertOnFailedInvasion(): void
    {
        $result = $this->invade(1.0, 24000);

        $this->assertFalse($result['result']['success'], 'Fixture assumption: the invasion bounces');
        $this->assertGreaterThan(0, $result['attacker']['unitsLost'][1], 'Fixture assumption: zombies died');

        $this->assertEquals(0, $result['attacker']['conversion'][4] ?? 0);
    }

    /**
     * Sends 20,000 Zombies at a human target of the given relative size,
     * defended by the given number of Archers, and returns the invasion result.
     */
    protected function invade(float $targetSizeRatio, int $targetArchers): array
    {
        $attacker = $this->createDominionWithLegacyStats($this->createUser(), $this->round, Race::where('key', 'undead-rework')->firstOrFail());
        $attacker->protection_ticks_remaining = 0;
        $attacker->military_unit1 = 20000;
        $attacker->military_unit3 = 12000;
        $attacker->resource_boats = 10000;

        $target = $this->createDominionWithLegacyStats($this->createUser(), $this->round, Race::where('key', 'human')->firstOrFail());
        $target->protection_ticks_remaining = 0;
        foreach (['plain', 'mountain', 'swamp', 'cavern', 'forest', 'hill', 'water'] as $type) {
            $target->{'land_' . $type} = 0;
        }
        $target->land_plain = (int)round($this->totalLand($attacker) * $targetSizeRatio);
        $target->military_draftees = 0;
        $target->military_unit2 = $targetArchers;

        $invadeActionService = $this->app->build(InvadeActionService::class);
        $invadeActionService->invade($attacker, $target, [1 => 20000], false);

        $resultProperty = new \ReflectionProperty($invadeActionService, 'invasionResult');

        return $resultProperty->getValue($invadeActionService);
    }

    protected function totalLand(Dominion $dominion): int
    {
        return $dominion->land_plain
            + $dominion->land_mountain
            + $dominion->land_swamp
            + $dominion->land_cavern
            + $dominion->land_forest
            + $dominion->land_hill
            + $dominion->land_water;
    }
}
