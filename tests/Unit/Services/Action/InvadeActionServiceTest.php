<?php

namespace OpenDominion\Tests\Unit\Services\Action;

use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use OpenDominion\Calculators\Dominion\MilitaryCalculator;
use OpenDominion\Calculators\Dominion\PopulationCalculator;
use OpenDominion\Exceptions\GameException;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\Hero;
use OpenDominion\Models\HeroHeroUpgrade;
use OpenDominion\Models\HeroUpgrade;
use OpenDominion\Models\Race;
use OpenDominion\Models\Round;
use OpenDominion\Services\Dominion\Actions\InvadeActionService;
use OpenDominion\Services\RoundPerkService;
use OpenDominion\Tests\AbstractBrowserKitTestCase;

class InvadeActionServiceTest extends AbstractBrowserKitTestCase
{
    use DatabaseTransactions;

    /** @var InvadeActionService */
    protected $invadeActionService;

    /** @var Round */
    protected $round;

    /** @var Dominion */
    protected $dominion;

    /** @var Dominion */
    protected $target;

    protected function setUp(): void
    {
        parent::setUp();

        $user = $this->createAndImpersonateUser();
        $this->round = $this->createRound('last week');

        $this->dominion = $this->createDominionWithLegacyStats($user, $this->round, Race::where('name', 'Merfolk')->firstOrFail());
        $this->dominion->protection_ticks_remaining = 0;
        $this->dominion->land_plain = 2850;

        $targetUser = $this->createUser();
        $this->target = $this->createDominionWithLegacyStats($targetUser, $this->round, Race::where('name', 'Lycanthrope')->firstOrFail());
        $this->target->protection_ticks_remaining = 0;
        $this->target->land_plain = 2850;

        $this->invadeActionService = $this->app->make(InvadeActionService::class);

        global $mockRandomChance;
        $mockRandomChance = false;
    }

    public function testInvadeSucceeds()
    {
        // Arrange
        $this->dominion->military_unit3 = 7500;
        $this->dominion->military_unit4 = 11250; // 45k raw OP
        $this->target->military_draftees = 0;
        $this->target->military_unit2 = 15000; // 45k raw DP
        $this->target->building_guard_tower = 30; // 1.6% DP mods (+5% racial)

        // Act
        $units = [
            4 => 10903 // 43612 raw OP +10% OP mods (prestige + racial)
        ];
        $this->invadeActionService->invade($this->dominion, $this->target, $units, false);

        // Get results
        $resultProperty = new \ReflectionProperty($this->invadeActionService, 'invasionResult');
        $resultProperty->setAccessible(true);
        $invasionResult = $resultProperty->getValue($this->invadeActionService);

        // Assert
        $this->assertEquals(true, $invasionResult['result']['success']);
        $this->assertEquals(927, $invasionResult['attacker']['unitsLost'][4]);
        $this->assertEquals(-13, $invasionResult['defender']['prestigeChange']);
        $this->assertEquals(347, $this->dominion->military_unit4);
        $this->assertEquals(14460, $this->target->military_unit2);
        $this->assertEquals(2677, $this->target->land_plain);
    }

    public function testResearchPointGainsIncludeTechProductionRoundPerk()
    {
        // Arrange
        app(RoundPerkService::class)->create($this->round, ['key' => 'tech_production', 'value' => '50']);
        $this->dominion->round->load('perks');

        $this->dominion->military_unit3 = 7500;
        $this->dominion->military_unit4 = 11250;
        $this->target->military_draftees = 0;
        $this->target->military_unit2 = 15000;
        $this->target->building_guard_tower = 30;

        // Act
        $this->invadeActionService->invade($this->dominion, $this->target, [4 => 10903], false);

        // Get results
        $resultProperty = new \ReflectionProperty($this->invadeActionService, 'invasionResult');
        $resultProperty->setAccessible(true);
        $invasionResult = $resultProperty->getValue($this->invadeActionService);

        // Assert
        $this->assertEquals(true, $invasionResult['result']['success']);
        $this->assertEquals(182, $invasionResult['defender']['landLost']);
        $this->assertEquals(round(5 * 182 * 1.5), $invasionResult['attacker']['researchPoints']);
    }

