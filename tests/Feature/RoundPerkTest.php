<?php

namespace OpenDominion\Tests\Feature;

use OpenDominion\Calculators\Dominion\Actions\ConstructionCalculator;
use OpenDominion\Calculators\Dominion\HeroCalculator;
use OpenDominion\Calculators\Dominion\ImprovementCalculator;
use OpenDominion\Calculators\Dominion\MilitaryCalculator;
use OpenDominion\Calculators\Dominion\ProductionCalculator;
use OpenDominion\Helpers\RoundPerkHelper;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\Race;
use OpenDominion\Models\RealmWar;
use OpenDominion\Models\Round;
use OpenDominion\Models\RoundPerk;
use OpenDominion\Services\Dominion\QueueService;
use OpenDominion\Services\RoundPerkService;
use OpenDominion\Tests\AbstractTestCase;

class RoundPerkTest extends AbstractTestCase
{
    protected Round $round;

    protected Dominion $goodDominion;

    protected Dominion $evilDominion;

    protected function setUp(): void
    {
        parent::setUp();

        // Day 6 of the round
        $this->round = $this->createRound('-5 days');

        $this->goodDominion = $this->createDominion(
            $this->createUser(),
            $this->round,
            Race::where('key', 'human')->firstOrFail()
        );
        $this->evilDominion = $this->createDominion(
            $this->createUser(),
            $this->round,
            Race::where('alignment', 'evil')->where('playable', true)->firstOrFail()
        );
    }

    /**
     * @param array<string, mixed> $attributes
     */
    protected function createPerk(array $attributes): RoundPerk
    {
        $perk = app(RoundPerkService::class)->create($this->round, $attributes);

        $this->goodDominion->round->load('perks');
        $this->evilDominion->round->load('perks');

        return $perk;
    }

    public function testPerkWithoutConditionsAppliesToEveryone(): void
    {
        $this->createPerk(['key' => 'offense', 'value' => '5']);

        $this->assertSame(5.0, $this->goodDominion->getRoundPerkValue('offense'));
        $this->assertSame(5.0, $this->evilDominion->getRoundPerkValue('offense'));
        $this->assertSame(0.05, $this->goodDominion->getRoundPerkMultiplier('offense'));
    }

    public function testMissingPerkReturnsZero(): void
    {
        $this->assertSame(0.0, $this->goodDominion->getRoundPerkValue('offense'));
    }

    public function testAlignmentPerkOnlyAppliesToMatchingRaces(): void
    {
        $this->createPerk(['key' => 'offense', 'value' => '5', 'alignment' => 'evil']);

        $this->assertSame(0.0, $this->goodDominion->getRoundPerkValue('offense'));
        $this->assertSame(5.0, $this->evilDominion->getRoundPerkValue('offense'));
    }

    public function testDayBoundariesAreInclusive(): void
    {
        $perk = new RoundPerk(['from_day' => 3, 'until_day' => 6]);

        $this->assertFalse($perk->isActiveOnDay(2));
        $this->assertTrue($perk->isActiveOnDay(3));
        $this->assertTrue($perk->isActiveOnDay(6));
        $this->assertFalse($perk->isActiveOnDay(7));
    }

    public function testExpiredAndUpcomingPerksDoNotApply(): void
    {
        $this->createPerk(['key' => 'offense', 'value' => '5', 'until_day' => 5]);
        $this->createPerk(['key' => 'offense', 'value' => '7', 'from_day' => 7]);
        $this->createPerk(['key' => 'offense', 'value' => '3', 'from_day' => 6, 'until_day' => 6]);

        $this->assertSame(3.0, $this->goodDominion->getRoundPerkValue('offense'));
    }

    public function testPerksDoNotApplyBeforeRoundStarts(): void
    {
        $upcomingRound = $this->createRound('+2 days');
        $dominion = $this->createDominion($this->createUser(), $upcomingRound, Race::where('key', 'human')->firstOrFail());

        app(RoundPerkService::class)->create($upcomingRound, ['key' => 'offense', 'value' => '5']);
        app(RoundPerkService::class)->create($upcomingRound, ['key' => 'offense', 'value' => '3', 'from_day' => 1]);
        $dominion->round->load('perks');

        $this->assertSame(0.0, $dominion->getRoundPerkValue('offense'));
        $this->assertNull($dominion->getRoundPerkValueParts('offense'));

        $statuses = app(RoundPerkService::class)
            ->getPerksForDominion($dominion)
            ->pluck('status')
            ->unique()
            ->all();

        $this->assertSame([RoundPerkService::STATUS_UPCOMING], $statuses);
    }

