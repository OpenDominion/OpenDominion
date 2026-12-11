<?php

namespace OpenDominion\Tests\Feature;

use OpenDominion\Calculators\Dominion\LandCalculator;
use OpenDominion\Exceptions\GameException;
use OpenDominion\Helpers\AIHelper;
use OpenDominion\Helpers\BuildingHelper;
use OpenDominion\Helpers\LandHelper;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\Race;
use OpenDominion\Services\Dominion\Actions\ConstructActionService;
use OpenDominion\Tests\AbstractTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;

class ShrineHomeLandTest extends AbstractTestCase
{
    protected BuildingHelper $buildingHelper;

    protected LandHelper $landHelper;

    protected LandCalculator $landCalculator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildingHelper = app(BuildingHelper::class);
        $this->landHelper = app(LandHelper::class);
        $this->landCalculator = app(LandCalculator::class);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function raceProvider(): array
    {
        return [
            'plain home' => ['human', 'plain'],
            'hill home' => ['goblin', 'hill'],
            'water home' => ['merfolk', 'water'],
        ];
    }

    #[DataProvider('raceProvider')]
    public function testShrinesAreGroupedUnderTheHomeLandType(string $raceKey, string $homeLandType): void
    {
        $race = Race::where('key', $raceKey)->firstOrFail();

        $buildingTypesByLandType = $this->buildingHelper->getBuildingTypesByRace($race);

        $this->assertSame(['home', 'shrine'], array_slice($buildingTypesByLandType[$homeLandType], 0, 2));
        foreach ($buildingTypesByLandType as $landType => $buildingTypes) {
            if ($landType !== $homeLandType) {
                $this->assertNotContains('shrine', $buildingTypes, "Shrine listed under {$landType}");
            }
        }
    }

    #[DataProvider('raceProvider')]
    public function testShrinesMapToTheHomeLandType(string $raceKey, string $homeLandType): void
    {
        $race = Race::where('key', $raceKey)->firstOrFail();

        $this->assertSame($homeLandType, $this->landHelper->getLandTypeForBuildingByRace('shrine', $race));
        $this->assertSame($homeLandType, $this->landHelper->getLandTypeForBuildingByRace('home', $race));
    }

    public function testShrinesHaveNoLandTypeWithoutARace(): void
    {
        $buildingTypes = array_merge(...array_values($this->buildingHelper->getBuildingTypesByRace()));

        $this->assertNotContains('shrine', $buildingTypes);
        $this->assertNotContains('home', $buildingTypes);
    }

    public function testShrinesUseHomeBarrenLand(): void
    {
        $dominion = $this->createHumanDominion();
        $barrenBefore = $this->landCalculator->getBarrenLandByLandType($dominion);

        $dominion->building_shrine += 5;
        $barrenAfter = $this->landCalculator->getBarrenLandByLandType($dominion);

        $this->assertEquals($barrenBefore['plain'] - 5, $barrenAfter['plain']);
        $this->assertEquals($barrenBefore['hill'], $barrenAfter['hill']);
    }

    public function testConstructingShrinesNeedsBarrenHomeLand(): void
    {
        $dominion = $this->createHumanDominion();
        $barren = $this->landCalculator->getBarrenLandByLandType($dominion);
        $dominion->land_plain -= $barren['plain'];
        $dominion->land_hill += 20 - $barren['hill'];

        try {
            app(ConstructActionService::class)->construct($dominion, ['building_shrine' => 10]);
            $this->fail('Shrines were built without barren home land');
        } catch (GameException) {
            $this->assertEquals(0, $dominion->queues()->where('resource', 'building_shrine')->sum('amount'));
        }

        $dominion->land_plain += 10;
        app(ConstructActionService::class)->construct($dominion, ['building_shrine' => 10]);

        $this->assertEquals(10, $dominion->queues()->where('resource', 'building_shrine')->sum('amount'));
        $this->assertEquals(20, $this->landCalculator->getTotalBarrenLandByLandType($dominion, 'hill'));
    }

    #[DataProvider('raceProvider')]
    public function testAIShrineInstructionsUseTheHomeLandType(string $raceKey, string $homeLandType): void
    {
        $race = Race::where('key', $raceKey)->firstOrFail();
        $getJobBuildings = new ReflectionMethod(AIHelper::class, 'getJobBuildings');

        $shrine = collect($getJobBuildings->invoke(app(AIHelper::class), $race))->firstWhere('building', 'shrine');

        $this->assertSame($homeLandType, $shrine['land_type']);
    }

    public function testScribesListsShrinesWithoutALandType(): void
    {
        $html = $this->get(route('scribes.construction'))->assertOk()->getContent();
        $shrine = preg_quote($this->buildingHelper->getBuildingName('shrine'), '/');
        $hill = preg_quote(ucfirst('hill'), '/');

        $this->assertMatchesRegularExpression('/' . $shrine . '/', $html);
        $this->assertDoesNotMatchRegularExpression('/<td>\s*' . $shrine . '\s*<\/td>(?:(?!<\/tr>).)*' . $hill . '/s', $html);
    }

    protected function createHumanDominion(): Dominion
    {
        $dominion = $this->createDominionWithLegacyStats(
            $this->createUser(),
            $this->createRound('-5 days'),
            Race::where('key', 'human')->firstOrFail()
        );
        $dominion->resource_platinum = 1000000;
        $dominion->resource_lumber = 1000000;

        return $dominion;
    }
}
