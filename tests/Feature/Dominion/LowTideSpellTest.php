<?php

namespace OpenDominion\Tests\Feature\Dominion;

use LogicException;
use OpenDominion\Helpers\SpellHelper;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\DominionSpell;
use OpenDominion\Models\Race;
use OpenDominion\Models\Round;
use OpenDominion\Models\Spell;
use OpenDominion\Services\Dominion\Actions\InvadeActionService;
use OpenDominion\Services\Dominion\Actions\SpellActionService;
use OpenDominion\Tests\AbstractBrowserKitTestCase;

class LowTideSpellTest extends AbstractBrowserKitTestCase
{
    protected Round $round;

    protected Dominion $dominion;

    protected Dominion $target;

    protected function setUp(): void
    {
        parent::setUp();

        $this->round = $this->createRound('last week');

        $this->dominion = $this->createDominionWithLegacyStats(
            $this->createAndImpersonateUser(),
            $this->round,
            Race::where('key', 'vampire')->firstOrFail()
        );
        $this->dominion->protection_ticks_remaining = 0;
        $this->dominion->land_swamp = 2850;

        $this->target = $this->createDominionWithLegacyStats(
            $this->createUser(),
            $this->round,
            Race::where('key', 'human')->firstOrFail()
        );
        $this->target->protection_ticks_remaining = 0;

        global $mockRandomChance;
        $mockRandomChance = false;
    }

    public function testLowTideIsAvailableToEveryRaceWithoutAWaterHome(): void
    {
        $spellHelper = app(SpellHelper::class);
        $races = Race::where('playable', true)->get();

        $this->assertNotEmpty($races->where('home_land_type', 'water'), 'Fixture assumption: some races have a water home');

        foreach ($races as $race) {
            $selfSpells = $spellHelper->getSpells($race, 'self')->all();

            if ($race->home_land_type === 'water') {
                $this->assertArrayNotHasKey('low_tide', $selfSpells, $race->key);
            } else {
                $this->assertArrayHasKey('low_tide', $selfSpells, $race->key);
            }
        }

        $this->assertFalse($spellHelper->isRacialSelfSpell($spellHelper->getSpellByKey('low_tide')));
    }

    public function testWaterHomeRacesCannotCastLowTide(): void
    {
        $merfolk = $this->createDominionWithRace('merfolk');

        $this->expectException(LogicException::class);

        app(SpellActionService::class)->castSpell($merfolk, 'low_tide');
    }

    public function testLowTideRezonesEightyPercentOfWaterGainedIntoTheHomeLandType(): void
    {
        $this->castSpell($this->dominion, 'low_tide');

        $result = $this->invade();

        $this->assertTrue($result['result']['success'], 'Fixture assumption: the invasion lands');

        $waterGained = $result['attacker']['landConquered']['water'] + $result['attacker']['landGenerated']['water'];
        $this->assertGreaterThan(0, $waterGained, 'Fixture assumption: water is conquered');

        $lowTideAcres = (int)round($waterGained * 0.8);

        $this->assertEquals($lowTideAcres, $result['attacker']['landLowTide']);
        $this->assertEquals($lowTideAcres, $this->queuedLand('swamp'));
        $this->assertEquals($waterGained - $lowTideAcres, $this->queuedLand('water'));
    }

    public function testLowTideLeavesOtherLandTypesAlone(): void
    {
        $this->castSpell($this->dominion, 'low_tide');

        $result = $this->invade();

        $plainGained = $result['attacker']['landConquered']['plain'] + $result['attacker']['landGenerated']['plain'];

        $this->assertGreaterThan(0, $plainGained, 'Fixture assumption: plains are conquered');
        $this->assertEquals($plainGained, $this->queuedLand('plain'));
    }

    public function testLowTideDoesNotChangeTheTotalLandGained(): void
    {
        $this->castSpell($this->dominion, 'low_tide');

        $result = $this->invade();

        $this->assertArrayHasKey('landLowTide', $result['attacker']);
        $this->assertEquals($result['attacker']['landGained'], $this->totalQueuedLand());
    }

    public function testRezonedLandGeneratesNoExtraAcresOnRepeatInvasions(): void
    {
        $this->castSpell($this->dominion, 'low_tide');
        $this->prepareInvasion();

        $invadeActionService = $this->app->build(InvadeActionService::class);
        $resultProperty = new \ReflectionProperty($invadeActionService, 'invasionResult');
        $resultProperty->setValue($invadeActionService, [
            'result' => ['success' => true, 'range' => 100],
            'attacker' => ['repeatInvasion' => true, 'landGained' => 0],
            'defender' => ['landSize' => $this->totalLand($this->target)],
        ]);

        (new \ReflectionMethod($invadeActionService, 'handleLandGrabs'))->invoke($invadeActionService, $this->dominion, $this->target);

        $result = $resultProperty->getValue($invadeActionService);
        $waterConquered = $result['attacker']['landConquered']['water'];

        $this->assertGreaterThan(0, $waterConquered, 'Fixture assumption: water is conquered');
        $this->assertEquals(array_sum($result['attacker']['landConquered']), $this->totalQueuedLand());
        $this->assertEquals((int)round($waterConquered * 0.8), $result['attacker']['landLowTide']);
        $this->assertEquals([], array_filter($result['attacker']['landGenerated']));
    }

    public function testInvadingWithoutLowTideRezonesNothing(): void
    {
        $result = $this->invade();

        $this->assertArrayNotHasKey('landLowTide', $result['attacker']);
        $this->assertEquals(0, $this->queuedLand('swamp'));
    }