    public function testPerksApplyOnceRoundStarts(): void
    {
        $round = $this->createRound('-1 minute');
        $dominion = $this->createDominion($this->createUser(), $round, Race::where('key', 'human')->firstOrFail());

        app(RoundPerkService::class)->create($round, ['key' => 'offense', 'value' => '5', 'from_day' => 1]);
        $dominion->round->load('perks');

        $this->assertSame(5.0, $dominion->getRoundPerkValue('offense'));
        $this->assertSame(
            RoundPerkService::STATUS_ACTIVE,
            app(RoundPerkService::class)->getPerksForDominion($dominion)->first()['status']
        );
    }

    public function testMatchingPerksAreSummed(): void
    {
        $this->createPerk(['key' => 'defense', 'value' => '5']);
        $this->createPerk(['key' => 'defense', 'value' => '-2.5']);

        $this->assertSame(2.5, $this->goodDominion->getRoundPerkValue('defense'));
    }

    public function testCompoundValueIsSplitIntoParts(): void
    {
        $this->createPerk(['key' => 'offense', 'value' => 'tower, 5']);

        $this->assertSame(['tower', '5'], $this->goodDominion->getRoundPerkValueParts('offense'));
        $this->assertNull($this->goodDominion->getRoundPerkValueParts('defense'));
    }

    public function testCachedRoundIncludesItsPerks(): void
    {
        $this->createPerk(['key' => 'offense', 'value' => '5']);

        $round = Round::findCached($this->round->id);

        $this->assertTrue($round->relationLoaded('perks'));
        $this->assertSame(['offense'], $round->perks->pluck('key')->all());
    }

    public function testCreatingUpdatingAndDeletingAPerkRefreshesTheCachedRound(): void
    {
        $roundPerkService = app(RoundPerkService::class);
        Round::findCached($this->round->id);

        $perk = $roundPerkService->create($this->round, ['key' => 'offense', 'value' => '5']);
        $this->assertSame(['5'], Round::findCached($this->round->id)->perks->pluck('value')->all());

        $roundPerkService->update($perk, ['value' => '7']);
        $this->assertSame(['7'], Round::findCached($this->round->id)->perks->pluck('value')->all());

        $roundPerkService->delete($perk);
        $this->assertTrue(Round::findCached($this->round->id)->perks->isEmpty());
    }

    public function testTogglePerksApplyBeforeTheRoundStarts(): void
    {
        $round = $this->createRound('+2 days');
        $dominion = $this->createDominion($this->createUser(), $round, Race::where('key', 'human')->firstOrFail());
        app(RoundPerkService::class)->create($round, ['key' => 'treasure_hunts', 'value' => '1']);
        app(RoundPerkService::class)->create($round, ['key' => 'offense', 'value' => '5']);
        $dominion->round->load('perks');

        $this->assertCount(1, $dominion->getRoundTogglePerks('treasure_hunts'));
        $this->assertSame(0.0, $dominion->getRoundPerkValue('offense'));
    }

    public function testTogglePerksRespectAlignmentAndDays(): void
    {
        $this->createPerk(['key' => 'treasure_hunts', 'value' => '1', 'alignment' => 'evil']);
        $this->createPerk(['key' => 'enable_building', 'value' => 'shipyard', 'until_day' => 2]);

        $this->assertTrue($this->goodDominion->getRoundTogglePerks('treasure_hunts')->isEmpty());
        $this->assertCount(1, $this->evilDominion->getRoundTogglePerks('treasure_hunts'));
        $this->assertTrue($this->goodDominion->getRoundTogglePerks('enable_building')->isEmpty());
    }

    public function testPerksFromOtherRoundsAreIgnored(): void
    {
        $otherRound = $this->createRound('-5 days');
        app(RoundPerkService::class)->create($otherRound, ['key' => 'offense', 'value' => '5']);

        $this->assertSame(0.0, $this->goodDominion->getRoundPerkValue('offense'));
    }

