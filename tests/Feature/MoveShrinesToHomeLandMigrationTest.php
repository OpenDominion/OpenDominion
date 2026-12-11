<?php

namespace OpenDominion\Tests\Feature;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use OpenDominion\Helpers\LandHelper;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\Race;
use OpenDominion\Models\Round;
use OpenDominion\Tests\AbstractTestCase;

class MoveShrinesToHomeLandMigrationTest extends AbstractTestCase
{
    private const MIGRATION = 'app/database/migrations/2026_12_04_040844_move_shrines_to_home_land_type.php';

    protected Round $round;

    protected function setUp(): void
    {
        parent::setUp();

        $this->round = $this->createRound('-5 days');
    }

    protected function migration(): Migration
    {
        return require base_path(self::MIGRATION);
    }

    /**
     * Creates a dominion whose shrines sit on hill, as they did before the migration.
     */
    protected function createDominionWithShrinesOnHill(string $raceKey, int $shrines): Dominion
    {
        $dominion = $this->createDominion($this->createUser(), $this->round, Race::where('key', $raceKey)->firstOrFail());

        DB::table('dominions')->where('id', $dominion->id)->update([
            'building_shrine' => $shrines,
            'land_hill' => $dominion->land_hill + $shrines,
        ]);

        return $dominion;
    }

    /**
     * @return array<string, int>
     */
    protected function land(Dominion $dominion): array
    {
        $columns = array_map(fn (string $landType) => "land_{$landType}", app(LandHelper::class)->getLandTypes());

        return (array) DB::table('dominions')->where('id', $dominion->id)->first($columns);
    }

    public function testShrineAcresMoveFromHillToTheHomeLandType(): void
    {
        $human = $this->createDominionWithShrinesOnHill('human', 30);
        $merfolk = $this->createDominionWithShrinesOnHill('merfolk', 12);
        $humanBefore = $this->land($human);
        $merfolkBefore = $this->land($merfolk);

        $this->migration()->up();

        $this->assertEquals(
            array_merge($humanBefore, ['land_hill' => $humanBefore['land_hill'] - 30, 'land_plain' => $humanBefore['land_plain'] + 30]),
            $this->land($human)
        );
        $this->assertEquals(
            array_merge($merfolkBefore, ['land_hill' => $merfolkBefore['land_hill'] - 12, 'land_water' => $merfolkBefore['land_water'] + 12]),
            $this->land($merfolk)
        );
        $this->assertEquals(array_sum($humanBefore), array_sum($this->land($human)));
    }

    public function testHillHomeRacesAndDominionsWithoutShrinesAreUntouched(): void
    {
        $goblin = $this->createDominionWithShrinesOnHill('goblin', 30);
        $humanWithoutShrines = $this->createDominionWithShrinesOnHill('human', 0);
        $goblinBefore = $this->land($goblin);
        $humanBefore = $this->land($humanWithoutShrines);

        $this->migration()->up();

        $this->assertEquals($goblinBefore, $this->land($goblin));
        $this->assertEquals($humanBefore, $this->land($humanWithoutShrines));
    }

    public function testRollbackMovesShrineAcresBackToHill(): void
    {
        $human = $this->createDominionWithShrinesOnHill('human', 30);
        $before = $this->land($human);
        $migration = $this->migration();

        $migration->up();
        $migration->down();

        $this->assertEquals($before, $this->land($human));
    }
}
