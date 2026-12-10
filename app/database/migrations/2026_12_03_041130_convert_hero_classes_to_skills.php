<?php

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Converts every hero to classes and skills:
 *
 * - Class: an old Scion stays a Scion; otherwise (old Scholars included, as Scholar is no longer
 *   a class) Lead from the Front makes a Vanguard, Lead from the Shadows a Shadow, and no
 *   doctrine a Champion.
 * - Skills: the active old class, and every class in its history, becomes a skill whose rank is
 *   the level of its experience, capped at 10. Old Scholar and Scion skills become Steward and
 *   Cartographer. These ranks are for display only and needn't add up to a valid Renown total.
 * - Heroes in a round that hasn't ended start with no ranks, so their Renown is valid.
 * - Renown: 1,000 per level of the hero's experience, as if it had levelled without shrines.
 *
 * Each chunk of heroes is written in one transaction, so there is one commit per chunk rather
 * than one per hero.
 *
 * Hero experience is kept, so displayed levels don't change. Rollback only clears the new columns;
 * the old ones are dropped by 2026_12_03_141703_drop_old_hero_skill_columns, so once that has run,
 * the old data comes back only from a backup.
 *
 * The experience table and keys are copied here so later changes to the game can't change
 * what this migration does.
 */
return new class extends Migration {
    private const EXPERIENCE_LEVELS = [
        0 => 0,
        1 => 200,
        2 => 700,
        3 => 1200,
        4 => 1750,
        5 => 2300,
        6 => 2900,
        7 => 3500,
        8 => 4250,
        9 => 5000,
        10 => 6000,
        11 => 7500,
        12 => 10000,
    ];

    private const MAX_SKILL_RANK = 10;

    private const RENOWN_PER_LEVEL = 1000;

    private const ADVANCED_CLASSES = ['scion'];

    private const RENAMED_SKILLS = ['scholar' => 'steward', 'scion' => 'cartographer'];

    private const DOCTRINE_CLASSES = [
        'lead_from_the_front' => 'vanguard',
        'lead_from_the_shadows' => 'shadow',
    ];

    private const DEFAULT_CLASS = 'champion';

    public function up(): void
    {
        $doctrineByHero = DB::table('hero_hero_upgrades')
            ->join('hero_upgrades', 'hero_upgrades.id', '=', 'hero_hero_upgrades.hero_upgrade_id')
            ->whereIn('hero_upgrades.key', array_keys(self::DOCTRINE_CLASSES))
            ->pluck('hero_upgrades.key', 'hero_hero_upgrades.hero_id');

        DB::table('heroes')
            ->join('dominions', 'dominions.id', '=', 'heroes.dominion_id')
            ->join('rounds', 'rounds.id', '=', 'dominions.round_id')
            ->select(['heroes.id', 'heroes.skill', 'heroes.experience', 'heroes.skill_data', 'rounds.end_date'])
            ->orderBy('heroes.id')
            ->chunkById(500, function ($heroes) use ($doctrineByHero) {
                DB::transaction(function () use ($heroes, $doctrineByHero) {
                    foreach ($heroes as $hero) {
                        $roundEnded = $hero->end_date !== null && Carbon::parse($hero->end_date)->isPast();

                        DB::table('heroes')->where('id', $hero->id)->update([
                            'class' => $this->classFor($hero->skill, $doctrineByHero[$hero->id] ?? null),
                            'skills' => json_encode($roundEnded ? $this->skillsFor($hero) : []),
                            'renown' => $this->levelFor((float) $hero->experience) * self::RENOWN_PER_LEVEL,
                        ]);
                    }
                });
            }, 'heroes.id', 'id');
    }

    public function down(): void
    {
        DB::table('heroes')->update(['class' => null, 'skills' => null, 'renown' => 0]);
    }

    private function classFor(?string $oldClass, ?string $doctrine): string
    {
        if (in_array($oldClass, self::ADVANCED_CLASSES, true)) {
            return $oldClass;
        }

        return self::DOCTRINE_CLASSES[$doctrine] ?? self::DEFAULT_CLASS;
    }

    /**
     * @return array<string, int> skill key => rank
     */
    private function skillsFor(object $hero): array
    {
        $experienceBySkill = [];

        foreach (json_decode($hero->skill_data ?? '[]', true) ?: [] as $entry) {
            $key = $entry['key'] ?? null;
            if ($key !== null && $key !== $hero->skill) {
                $experienceBySkill[$key] = (float) ($entry['experience'] ?? 0);
            }
        }

        if ($hero->skill !== null) {
            $experienceBySkill[$hero->skill] = (float) $hero->experience;
        }

        $skills = [];
        foreach ($experienceBySkill as $key => $experience) {
            $rank = min($this->levelFor($experience), self::MAX_SKILL_RANK);
            if ($rank > 0) {
                $skills[self::RENAMED_SKILLS[$key] ?? $key] = $rank;
            }
        }

        return $skills;
    }

    private function levelFor(float $experience): int
    {
        $level = 0;
        foreach (self::EXPERIENCE_LEVELS as $candidate => $threshold) {
            if ($experience >= $threshold) {
                $level = $candidate;
            }
        }

        return $level;
    }
};