    public function testOffensivePowerMultiplierIncludesRoundPerk(): void
    {
        $militaryCalculator = app(MilitaryCalculator::class);
        $baseline = $militaryCalculator->getOffensivePowerMultiplier($this->goodDominion);

        $this->createPerk(['key' => 'offense', 'value' => '5']);

        $this->assertEqualsWithDelta($baseline + 0.05, $militaryCalculator->getOffensivePowerMultiplier($this->goodDominion), 0.0001);
    }

    public function testDefensivePowerMultiplierIncludesRoundPerk(): void
    {
        $militaryCalculator = app(MilitaryCalculator::class);
        $baseline = $militaryCalculator->getDefensivePowerMultiplier($this->goodDominion);

        $this->createPerk(['key' => 'defense', 'value' => '5']);

        $this->assertEqualsWithDelta($baseline + 0.05, $militaryCalculator->getDefensivePowerMultiplier($this->goodDominion), 0.0001);
    }

    public function testConstructionCostMultiplierIncludesRoundPerk(): void
    {
        $constructionCalculator = app(ConstructionCalculator::class);
        $baseline = $constructionCalculator->getPlatinumCostMultiplier($this->goodDominion);

        $this->createPerk(['key' => 'construction_cost', 'value' => '-10']);

        $this->assertLessThan($baseline, $constructionCalculator->getPlatinumCostMultiplier($this->goodDominion));
    }

    public function testTechProductionMultiplierIncludesRoundPerk(): void
    {
        $productionCalculator = app(ProductionCalculator::class);
        $baseline = $productionCalculator->getTechProductionMultiplier($this->goodDominion);

        $this->createPerk(['key' => 'tech_production', 'value' => '10']);

        $this->assertEqualsWithDelta($baseline + 0.10, $productionCalculator->getTechProductionMultiplier($this->goodDominion), 0.0001);
    }

    public function testHeroExperienceMultiplierIncludesRoundPerk(): void
    {
        $heroCalculator = app(HeroCalculator::class);
        $baseline = $heroCalculator->getExperienceMultiplier($this->goodDominion);

        $this->createPerk(['key' => 'hero_experience', 'value' => '15']);

        $this->assertEqualsWithDelta($baseline + 0.15, $heroCalculator->getExperienceMultiplier($this->goodDominion), 0.0001);
    }

    public function testWartimePlatinumPerkOnlyAppliesWhileAtWar(): void
    {
        $productionCalculator = app(ProductionCalculator::class);
        $baseline = $productionCalculator->getPlatinumProductionMultiplier($this->goodDominion);

        $this->createPerk(['key' => 'wartime_platinum_production', 'value' => '10']);

        $this->assertEqualsWithDelta($baseline, $productionCalculator->getPlatinumProductionMultiplier($this->goodDominion), 0.0001);

        RealmWar::create([
            'source_realm_id' => $this->evilDominion->realm_id,
            'target_realm_id' => $this->goodDominion->realm_id,
        ]);

        $this->assertEqualsWithDelta($baseline + 0.10, $productionCalculator->getPlatinumProductionMultiplier($this->goodDominion), 0.0001);
    }

    public function testWartimePlatinumPerkAppliesOnceForMultipleWars(): void
    {
        $productionCalculator = app(ProductionCalculator::class);
        $baseline = $productionCalculator->getPlatinumProductionMultiplier($this->goodDominion);

        $this->createPerk(['key' => 'wartime_platinum_production', 'value' => '10']);
        $otherRealm = $this->createRealm($this->round, 'evil');

        RealmWar::create(['source_realm_id' => $this->goodDominion->realm_id, 'target_realm_id' => $this->evilDominion->realm_id]);
        RealmWar::create(['source_realm_id' => $otherRealm->id, 'target_realm_id' => $this->goodDominion->realm_id]);

        $this->assertEqualsWithDelta($baseline + 0.10, $productionCalculator->getPlatinumProductionMultiplier($this->goodDominion), 0.0001);
    }

    public function testWartimePlatinumPerkIgnoresEndedWars(): void
    {
        $productionCalculator = app(ProductionCalculator::class);
        $baseline = $productionCalculator->getPlatinumProductionMultiplier($this->goodDominion);

        $this->createPerk(['key' => 'wartime_platinum_production', 'value' => '10']);

        RealmWar::create([
            'source_realm_id' => $this->goodDominion->realm_id,
            'target_realm_id' => $this->evilDominion->realm_id,
            'inactive_at' => now()->subDay(),
        ]);

        $this->assertEqualsWithDelta($baseline, $productionCalculator->getPlatinumProductionMultiplier($this->goodDominion), 0.0001);
    }

