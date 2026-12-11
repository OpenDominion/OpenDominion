<?php

namespace OpenDominion\Tests\Feature\Dominion;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use OpenDominion\Calculators\Dominion\LandCalculator;
use OpenDominion\Exceptions\GameException;
use OpenDominion\Helpers\BuildingHelper;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\Race;
use OpenDominion\Services\Dominion\AutomationService;
use OpenDominion\Tests\AbstractBrowserKitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class StartingBuildingsTest extends AbstractBrowserKitTestCase
{
    use DatabaseTransactions;

    protected Dominion $dominion;

    protected int $totalLand;

    protected function setUp(): void
    {
        parent::setUp();

        $user = $this->createAndImpersonateUser();
        $round = $this->createRound('+2 days', '+50 days');
        $pirate = Race::where('key', 'pirate')->firstOrFail();
        $this->dominion = $this->createAndSelectDominion($user, $round, $pirate);
        $this->totalLand = app(LandCalculator::class)->getTotalLand($this->dominion);
    }

    public function testUnbuiltStartingLandIsLeftBarrenOnTheHomeLandType(): void
    {
        app(AutomationService::class)->processStartingBuildings($this->dominion, [
            'building_dock' => $this->totalLand - 150,
            'building_farm' => 50,
        ]);

        $this->dominion->refresh();
        $landCalculator = app(LandCalculator::class);

        $this->assertSame($this->totalLand, $landCalculator->getTotalLand($this->dominion));
        $this->assertSame(100, $landCalculator->getTotalBarrenLand($this->dominion));
        $this->assertSame(100, $landCalculator->getTotalBarrenLandByLandType($this->dominion, 'water'));
        $this->assertSame(0, $landCalculator->getTotalBarrenLandByLandType($this->dominion, 'plain'));
        $this->assertSame(50, $this->dominion->land_plain);
    }

    public function testFullyBuiltStartingLandLeavesNoBarrenLand(): void
    {
        app(AutomationService::class)->processStartingBuildings($this->dominion, [
            'building_dock' => $this->totalLand,
        ]);

        $this->dominion->refresh();

        $this->assertSame(0, app(LandCalculator::class)->getTotalBarrenLand($this->dominion));
    }

    /**
     * @return array<string, array{callable(int): array<string, int>}>
     */
    public static function invalidSelectionProvider(): array
    {
        return [
            'more buildings than land' => [fn (int $totalLand) => ['building_dock' => $totalLand + 1]],
            'no buildings' => [fn (int $totalLand) => ['building_dock' => 0]],
            'negative amount' => [fn (int $totalLand) => ['building_dock' => $totalLand, 'building_farm' => -10]],
        ];
    }

    #[DataProvider('invalidSelectionProvider')]
    public function testInvalidSelectionsAreRejected(callable $selection): void
    {
        $this->expectException(GameException::class);

        app(AutomationService::class)->processStartingBuildings($this->dominion, $selection($this->totalLand));
    }

    public function testStartingBuildingsFormIsPrefilledWithDefaultBuildings(): void
    {
        $this->visitRoute('dominion.protection.buildings')
            ->seeStatusCode(200);

        $this->assertSame('30', $this->buildingInputValue('farm'));
        $this->assertSame('', $this->buildingInputValue('dock'));
        $this->assertSame('80', $this->crawler->filter('input[name="barren"]')->attr('value'));
        $this->assertCount(1, $this->crawler->filter('#clear_buildings'));
    }

    public function testDefaultBuildingsSuggestHomesForRacesThatCanBuildThem(): void
    {
        $human = Race::where('key', 'human')->firstOrFail();
        $round = $this->createRound('+2 days', '+50 days');
        $dominion = $this->createDominion($this->createUser(), $round, $human);

        $defaultBuildings = app(BuildingHelper::class)->getDefaultBuildings($dominion);

        $this->assertSame(80, $defaultBuildings['home']);
        $this->assertSame(0, $defaultBuildings['barren']);
    }

    public function testDefaultBuildingsSuggestBarrenLandForRacesThatCannotBuildHomes(): void
    {
        $defaultBuildings = app(BuildingHelper::class)->getDefaultBuildings($this->dominion);

        $this->assertArrayNotHasKey('home', $defaultBuildings);
        $this->assertSame(80, $defaultBuildings['barren']);
    }

    public function testStartingBuildingsFormIsPrefilledWithSelectedBuildings(): void
    {
        app(AutomationService::class)->processStartingBuildings($this->dominion, [
            'building_dock' => $this->totalLand - 100,
        ]);

        $this->visitRoute('dominion.protection.buildings')
            ->seeStatusCode(200);

        $this->assertSame((string)($this->totalLand - 100), $this->buildingInputValue('dock'));
        $this->assertSame('', $this->buildingInputValue('farm'));
        $this->assertSame('100', $this->crawler->filter('input[name="barren"]')->attr('value'));
    }

    public function testProtectionCanAdvanceWithBarrenStartingLand(): void
    {
        $protectionTicksRemaining = $this->dominion->protection_ticks_remaining;

        app(AutomationService::class)->processStartingBuildings($this->dominion, [
            'building_dock' => $this->totalLand - 100,
        ]);

        $this->visitRoute('dominion.misc.tick');

        $this->assertSame($protectionTicksRemaining - 1, $this->dominion->fresh()->protection_ticks_remaining);
    }

    public function testProtectionCannotAdvanceBeforeStartingBuildingsAreSelected(): void
    {
        $protectionTicksRemaining = $this->dominion->protection_ticks_remaining;

        $this->visitRoute('dominion.misc.tick');

        $this->assertSame($protectionTicksRemaining, $this->dominion->fresh()->protection_ticks_remaining);
    }

    protected function buildingInputValue(string $buildingType): string
    {
        return (string)$this->crawler->filter("input[name=\"construct[building_{$buildingType}]\"]")->attr('value');
    }
}