    public function testInvadeFails()
    {
        // Arrange
        $this->dominion->military_unit3 = 7500;
        $this->dominion->military_unit4 = 11250; // 45k raw OP
        $this->target->military_draftees = 0;
        $this->target->military_unit2 = 15000; // 45k raw DP
        $this->target->building_guard_tower = 30; // 1.6% DP mods (+5% racial)

        // Act
        $units = [
            4 => 10902 // 43608 raw OP +10% OP mods (prestige + racial)
        ];
        $this->invadeActionService->invade($this->dominion, $this->target, $units, false);

        // Get results
        $resultProperty = new \ReflectionProperty($this->invadeActionService, 'invasionResult');
        $resultProperty->setAccessible(true);
        $invasionResult = $resultProperty->getValue($this->invadeActionService);

        // Assert
        $this->assertEquals(false, $invasionResult['result']['success']);
        $this->assertEquals(927, $invasionResult['attacker']['unitsLost'][4]);
        $this->assertEquals(false, isset($invasionResult['defender']['prestigeChange']));
        $this->assertEquals(348, $this->dominion->military_unit4);
        $this->assertEquals(14461, $this->target->military_unit2);
        $this->assertEquals(2850, $this->target->land_plain);
    }

    public function testFasterReturn()
    {
        // Arrange
        $goblin = Race::where('name', 'Goblin')->firstOrFail();
        $this->dominion->race_id = $goblin->id;
        $this->dominion->military_unit2 = 10000;
        $this->dominion->military_unit4 = 5000;
        $this->dominion->resource_boats = 300;

        // Act
        $units = [
            4 => 5000
        ];
        $this->invadeActionService->invade($this->dominion, $this->target, $units, false);
        $returningUnits = $this->dominion->queues()->where('resource', 'military_unit4')->first();

        // Assert
        $this->assertEquals(9, $returningUnits->hours);
    }

    public function testInvadeSendsEveryBoatNeeded()
    {
        // Arrange
        $this->dominion->race_id = Race::where('key', 'goblin')->firstOrFail()->id;
        $this->dominion->load('race');
        $boatCapacity = app(MilitaryCalculator::class)->getBoatCapacity($this->dominion);
        $this->dominion->military_unit2 = 10000;
        $this->dominion->military_unit3 = 1000;
        $this->dominion->military_unit4 = 5000;
        $units = [3 => $boatCapacity * 10 + 1, 4 => $boatCapacity * 100 + 1];
        $this->dominion->resource_boats = 112.5;

        // Act
        $this->invadeActionService->invade($this->dominion, $this->target, $units, false);
        $queuedBoats = $this->dominion->queues()->where('resource', 'resource_boats')->sum('amount');

        // Assert
        $this->assertEquals(111, $queuedBoats);
        $this->assertEqualsWithDelta(1.5, $this->dominion->resource_boats, 0.0001);
    }

    public function testPlunderedGemsAreCappedAtSixHoursOfTargetProduction()
    {
        // Arrange
        $this->dominion->race_id = Race::where('key', 'goblin')->firstOrFail()->id;
        $this->dominion->load('race');
        $this->dominion->military_unit2 = 50000;
        $this->dominion->military_unit3 = 20000;
        $this->dominion->resource_boats = 1000;
        $this->target->military_draftees = 0;
        $this->target->building_diamond_mine = 10;

        $productionCalculator = app(\OpenDominion\Calculators\Dominion\ProductionCalculator::class);
        $maxGems = (int)rfloor(6 * $productionCalculator->getGemProductionRaw($this->target));

        // Act
        $this->invadeActionService->invade($this->dominion, $this->target, [3 => 20000], false);

        // Get results
        $resultProperty = new \ReflectionProperty($this->invadeActionService, 'invasionResult');
        $invasionResult = $resultProperty->getValue($this->invadeActionService);

        // Assert
        $this->assertTrue($invasionResult['result']['success']);
        $this->assertGreaterThan(0, $maxGems);
        $this->assertEquals($maxGems, $invasionResult['attacker']['plunder']['gems']);
    }