    public function testInvestmentMultiplierIncludesRoundPerk(): void
    {
        $improvementCalculator = app(ImprovementCalculator::class);
        $baseline = $improvementCalculator->getInvestmentMultiplier($this->goodDominion);

        $this->createPerk(['key' => 'invest_bonus', 'value' => '10']);

        $this->assertEqualsWithDelta($baseline + 0.10, $improvementCalculator->getInvestmentMultiplier($this->goodDominion), 0.0001);
    }

    public function testTowerManaPerkIncreasesRawManaPerTower(): void
    {
        $this->goodDominion->building_tower = 20;
        $productionCalculator = app(ProductionCalculator::class);
        $baseline = $productionCalculator->getManaProductionRaw($this->goodDominion);

        $this->createPerk(['key' => 'tower_mana_production_raw', 'value' => '5']);

        $this->assertEqualsWithDelta($baseline + 100, $productionCalculator->getManaProductionRaw($this->goodDominion), 0.0001);
    }

    public function testAlchemyPlatinumPerkIncreasesRawPlatinumPerAlchemy(): void
    {
        $this->goodDominion->building_alchemy = 10;
        $productionCalculator = app(ProductionCalculator::class);
        $baseline = $productionCalculator->getPlatinumProductionRaw($this->goodDominion);

        $this->createPerk(['key' => 'alchemy_platinum_production_raw', 'value' => '15']);

        $this->assertEqualsWithDelta($baseline + 150, $productionCalculator->getPlatinumProductionRaw($this->goodDominion), 0.0001);
    }

    public function testUnprotectedBoatPlatinumPerkIncreasesRawPlatinumPerUnprotectedBoat(): void
    {
        $this->goodDominion->building_dock = 0;
        $this->goodDominion->resource_boats = 100;
        $productionCalculator = app(ProductionCalculator::class);
        $baseline = $productionCalculator->getPlatinumProductionRaw($this->goodDominion);

        $this->createPerk(['key' => 'unprotected_boat_platinum_production', 'value' => '0.5']);

        $this->assertEqualsWithDelta($baseline + 50, $productionCalculator->getPlatinumProductionRaw($this->goodDominion), 0.0001);
    }

    public function testUnprotectedBoatPlatinumPerkAddsNothingInRoyalGuard(): void
    {
        $this->goodDominion->building_dock = 0;
        $this->goodDominion->resource_boats = 100;
        $this->goodDominion->royal_guard_active_at = now()->subHour();
        $productionCalculator = app(ProductionCalculator::class);
        $baseline = $productionCalculator->getPlatinumProductionRaw($this->goodDominion);

        $this->createPerk(['key' => 'unprotected_boat_platinum_production', 'value' => '0.5']);

        $this->assertEqualsWithDelta($baseline, $productionCalculator->getPlatinumProductionRaw($this->goodDominion), 0.0001);
    }

    public function testUnprotectedBoatPlatinumPerkAddsNothingInEliteGuard(): void
    {
        $this->goodDominion->building_dock = 0;
        $this->goodDominion->resource_boats = 100;
        $this->goodDominion->royal_guard_active_at = now()->subDay();
        $this->goodDominion->elite_guard_active_at = now()->subHour();
        $productionCalculator = app(ProductionCalculator::class);
        $baseline = $productionCalculator->getPlatinumProductionRaw($this->goodDominion);

        $this->createPerk(['key' => 'unprotected_boat_platinum_production', 'value' => '0.5']);

        $this->assertEqualsWithDelta($baseline, $productionCalculator->getPlatinumProductionRaw($this->goodDominion), 0.0001);
    }

    public function testUnprotectedBoatPlatinumPerkStillAppliesToGuardApplicants(): void
    {
        $this->goodDominion->building_dock = 0;
        $this->goodDominion->resource_boats = 100;
        $this->goodDominion->royal_guard_active_at = now()->addHours(5);
        $productionCalculator = app(ProductionCalculator::class);
        $baseline = $productionCalculator->getPlatinumProductionRaw($this->goodDominion);

        $this->createPerk(['key' => 'unprotected_boat_platinum_production', 'value' => '0.5']);

        $this->assertEqualsWithDelta($baseline + 50, $productionCalculator->getPlatinumProductionRaw($this->goodDominion), 0.0001);
    }

