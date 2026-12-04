<?php

namespace OpenDominion\Tests\Feature;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use OpenDominion\Models\Raid;
use OpenDominion\Models\RaidObjective;
use OpenDominion\Models\RaidObjectiveTactic;
use OpenDominion\Tests\AbstractTestCase;

class RaidBonusSplitMigrationTest extends AbstractTestCase
{
    private const MIGRATION = 'app/database/migrations/2026_12_03_125416_split_hero_skill_raid_tactic_bonuses.php';

    protected RaidObjective $objective;

    protected function setUp(): void
    {
        parent::setUp();

        $round = $this->createRound();
        $raid = Raid::create([
            'round_id' => $round->id,
            'name' => 'Test Raid',
            'description' => 'Test raid description',
            'reward_resource' => 'resource_platinum',
            'reward_amount' => 10000,
            'completion_reward_resource' => 'resource_gems',
            'completion_reward_amount' => 1000,
            'start_date' => now()->subHour(),
            'end_date' => now()->addDay(),
        ]);
        $this->objective = RaidObjective::create([
            'raid_id' => $raid->id,
            'name' => 'Test Objective',
            'description' => 'Test objective description',
            'order' => 1,
            'score_required' => 1000,
            'start_date' => now()->subHour(),
            'end_date' => now()->addDay(),
        ]);
    }

    protected function migration(): Migration
    {
        return require base_path(self::MIGRATION);
    }

    protected function tactic(?array $bonuses): RaidObjectiveTactic
    {
        return RaidObjectiveTactic::create([
            'raid_objective_id' => $this->objective->id,
            'type' => 'investment',
            'name' => 'Test Tactic',
            'attributes' => ['points_awarded' => 100],
            'bonuses' => $bonuses,
        ]);
    }

    public function testOldClassBonusesBecomeSkillBonuses(): void
    {
        $tactic = $this->tactic(['hero_class' => ['infiltrator' => 1.1, 'sorcerer' => 1.2], 'race' => ['human' => 1.1]]);

        $this->migration()->up();

        $this->assertEquals(
            ['hero_skill' => ['infiltrator' => 1.1, 'sorcerer' => 1.2], 'race' => ['human' => 1.1]],
            $tactic->fresh()->bonuses
        );
    }

    public function testScionStaysAClassBonusAndScholarBecomesSteward(): void
    {
        $tactic = $this->tactic(['hero_class' => ['scholar' => 1.1, 'scion' => 1.2, 'engineer' => 1.3]]);

        $this->migration()->up();

        $this->assertEquals(
            ['hero_class' => ['scion' => 1.2], 'hero_skill' => ['steward' => 1.1, 'engineer' => 1.3]],
            $tactic->fresh()->bonuses
        );
    }

    public function testRollbackRestoresTheScholarKey(): void
    {
        $tactic = $this->tactic(['hero_class' => ['scholar' => 1.1, 'scion' => 1.2, 'engineer' => 1.3]]);
        $migration = $this->migration();

        $migration->up();
        $migration->down();

        $this->assertEqualsCanonicalizing(['scholar' => 1.1, 'scion' => 1.2, 'engineer' => 1.3], $tactic->fresh()->bonuses['hero_class']);
    }

    public function testTacticsWithoutHeroBonusesAreUntouched(): void
    {
        $raceOnly = $this->tactic(['race' => ['dwarf' => 1.2]]);
        $none = $this->tactic(null);
        $before = DB::table('raid_objective_tactics')->whereIn('id', [$raceOnly->id, $none->id])->pluck('bonuses', 'id');

        $this->migration()->up();

        $after = DB::table('raid_objective_tactics')->whereIn('id', [$raceOnly->id, $none->id])->pluck('bonuses', 'id');
        $this->assertEquals($before, $after);
    }

    public function testRunningTwiceChangesNothingMore(): void
    {
        $tactic = $this->tactic(['hero_class' => ['scion' => 1.2, 'healer' => 1.1]]);

        $this->migration()->up();
        $once = $tactic->fresh()->bonuses;
        $this->migration()->up();

        $this->assertEquals($once, $tactic->fresh()->bonuses);
    }

    public function testRollbackRestoresTheOldShape(): void
    {
        $original = ['hero_class' => ['scion' => 1.2, 'healer' => 1.1], 'tech' => ['tech_13_1' => 1.15]];
        $tactic = $this->tactic($original);

        $this->migration()->up();
        $this->migration()->down();

        $this->assertEquals($original, $tactic->fresh()->bonuses);
    }
}