    public function testLowTideDoesNothingForWaterHomeRaces(): void
    {
        $merfolk = $this->createDominionWithRace('merfolk');
        $this->castSpell($merfolk, 'low_tide');

        [$landGained, $events] = $this->rezoneLandGained($merfolk, ['water' => 100, 'plain' => 100]);

        $this->assertEquals(['water' => 100, 'plain' => 100], $landGained);
        $this->assertEquals([], $events);
    }

    public function testLowTideTakesPrecedenceOverVerdantBloomOnWater(): void
    {
        $sylvan = $this->createDominionWithRace('sylvan');
        $this->castSpell($sylvan, 'low_tide');
        $this->castSpell($sylvan, 'verdant_bloom');

        [$landGained, $events] = $this->rezoneLandGained($sylvan, ['water' => 100, 'plain' => 100, 'forest' => 50]);

        $this->assertEquals(['water' => 20, 'plain' => 65, 'forest' => 165], $landGained);
        $this->assertEquals(['landLowTide' => 80, 'landVerdantBloom' => 35], $events);
    }

    public function testVerdantBloomStillRezonesWaterWithoutLowTide(): void
    {
        $sylvan = $this->createDominionWithRace('sylvan');
        $this->castSpell($sylvan, 'verdant_bloom');

        [$landGained, $events] = $this->rezoneLandGained($sylvan, ['water' => 100, 'plain' => 100]);

        $this->assertEquals(['water' => 65, 'plain' => 65, 'forest' => 70], $landGained);
        $this->assertEquals(['landVerdantBloom' => 70], $events);
    }

    public function testLandAlreadyOfTheTargetTypeIsNotCountedAsRezoned(): void
    {
        $merfolk = $this->createDominionWithRace('merfolk');
        $this->castSpell($merfolk, 'erosion');

        [$landGained, $events] = $this->rezoneLandGained($merfolk, ['water' => 100, 'plain' => 100]);

        $this->assertEquals(['water' => 125, 'plain' => 75], $landGained);
        $this->assertEquals(['landErosion' => 25], $events);
    }

    public function testTheRezonedTotalIsRoundedOnceAcrossLandTypes(): void
    {
        $merfolk = $this->createDominionWithRace('merfolk');
        $this->castSpell($merfolk, 'erosion');

        $before = ['plain' => 3, 'mountain' => 3, 'swamp' => 3, 'cavern' => 3, 'forest' => 3, 'hill' => 3];

        [$landGained, $events] = $this->rezoneLandGained($merfolk, $before);

        $this->assertEquals(['landErosion' => 5], $events, '25% of 18 acres is 4.5, rounded once');
        $this->assertEquals(5, $landGained['water']);
        $this->assertEquals(array_sum($before), array_sum($landGained));

        foreach ($before as $landType => $acres) {
            $this->assertContains($acres - $landGained[$landType], [0, 1], $landType);
        }
    }

    /**
     * Runs the re-zoning step alone and returns the land after it and the re-zone events it recorded.
     *
     * @param array<string, int> $landGainedPerLandType
     * @return array{0: array<string, int>, 1: array<string, int>}
     */
    protected function rezoneLandGained(Dominion $dominion, array $landGainedPerLandType): array
    {
        $invadeActionService = $this->app->build(InvadeActionService::class);
        $resultProperty = new \ReflectionProperty($invadeActionService, 'invasionResult');
        $resultProperty->setValue($invadeActionService, ['attacker' => []]);

        $landGained = (new \ReflectionMethod($invadeActionService, 'rezoneLandGained'))
            ->invoke($invadeActionService, $dominion, $landGainedPerLandType);

        return [$landGained, $resultProperty->getValue($invadeActionService)['attacker']];
    }

    protected function createDominionWithRace(string $raceKey): Dominion
    {
        return $this->createDominionWithLegacyStats(
            $this->createUser(),
            $this->round,
            Race::where('key', $raceKey)->firstOrFail()
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function invade(): array
    {
        $this->prepareInvasion();

        $invadeActionService = $this->app->build(InvadeActionService::class);
        $invadeActionService->invade($this->dominion, $this->target, [4 => 14000], false);

        $resultProperty = new \ReflectionProperty($invadeActionService, 'invasionResult');

        return $resultProperty->getValue($invadeActionService);
    }

    /**
     * Arms the attacker and sizes the target at the attacker's land, half plains and half water.
     */
    protected function prepareInvasion(): void
    {
        $this->dominion->military_unit3 = 10000;
        $this->dominion->military_unit4 = 15000;

        $attackerLand = $this->totalLand($this->dominion);

        foreach (['plain', 'mountain', 'swamp', 'cavern', 'forest', 'hill', 'water'] as $type) {
            $this->target->{'land_' . $type} = 0;
        }
        $this->target->land_plain = (int)floor($attackerLand / 2);
        $this->target->land_water = (int)ceil($attackerLand / 2);
        $this->target->military_draftees = 0;
        $this->target->military_unit2 = 15000;
    }

    protected function totalLand(Dominion $dominion): int
    {
        return $dominion->land_plain + $dominion->land_mountain + $dominion->land_swamp + $dominion->land_cavern
            + $dominion->land_forest + $dominion->land_hill + $dominion->land_water;
    }

    protected function queuedLand(string $landType): int
    {
        return (int)$this->dominion->queues()
            ->where('source', 'invasion')
            ->where('resource', "land_{$landType}")
            ->sum('amount');
    }

    protected function totalQueuedLand(): int
    {
        return (int)$this->dominion->queues()
            ->where('source', 'invasion')
            ->where('resource', 'like', 'land_%')
            ->sum('amount');
    }

    protected function castSpell(Dominion $dominion, string $spellKey): void
    {
        DominionSpell::create([
            'dominion_id' => $dominion->id,
            'spell_id' => Spell::where('key', $spellKey)->firstOrFail()->id,
            'duration' => 12,
        ]);

        $dominion->load('spells');
    }
}
