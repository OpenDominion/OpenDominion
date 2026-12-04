<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use OpenDominion\Calculators\Dominion\HeroCalculator;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\Hero;

/**
 * @extends Factory<Hero>
 */
class HeroFactory extends Factory
{
    protected $model = Hero::class;

    public function definition(): array
    {
        return [
            'name' => ucfirst($this->faker->word()),
            'class' => 'vanguard',
            'skills' => [],
            'experience' => 0,
        ];
    }

    /**
     * The hero of the given dominion.
     */
    public function ownedBy(Dominion $dominion): static
    {
        return $this->state(fn () => ['dominion_id' => $dominion->id]);
    }

    /**
     * Enough experience for the given hero level.
     */
    public function atLevel(int $level): static
    {
        $experience = app(HeroCalculator::class)->getExperienceLevels()->firstWhere('level', $level)['xp'];

        return $this->state(fn () => ['experience' => $experience]);
    }

    public function ofClass(string $class): static
    {
        return $this->state(fn () => ['class' => $class]);
    }

    /**
     * Skill ranks, keyed by skill.
     *
     * @param array<string, int> $skills
     */
    public function withSkills(array $skills): static
    {
        return $this->state(fn () => ['skills' => $skills]);
    }
}
