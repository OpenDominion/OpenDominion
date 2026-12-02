<?php

namespace OpenDominion\Tests\Unit\Helpers;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use InvalidArgumentException;
use OpenDominion\Helpers\AIHelper;
use OpenDominion\Models\Race;
use OpenDominion\Tests\AbstractBrowserKitTestCase;

class AIHelperTest extends AbstractBrowserKitTestCase
{
    use DatabaseTransactions;

    /** @var AIHelper */
    protected $aiHelper;

    protected function setUp(): void
    {
        parent::setUp();

        $this->aiHelper = $this->app->make(AIHelper::class);
    }

    protected function tearDown(): void
    {
        global $mockRandomChance;
        $mockRandomChance = null;

        parent::tearDown();
    }

    public function testAttackerUnitPairs(): void
    {
        $orc = Race::where('name', 'Orc')->firstOrFail();

        $this->assertEquals('unit4', $this->aiHelper->getAttackerOffensiveUnit($orc, 'unit2'));
        $this->assertEquals('unit1', $this->aiHelper->getAttackerOffensiveUnit($orc, 'unit3'));
        $this->assertEquals([1, 4], $this->aiHelper->getAttackerOffensiveSlots($orc));
    }

    public function testAttackerOffensiveUnitRejectsUnpairedUnit(): void
    {
        $orc = Race::where('name', 'Orc')->firstOrFail();

        $this->expectException(InvalidArgumentException::class);

        $this->aiHelper->getAttackerOffensiveUnit($orc, 'unit1');
    }

    public function testOrcAttackerConfig(): void
    {
        $orc = Race::where('name', 'Orc')->firstOrFail();

        $config = $this->aiHelper->generateAttackerConfig($orc);

        $this->assertEquals(AIHelper::STRATEGY_ATTACKER, $config['strategy']);
        $this->assertEquals('unit3', $config['military'][0]['unit']);
        $this->assertEquals('unit1', $config['offense']);
        $this->assertEquals(['prestige' => 600, 'military' => 'unit3', 'offense' => ['unit4' => 0.5, 'unit1' => 0.5]], $config['unit_swap']);
        $this->assertArrayNotHasKey('late_round', $config);
        $this->assertArrayNotHasKey('min_range', $config);
        $this->assertEquals(['bloodrage'], $config['attack_spells']);
        $this->assertNotContains('bloodrage', $config['spells']);

        $build = collect($config['build'])->keyBy('building');
        $this->assertEquals(0.18, $build['smithy']['amount']);
        $this->assertEquals('water', $build['dock']['land_type']);
        $this->assertGreaterThanOrEqual(30, $build['dock']['amount']);
        $this->assertLessThanOrEqual(50, $build['dock']['amount']);
        $this->assertFalse($build->has('home'));
        $this->assertEquals(['land_type' => 'hill', 'building' => 'barracks', 'amount' => -1], $build['barracks']);
        $this->assertEquals(0.08, $build['farm']['amount']);
        $this->assertEquals(0.12, $build['lumberyard']['amount']);
        $this->assertEquals(0.05, $build['tower']['amount']);
        $this->assertFalse($build->has('ore_mine'));
    }

    public function testOrcLateRoundTrainsOnlyElitesAndRetrainsGuards(): void
    {
        $orc = Race::where('name', 'Orc')->firstOrFail();
        $vampire = Race::where('name', 'Vampire')->firstOrFail();

        $lateRound = $this->aiHelper->getAttackerLateRound($orc);

        $this->assertEquals(25, $lateRound['day']);
        $this->assertEquals(75, $lateRound['military_percentage']);
        $this->assertEquals('unit3', $lateRound['military']);
        $this->assertEquals(['unit4' => 1.0], $this->aiHelper->getOffenseMix($lateRound['offense']));
        $this->assertEquals(['unit2' => 'unit3'], $lateRound['retrain']);
        $this->assertNull($this->aiHelper->getAttackerLateRound($vampire));
    }

    public function testOffenseMixIsNormalizedAndKeepsOrder(): void
    {
        $this->assertEquals(['unit1' => 1.0], $this->aiHelper->getOffenseMix('unit1'));
        $this->assertSame(['unit4' => 0.75, 'unit1' => 0.25], $this->aiHelper->getOffenseMix(['unit4' => 3, 'unit1' => 1]));
    }