    public function testOverpopCasualties()
    {
        // Arrange
        $this->dominion->military_unit3 = 5000;
        $this->dominion->military_unit4 = 10000;
        $this->target->military_draftees = 0;
        $this->target->military_unit2 = 10000;
        $this->target->military_unit4 = 5000;
        $this->target->queues()->create([
            'dominion_id' => $this->target->id,
            'source' => 'invasion',
            'resource' => 'military_unit1',
            'hours' => 12,
            'amount' => 1000
        ]);
        $this->target->queues()->create([
            'dominion_id' => $this->target->id,
            'source' => 'invasion',
            'resource' => 'military_unit4',
            'hours' => 12,
            'amount' => 2000
        ]);

        // Assert
        $populationCalculator = app(PopulationCalculator::class);
        $this->assertEquals(18096, $populationCalculator->getMaxPopulation($this->target));
        $this->assertEquals(18050, $populationCalculator->getPopulationMilitary($this->target));

        // Act
        $units = [4 => 10000];
        $this->invadeActionService->invade($this->dominion, $this->target, $units, false);

        // Get results
        $resultProperty = new \ReflectionProperty($this->invadeActionService, 'invasionResult');
        $resultProperty->setAccessible(true);
        $invasionResult = $resultProperty->getValue($this->invadeActionService);

        // Assert
        $this->assertEquals(17049, $populationCalculator->getMaxPopulation($this->target));
        $this->assertEquals(17570, $populationCalculator->getPopulationMilitary($this->target));
        $this->assertEquals(true, $invasionResult['result']['success']);
        $this->assertEquals(174, $invasionResult['defender']['unitsDeserted'][1]);
        $this->assertEquals(347, $invasionResult['defender']['unitsDeserted'][4]);
    }

    public function testCannotInvadeRealmmatesOutsideGraveyard()
    {
        $this->dominion->military_unit4 = 11250;
        $this->target->realm_id = $this->dominion->realm_id;
        $this->target->save();

        $this->expectException(GameException::class);
        $this->expectExceptionMessage('you cannot invade your realmies');

        $this->invadeActionService->invade($this->dominion, $this->target->refresh(), [4 => 10903], false);
    }

    public function testScionsCannotInvade()
    {
        $this->dominion->military_unit4 = 11250;
        $this->giveScionHero($this->dominion);

        $this->expectException(GameException::class);
        $this->expectExceptionMessage('Scions cannot invade');

        $this->invadeActionService->invade($this->dominion, $this->target, [4 => 10903], false);
    }

    public function testScionsKeepTheirOffensivePower()
    {
        $offenseBefore = app(MilitaryCalculator::class)->getOffensivePowerMultiplier($this->dominion);

        $this->giveScionHero($this->dominion);

        $this->assertEquals($offenseBefore, app(MilitaryCalculator::class)->getOffensivePowerMultiplier($this->dominion->refresh()));
    }

    public function testVanguardsGainExperienceAndDefendersLoseNone()
    {
        $this->dominion->military_unit3 = 7500;
        $this->dominion->military_unit4 = 11250;
        $this->target->military_draftees = 0;
        $this->target->military_unit2 = 15000;
        $this->target->building_guard_tower = 30;
        $attackerHero = Hero::factory()->ownedBy($this->dominion)->ofClass('vanguard')->create();
        $defenderHero = Hero::factory()->ownedBy($this->target)->atLevel(4)->create();
        $this->dominion->load('hero');
        $this->target->load('hero');
        $defenderExperience = $defenderHero->experience;

        $this->invadeActionService->invade($this->dominion, $this->target, [4 => 10903], false);

        $this->assertGreaterThan(0, $attackerHero->refresh()->experience);
        $this->assertEquals($defenderExperience, $defenderHero->refresh()->experience);
    }

    public function testShadowsGainLessInvasionExperienceThanVanguards()
    {
        $this->dominion->military_unit3 = 7500;
        $this->dominion->military_unit4 = 11250;
        $this->target->military_draftees = 0;
        $this->target->military_unit2 = 15000;
        $this->target->building_guard_tower = 30;
        $hero = Hero::factory()->ownedBy($this->dominion)->ofClass('shadow')->create();
        $this->dominion->load('hero');

        $this->invadeActionService->invade($this->dominion, $this->target, [4 => 10903], false);

        $landGained = $this->dominion->refresh()->stat_total_land_conquered;
        $multiplier = app(\OpenDominion\Calculators\Dominion\HeroCalculator::class)->getExperienceMultiplier($this->dominion);
        $this->assertGreaterThan(0, $hero->refresh()->experience);
        $this->assertLessThan(2.0 * $landGained * $multiplier, $hero->experience, 'Below the Vanguard rate');
    }

    protected function giveScionHero(Dominion $dominion): void
    {
        $hero = Hero::factory()->ownedBy($dominion)->ofClass('scion')->create();
        HeroHeroUpgrade::create([
            'hero_id' => $hero->id,
            'hero_upgrade_id' => HeroUpgrade::where('key', 'disarmament')->firstOrFail()->id,
        ]);
        $dominion->load('hero');
    }
}
