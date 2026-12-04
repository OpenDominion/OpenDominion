<?php

namespace OpenDominion\Tests\Feature;

use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use OpenDominion\Models\Hero;
use OpenDominion\Models\HeroUpgrade;
use OpenDominion\Models\Round;
use OpenDominion\Tests\AbstractTestCase;

class HeroClassConversionMigrationTest extends AbstractTestCase
{
    private const MIGRATION = 'app/database/migrations/2026_12_03_041130_convert_hero_classes_to_skills.php';

    protected Round $endedRound;

    protected Round $activeRound;

    protected function setUp(): void
    {
        parent::setUp();

        if (!Schema::hasColumn('heroes', 'skill')) {
            $this->markTestSkipped('The old hero columns were dropped by 2026_12_03_141703_drop_old_hero_skill_columns; roll it back to run the conversion tests.');
        }

        $this->endedRound = $this->createRound('-60 days', '-10 days');
        $this->activeRound = $this->createRound('-5 days', '+40 days');
    }

    protected function migration(): Migration
    {
        return require base_path(self::MIGRATION);
    }

    /**
     * @param string[] $upgradeKeys
     */
    protected function createOldHero(Round $round, string $skill, float $experience, array $skillData = [], array $upgradeKeys = []): Hero
    {
        $dominion = $this->createDominion($this->createUser(), $round);
        $hero = Hero::factory()->ownedBy($dominion)->create(['experience' => $experience]);
        DB::table('heroes')->where('id', $hero->id)->update([
            'skill' => $skill,
            'skill_data' => json_encode($skillData),
        ]);

        foreach ($upgradeKeys as $upgradeKey) {
            $hero->upgrades()->attach(HeroUpgrade::where('key', $upgradeKey)->firstOrFail()->id);
        }

        return $hero;
    }

    /**
     * @return array<string, array{key: string, experience: float}>
     */
    protected function skillData(array $experienceBySkill): array
    {
        return collect($experienceBySkill)
            ->map(fn (float $experience, string $key) => ['key' => $key, 'level' => 0, 'experience' => $experience])
            ->all();
    }

    /**
     * MySQL stores JSON object keys in its own order, so ranks are compared by key.
     *
     * @param array<string, int> $expected
     */
    protected function assertSkills(array $expected, Hero $hero): void
    {
        $actual = $hero->fresh()->skills;
        ksort($expected);
        ksort($actual);

        $this->assertSame($expected, $actual);
    }

    public function testDoctrineDecidesTheClassOfABasicHero(): void
    {
        $vanguard = $this->createOldHero($this->endedRound, 'alchemist', 2300, [], ['lead_from_the_front']);
        $shadow = $this->createOldHero($this->endedRound, 'infiltrator', 2300, [], ['lead_from_the_shadows', 'spyglass']);
        $champion = $this->createOldHero($this->endedRound, 'farmer', 2300, [], ['spyglass']);

        $this->migration()->up();

        $this->assertSame('vanguard', $vanguard->fresh()->class);
        $this->assertSame('shadow', $shadow->fresh()->class);
        $this->assertSame('champion', $champion->fresh()->class);
    }

    public function testScionKeepsItsClassAndScholarFollowsItsDoctrine(): void
    {
        $scion = $this->createOldHero($this->endedRound, 'scion', 2300, [], ['lead_from_the_front']);
        $scholar = $this->createOldHero($this->endedRound, 'scholar', 2300, [], ['lead_from_the_shadows']);

        $this->migration()->up();

        $this->assertSame('scion', $scion->fresh()->class);
        $this->assertSame('shadow', $scholar->fresh()->class, 'Scholar is no longer a class, so its doctrine decides');
    }

    public function testEveryClassPlayedBecomesASkillRankedByItsLevel(): void
    {
        $hero = $this->createOldHero($this->endedRound, 'alchemist', 2300, $this->skillData([
            'alchemist' => 1200,
            'farmer' => 1750,
            'healer' => 150,
        ]));

        $this->migration()->up();

        $this->assertSkills(['alchemist' => 5, 'farmer' => 4], $hero);
    }

    public function testOldScholarAndScionSkillsBecomeStewardAndCartographer(): void
    {
        $hero = $this->createOldHero($this->endedRound, 'scion', 3500, $this->skillData([
            'scholar' => 2900,
            'blacksmith' => 700,
        ]));

        $this->migration()->up();

        $this->assertSkills(['blacksmith' => 2, 'cartographer' => 7, 'steward' => 6], $hero);
    }

    public function testSkillRankIsCappedAtTen(): void
    {
        $hero = $this->createOldHero($this->endedRound, 'sorcerer', 10000, $this->skillData(['engineer' => 7500]));

        $this->migration()->up();

        $this->assertSkills(['engineer' => 10, 'sorcerer' => 10], $hero);
    }

    public function testHeroExperienceIsUnchanged(): void
    {
        $hero = $this->createOldHero($this->endedRound, 'architect', 4321.5);

        $this->migration()->up();

        $this->assertEquals(4321.5, $hero->fresh()->experience);
    }

    public function testHeroInAnUnfinishedRoundStartsWithNoRanks(): void
    {
        $hero = $this->createOldHero($this->activeRound, 'alchemist', 2300, $this->skillData(['farmer' => 1750]), ['lead_from_the_front']);

        $this->migration()->up();

        $converted = $hero->fresh();
        $this->assertSame('vanguard', $converted->class);
        $this->assertSame([], $converted->skills);
    }

    public function testEachChunkIsWrittenInOneTransaction(): void
    {
        $heroes = collect(['alchemist', 'farmer', 'infiltrator'])
            ->map(fn (string $skill) => $this->createOldHero($this->endedRound, $skill, 2300));

        $transactions = 0;
        Event::listen(TransactionBeginning::class, function () use (&$transactions) {
            $transactions++;
        });

        $this->migration()->up();

        $this->assertSame(1, $transactions);
        foreach ($heroes as $hero) {
            $this->assertSame('champion', $hero->fresh()->class);
        }
    }

    public function testRollbackClearsTheNewColumnsAndKeepsTheOldOnes(): void
    {
        $hero = $this->createOldHero($this->endedRound, 'alchemist', 2300, [], ['lead_from_the_front']);

        $migration = $this->migration();
        $migration->up();
        $migration->down();

        $rolledBack = $hero->fresh();
        $this->assertNull($rolledBack->class);
        $this->assertNull($rolledBack->skills);
        $this->assertSame('alchemist', DB::table('heroes')->where('id', $hero->id)->value('skill'));
    }
}