    public function testUnprotectedBoatsIncludeBoatsReturningFromInvasion(): void
    {
        $this->goodDominion->building_dock = 0;
        $this->goodDominion->resource_boats = 100;
        app(QueueService::class)->queueResources('invasion', $this->goodDominion, ['resource_boats' => 40], 6);
        $this->goodDominion->load('queues');
        $productionCalculator = app(ProductionCalculator::class);
        $baseline = $productionCalculator->getPlatinumProductionRaw($this->goodDominion);

        $this->createPerk(['key' => 'unprotected_boat_platinum_production', 'value' => '0.5']);

        $this->assertEqualsWithDelta(140, $productionCalculator->getUnprotectedBoats($this->goodDominion), 0.0001);
        $this->assertEqualsWithDelta($baseline + 70, $productionCalculator->getPlatinumProductionRaw($this->goodDominion), 0.0001);
    }

    public function testUnprotectedBoatsSubtractBoatsProtectedByDocks(): void
    {
        $this->goodDominion->building_dock = 20;
        $this->goodDominion->resource_boats = 100;
        $productionCalculator = app(ProductionCalculator::class);
        $boatsProtected = app(MilitaryCalculator::class)->getBoatsProtected($this->goodDominion);

        $this->assertGreaterThan(0, $boatsProtected);
        $this->assertEqualsWithDelta(100 - $boatsProtected, $productionCalculator->getUnprotectedBoats($this->goodDominion), 0.0001);
    }

    public function testUnprotectedBoatPlatinumPerkAddsNothingWhenAllBoatsAreProtected(): void
    {
        $this->goodDominion->building_dock = 100;
        $this->goodDominion->resource_boats = 50;
        $productionCalculator = app(ProductionCalculator::class);
        $baseline = $productionCalculator->getPlatinumProductionRaw($this->goodDominion);

        $this->createPerk(['key' => 'unprotected_boat_platinum_production', 'value' => '0.5']);

        $this->assertEquals(0, $productionCalculator->getUnprotectedBoats($this->goodDominion));
        $this->assertEqualsWithDelta($baseline, $productionCalculator->getPlatinumProductionRaw($this->goodDominion), 0.0001);
    }

    public function testFarmFoodPerkIncreasesRawFoodPerFarm(): void
    {
        $this->goodDominion->building_farm = 10;
        $productionCalculator = app(ProductionCalculator::class);
        $baseline = $productionCalculator->getFoodProductionRaw($this->goodDominion);

        $this->createPerk(['key' => 'farm_food_production_raw', 'value' => '20']);

        $this->assertEqualsWithDelta($baseline + 200, $productionCalculator->getFoodProductionRaw($this->goodDominion), 0.0001);
    }

    public function testFlagPerkValueIsNotShownAsANumber(): void
    {
        $perk = $this->createPerk(['key' => 'sabotage_boats_black_op', 'value' => '1']);
        $roundPerkHelper = app(RoundPerkHelper::class);

        $this->assertContains('sabotage_boats_black_op', $roundPerkHelper->getFlagPerkKeys());
        $this->assertStringNotContainsString('+1', $roundPerkHelper->getPerkValueHtml($perk));
        $this->assertStringNotContainsString('+1', $roundPerkHelper->getPerkValueHtml($perk, false));
    }

    public function testServiceReportsStatusForEachPerk(): void
    {
        $this->createPerk(['key' => 'offense', 'value' => '5', 'name' => 'A']);
        $this->createPerk(['key' => 'offense', 'value' => '5', 'name' => 'B', 'alignment' => 'evil']);
        $this->createPerk(['key' => 'offense', 'value' => '5', 'name' => 'C', 'until_day' => 2]);
        $this->createPerk(['key' => 'offense', 'value' => '5', 'name' => 'D', 'from_day' => 10]);

        $statuses = app(RoundPerkService::class)
            ->getPerksForDominion($this->goodDominion)
            ->mapWithKeys(fn (array $row) => [$row['perk']->name => $row['status']])
            ->all();

        $this->assertSame([
            'A' => RoundPerkService::STATUS_ACTIVE,
            'B' => RoundPerkService::STATUS_NOT_APPLICABLE,
            'C' => RoundPerkService::STATUS_EXPIRED,
            'D' => RoundPerkService::STATUS_UPCOMING,
        ], $statuses);
    }
}