    public function testVampireAttackerConfig(): void
    {
        $vampire = Race::where('name', 'Vampire')->firstOrFail();

        $config = $this->aiHelper->generateAttackerConfig($vampire);

        $this->assertEquals(AIHelper::STRATEGY_ATTACKER, $config['strategy']);
        $this->assertEquals('unit2', $config['military'][0]['unit']);
        $this->assertEquals('unit4', $config['offense']);
        $this->assertArrayNotHasKey('unit_swap', $config);
        $this->assertEquals(['feast_of_blood'], $config['attack_spells']);
        $this->assertNotContains('feast_of_blood', $config['spells']);

        $build = collect($config['build'])->keyBy('building');
        $this->assertEquals(['land_type' => 'swamp', 'building' => 'home', 'amount' => -1], $build['home']);
        $this->assertFalse($build->has('barracks'));
        $this->assertFalse($build->has('ore_mine'));
        $this->assertFalse($build->has('dock'));
        $this->assertEquals(0.05, $build['tower']['amount']);
        $this->assertEquals(0.035, $build['lumberyard']['amount']);
        $this->assertEquals(0.18, $build['smithy']['amount']);
    }

    public function testPirateAttackerConfig(): void
    {
        $pirate = Race::where('name', 'Pirate')->firstOrFail();

        $config = $this->aiHelper->generateAttackerConfig($pirate);

        $this->assertEquals(AIHelper::STRATEGY_ATTACKER, $config['strategy']);
        $this->assertEquals('unit3', $config['military'][0]['unit']);
        $this->assertEquals(['unit4', 'unit1'], array_keys($this->aiHelper->getOffenseMix($config['offense'])));
        $this->assertEquals([], $config['attack_spells']);
        $this->assertEquals(0, $this->aiHelper->getAttackerStartingSpecRatio($pirate));
        $this->assertTrue($this->aiHelper->attackerNeedsBoats($pirate));
        $this->assertBarrenWaterBuild($config['build']);
        $this->assertFalse(collect($config['build'])->contains('building', 'barracks'));
        $this->assertTrue(collect($config['build'])->contains('building', 'ore_mine'));
    }

    public function testPirateExplorerConfig(): void
    {
        $pirate = Race::where('name', 'Pirate')->firstOrFail();

        $config = $this->aiHelper->generateConfig($pirate);

        $this->assertArrayNotHasKey('strategy', $config);
        $this->assertBarrenWaterBuild($config['build']);
    }

    public function testOnlyRacesHousedOnBarrenWaterUseIt(): void
    {
        $this->assertTrue($this->aiHelper->usesBarrenWater(Race::where('name', 'Pirate')->firstOrFail()));
        $this->assertFalse($this->aiHelper->usesBarrenWater(Race::where('name', 'Orc')->firstOrFail()));
        $this->assertFalse($this->aiHelper->usesBarrenWater(Race::where('name', 'Merfolk')->firstOrFail()));
    }

    /**
     * Races housed on barren water run docks instead of farms and homes, keep water barren up to its share,
     * and send leftover land to shipyards, falling back to docks.
     *
     * @param array<int, array{land_type: string, building: string, amount: float|int}> $build
     */
    protected function assertBarrenWaterBuild(array $build): void
    {
        $buildings = collect($build)->pluck('building');
        $this->assertNotContains('farm', $buildings);
        $this->assertNotContains('home', $buildings);

        $docks = collect($build)->first(fn (array $command) => $command['building'] === 'dock' && $command['amount'] > 0);
        $this->assertGreaterThanOrEqual(AIHelper::BARREN_WATER_DOCK_PERCENTAGE_MIN / 100, $docks['amount']);
        $this->assertLessThanOrEqual(AIHelper::BARREN_WATER_DOCK_PERCENTAGE_MAX / 100, $docks['amount']);

        $barren = collect($build)->firstWhere('building', AIHelper::BARREN);
        $this->assertEquals(['land_type' => 'water', 'building' => AIHelper::BARREN, 'amount' => AIHelper::BARREN_WATER_PERCENTAGE], $barren);
        $this->assertLessThan($buildings->search(AIHelper::BARREN), $buildings->search('dock'));

        $this->assertEquals([
            ['land_type' => 'water', 'building' => 'shipyard', 'amount' => -1],
            ['land_type' => 'water', 'building' => 'dock', 'amount' => -1],
        ], array_slice($build, -2));
    }

