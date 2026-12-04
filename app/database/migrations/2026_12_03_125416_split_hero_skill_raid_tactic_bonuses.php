<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Raid tactic bonuses keyed "hero_class" were written for the old hero classes, which are now
 * skills. Those entries move to "hero_skill", which applies to any skill the hero has ranked.
 * Scion is a class in the new model, so its entries stay under "hero_class", which applies to
 * the hero's current class. The old Scholar class's bonus became the Steward skill.
 *
 * The keys are copied here so later changes to the game can't change what this migration does.
 */
return new class extends Migration {
    private const CLASS_KEYS = ['scion'];

    private const RENAMED_SKILLS = ['scholar' => 'steward'];

    public function up(): void
    {
        $this->rewriteBonuses(function (array $bonuses): array {
            if (!isset($bonuses['hero_class']) || !is_array($bonuses['hero_class'])) {
                return $bonuses;
            }

            $classBonuses = array_intersect_key($bonuses['hero_class'], array_flip(self::CLASS_KEYS));
            $skillBonuses = $this->renameKeys(array_diff_key($bonuses['hero_class'], $classBonuses), self::RENAMED_SKILLS);

            unset($bonuses['hero_class']);
            if ($skillBonuses !== []) {
                $bonuses['hero_skill'] = ($bonuses['hero_skill'] ?? []) + $skillBonuses;
            }
            if ($classBonuses !== []) {
                $bonuses['hero_class'] = $classBonuses;
            }

            return $bonuses;
        });
    }

    public function down(): void
    {
        $this->rewriteBonuses(function (array $bonuses): array {
            if (!isset($bonuses['hero_skill']) || !is_array($bonuses['hero_skill'])) {
                return $bonuses;
            }

            $bonuses['hero_class'] = ($bonuses['hero_class'] ?? []) + $this->renameKeys($bonuses['hero_skill'], array_flip(self::RENAMED_SKILLS));
            unset($bonuses['hero_skill']);

            return $bonuses;
        });
    }

    /**
     * @param array<string, float> $bonuses
     * @param array<string, string> $renames
     * @return array<string, float>
     */
    private function renameKeys(array $bonuses, array $renames): array
    {
        $renamed = [];
        foreach ($bonuses as $key => $multiplier) {
            $renamed[$renames[$key] ?? $key] = $multiplier;
        }

        return $renamed;
    }

    /**
     * @param callable(array): array $rewrite
     */
    private function rewriteBonuses(callable $rewrite): void
    {
        DB::table('raid_objective_tactics')
            ->whereNotNull('bonuses')
            ->orderBy('id')
            ->chunkById(500, function ($tactics) use ($rewrite) {
                DB::transaction(function () use ($tactics, $rewrite) {
                    foreach ($tactics as $tactic) {
                        $bonuses = json_decode($tactic->bonuses, true);
                        if (!is_array($bonuses)) {
                            continue;
                        }

                        $rewritten = $rewrite($bonuses);
                        if ($rewritten !== $bonuses) {
                            DB::table('raid_objective_tactics')
                                ->where('id', $tactic->id)
                                ->update(['bonuses' => json_encode($rewritten)]);
                        }
                    }
                });
            });
    }
};
