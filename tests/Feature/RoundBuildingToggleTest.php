<?php

namespace OpenDominion\Tests\Feature;

use OpenDominion\Exceptions\GameException;
use OpenDominion\Helpers\BuildingHelper;
use OpenDominion\Mappers\Dominion\InfoMapper;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\Race;
use OpenDominion\Models\Round;
use OpenDominion\Services\Dominion\Actions\ConstructActionService;
use OpenDominion\Services\RoundPerkService;
use OpenDominion\Tests\AbstractTestCase;

class RoundBuildingToggleTest extends AbstractTestCase
{
    protected BuildingHelper $buildingHelper;

    protected Round $round;

    protected Dominion $dominion;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildingHelper = app(BuildingHelper::class);
        $this->round = $this->createRound('-5 days');
        $this->dominion = $this->createDominionWithLegacyStats(
            $this->createUser(),
            $this->round,
            Race::where('key', 'human')->firstOrFail()
        );
    }

    /**
     * @param array<string, mixed> $attributes
     */
    protected function createPerk(array $attributes, ?Dominion $dominion = null): void
    {
        $dominion ??= $this->dominion;
        app(RoundPerkService::class)->create($dominion->round, $attributes);
        $dominion->round->load('perks');
    }

    public function testDefaultOffBuildingIsDisabledWithoutPerks(): void
    {
        $this->assertTrue($this->buildingHelper->isDisabledByDefault('forest_haven'));
        $this->assertTrue($this->buildingHelper->isBuildingDisabled('forest_haven', $this->dominion));
        $this->assertFalse($this->buildingHelper->isBuildingDisabled('lumberyard', $this->dominion));
    }

    public function testEnableBuildingPerkEnablesDefaultOffBuilding(): void
    {
        $this->createPerk(['key' => 'enable_building', 'value' => 'forest_haven']);

        $this->assertFalse($this->buildingHelper->isBuildingDisabled('forest_haven', $this->dominion));
        $this->assertContains('forest_haven', $this->buildingHelper->getConstructableBuildingTypesByRace($this->dominion)['forest']);
    }

    public function testEachDisableBuildingPerkDisablesItsBuilding(): void
    {
        $this->createPerk(['key' => 'disable_building', 'value' => 'dock']);
        $this->createPerk(['key' => 'disable_building', 'value' => 'lumberyard']);

        $this->assertTrue($this->buildingHelper->isBuildingDisabled('dock', $this->dominion));
        $this->assertTrue($this->buildingHelper->isBuildingDisabled('lumberyard', $this->dominion));
        $this->assertFalse($this->buildingHelper->isBuildingDisabled('farm', $this->dominion));
    }

    public function testDisableBuildingWinsOverEnableBuilding(): void
    {
        $this->createPerk(['key' => 'enable_building', 'value' => 'forest_haven']);
        $this->createPerk(['key' => 'disable_building', 'value' => 'forest_haven']);

        $this->assertTrue($this->buildingHelper->isBuildingDisabled('forest_haven', $this->dominion));
    }

    public function testAlignmentLimitedPerkOnlyAffectsThatAlignment(): void
    {
        $evilDominion = $this->createDominion(
            $this->createUser(),
            $this->round,
            Race::where('alignment', 'evil')->where('playable', true)->firstOrFail()
        );
        $this->createPerk(['key' => 'enable_building', 'value' => 'forest_haven', 'alignment' => 'evil'], $evilDominion);
        $this->dominion->round->load('perks');

        $this->assertFalse($this->buildingHelper->isBuildingDisabled('forest_haven', $evilDominion));
        $this->assertTrue($this->buildingHelper->isBuildingDisabled('forest_haven', $this->dominion));
    }

    public function testExpiredPerkNoLongerApplies(): void
    {
        $this->createPerk(['key' => 'enable_building', 'value' => 'forest_haven', 'until_day' => 2]);

        $this->assertTrue($this->buildingHelper->isBuildingDisabled('forest_haven', $this->dominion));
    }

    public function testPerksApplyBeforeRoundStarts(): void
    {
        $dominion = $this->createDominion($this->createUser(), $this->createRound('+3 days'));
        $this->createPerk(['key' => 'enable_building', 'value' => 'forest_haven'], $dominion);

        $this->assertFalse($this->buildingHelper->isBuildingDisabled('forest_haven', $dominion));
    }

    public function testRacialDisabledBuildingsStillApplyAlongsideRoundToggles(): void
    {
        $pirate = $this->createDominion(
            $this->createUser(),
            $this->round,
            Race::where('key', 'pirate')->firstOrFail()
        );

        $constructable = array_merge(...array_values($this->buildingHelper->getConstructableBuildingTypesByRace($pirate)));

        $this->assertNotContains('home', $constructable);
        $this->assertNotContains('barracks', $constructable);
        $this->assertNotContains('forest_haven', $constructable);
        $this->assertContains('lumberyard', $constructable);
    }

    public function testConstructingADefaultOffBuildingIsRefused(): void
    {
        $this->giveBarrenForestAndResources();

        $this->expectException(GameException::class);
        $this->expectExceptionMessage($this->buildingHelper->getBuildingName('forest_haven'));

        app(ConstructActionService::class)->construct($this->dominion, ['building_forest_haven' => 1]);
    }

    public function testConstructingAnEnabledBuildingIsAllowed(): void
    {
        $this->giveBarrenForestAndResources();
        $this->createPerk(['key' => 'enable_building', 'value' => 'forest_haven']);

        app(ConstructActionService::class)->construct($this->dominion, ['building_forest_haven' => 1]);

        $this->assertEquals(1, $this->dominion->queues()->where('resource', 'building_forest_haven')->sum('amount'));
    }

    public function testSurveyDataIncludesDisabledBuildings(): void
    {
        $data = app(InfoMapper::class)->mapBuildings($this->dominion);

        $this->assertArrayHasKey('forest_haven', $data['constructed']);
    }

    public function testInfoTablesHideDisabledBuildingsOnlyWhenNoneAreOwned(): void
    {
        $withoutForestHavens = ['constructed' => ['forest_haven' => 0, 'lumberyard' => 10], 'total_land' => 250];
        $withForestHavens = ['constructed' => ['forest_haven' => 5, 'lumberyard' => 10], 'total_land' => 250];
        $withIncomingForestHavens = [
            'constructed' => ['lumberyard' => 10],
            'constructing' => ['forest_haven' => [3 => 2]],
            'total_land' => 250,
        ];

        $forestHaven = $this->buildingHelper->getBuildingName('forest_haven');

        $this->assertStringNotContainsString($forestHaven, $this->renderConstructedTable($withoutForestHavens));
        $this->assertStringContainsString($forestHaven, $this->renderConstructedTable($withForestHavens));
        $this->assertStringContainsString($forestHaven, $this->renderConstructedTable($withIncomingForestHavens));
        $this->assertStringNotContainsString($forestHaven, $this->renderConstructingTable($withForestHavens));
        $this->assertStringContainsString($forestHaven, $this->renderConstructingTable($withIncomingForestHavens));

        $this->createPerk(['key' => 'enable_building', 'value' => 'forest_haven']);

        $this->assertStringContainsString($forestHaven, $this->renderConstructedTable($withoutForestHavens));
    }

    public function testConstructionTableOnlyOffersConstructableBuildings(): void
    {
        $this->assertStringNotContainsString('name="construct[building_forest_haven]"', $this->renderConstructionTable());

        $this->createPerk(['key' => 'enable_building', 'value' => 'forest_haven']);

        $this->assertStringContainsString('name="construct[building_forest_haven]"', $this->renderConstructionTable());
    }

    public function testDestroyTableOnlyOffersDisabledBuildingsThatAreOwned(): void
    {
        $this->assertStringNotContainsString('name="destroy[forest_haven]"', $this->renderDestroyTable());

        $this->dominion->building_forest_haven = 5;

        $this->assertStringContainsString('name="destroy[forest_haven]"', $this->renderDestroyTable());
    }

    public function testScribesListsDefaultOffBuildingsAsDisabled(): void
    {
        $forestHaven = preg_quote($this->buildingHelper->getBuildingName('forest_haven'), '/');
        $lumberyard = preg_quote($this->buildingHelper->getBuildingName('lumberyard'), '/');

        $html = $this->get(route('scribes.construction'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<tr class="text-muted">\s*<td>\s*' . $forestHaven . '/', $html);
        $this->assertDoesNotMatchRegularExpression('/<tr class="text-muted">\s*<td>\s*' . $lumberyard . '/', $html);
    }

    protected function renderDestroyTable(): string
    {
        return view('partials.dominion.destroy.table', [
            'selectedDominion' => $this->dominion,
            'landTypesBuildingTypes' => $this->buildingHelper->getBuildingTypesByRace($this->dominion->race),
            'buildingHelper' => $this->buildingHelper,
            'landCalculator' => app(\OpenDominion\Calculators\Dominion\LandCalculator::class),
        ])->render();
    }

    protected function giveBarrenForestAndResources(): void
    {
        $this->dominion->land_forest += 20;
        $this->dominion->resource_platinum = 1000000;
        $this->dominion->resource_lumber = 1000000;
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function renderConstructedTable(array $data): string
    {
        return view('partials.dominion.info.construction-constructed-table', [
            'buildingHelper' => $this->buildingHelper,
            'selectedDominion' => $this->dominion,
            'data' => $data,
        ])->render();
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function renderConstructingTable(array $data): string
    {
        return view('partials.dominion.info.construction-constructing-table', [
            'buildingHelper' => $this->buildingHelper,
            'selectedDominion' => $this->dominion,
            'data' => $data,
        ])->render();
    }

    protected function renderConstructionTable(): string
    {
        return view('partials.dominion.construction.table', [
            'selectedDominion' => $this->dominion,
            'landTypesBuildingTypes' => $this->buildingHelper->getConstructableBuildingTypesByRace($this->dominion),
            'buildingHelper' => $this->buildingHelper,
            'constructionCalculator' => app(\OpenDominion\Calculators\Dominion\Actions\ConstructionCalculator::class),
            'landCalculator' => app(\OpenDominion\Calculators\Dominion\LandCalculator::class),
            'queueService' => app(\OpenDominion\Services\Dominion\QueueService::class),
        ])->render();
    }
}