    public function testAttackerStartingSettings(): void
    {
        $orc = Race::where('name', 'Orc')->firstOrFail();
        $spirit = Race::where('name', 'Spirit')->firstOrFail();
        $vampire = Race::where('name', 'Vampire')->firstOrFail();

        $this->assertEquals('unit1', $this->aiHelper->getAttackerStartingOffenseUnit($orc));
        $this->assertEquals('unit4', $this->aiHelper->getAttackerStartingOffenseUnit($vampire));
        $this->assertEquals(0, $this->aiHelper->getAttackerStartingSpecRatio($orc));
        $this->assertEquals(0, $this->aiHelper->getAttackerStartingSpecRatio($vampire));
        $this->assertNull($this->aiHelper->getAttackerStartingSpecRatio($spirit));
        $this->assertEquals(0.12, $this->aiHelper->getAttackerLumberyardPercentage($orc));
        $this->assertNull($this->aiHelper->getAttackerLumberyardPercentage($vampire));
    }

    public function testSpiritAttackerConfig(): void
    {
        global $mockRandomChance;
        $spirit = Race::where('name', 'Spirit')->firstOrFail();

        $mockRandomChance = true;
        $config = $this->aiHelper->generateAttackerConfig($spirit);
        $this->assertEquals('unit2', $config['military'][0]['unit']);
        $this->assertEquals('unit4', $config['offense']);

        $mockRandomChance = false;
        $config = $this->aiHelper->generateAttackerConfig($spirit);
        $this->assertEquals('unit3', $config['military'][0]['unit']);
        $this->assertEquals('unit1', $config['offense']);

        $this->assertArrayNotHasKey('unit_swap', $config);
        $this->assertEquals(['unholy_ghost'], $config['attack_spells']);
        $this->assertNotContains('unholy_ghost', $config['spells']);

        $build = collect($config['build'])->keyBy('building');
        $this->assertFalse($build->has('dock'));
        $this->assertEquals(0.09, $build['tower']['amount']);
        $this->assertEquals(0.18, $build['smithy']['amount']);
        $this->assertEquals(0.035, $build['lumberyard']['amount']);
        $this->assertEquals('hill', $build['barracks']['land_type']);
    }

    public function testAttackerConfigRejectsUnsupportedRace(): void
    {
        $human = Race::where('name', 'Human')->firstOrFail();

        $this->assertFalse($this->aiHelper->isAttackerRace($human));
        $this->expectException(InvalidArgumentException::class);

        $this->aiHelper->generateAttackerConfig($human);
    }

    public function testExplorerConfigHasNoStrategy(): void
    {
        $human = Race::where('name', 'Human')->firstOrFail();

        $config = $this->aiHelper->generateConfig($human);

        $this->assertArrayNotHasKey('strategy', $config);
        $this->assertArrayNotHasKey('offense', $config);
    }

    public function testDefenseForNonPlayerAtEarlierTime(): void
    {
        $round = $this->createRound('-7 days');

        $current = $this->aiHelper->getDefenseForNonPlayer($round, 1000);

        $this->assertEquals($current, $this->aiHelper->getDefenseForNonPlayer($round, 1000, now()));
        $this->assertLessThan($current, $this->aiHelper->getDefenseForNonPlayer($round, 1000, now()->subHours(12)));
    }

    public function testAttackerIncomingOffense(): void
    {
        $incoming = $this->aiHelper->getAttackerIncomingOffense();

        $this->assertGreaterThanOrEqual(300, array_sum($incoming));
        $this->assertLessThanOrEqual(350, array_sum($incoming));
        $this->assertGreaterThanOrEqual(2, count($incoming));
        foreach (array_keys($incoming) as $hours) {
            $this->assertGreaterThanOrEqual(4, $hours);
            $this->assertLessThanOrEqual(9, $hours);
        }
    }
}
