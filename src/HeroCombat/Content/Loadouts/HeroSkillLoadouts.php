<?php

namespace OpenDominion\HeroCombat\Content\Loadouts;

/**
 * The basic actions every hero brings to battle, and the signatures: the ability or technique
 * a hero can equip once a skill reaches SIGNATURE_RANK, or a class's at that hero level.
 */
class HeroSkillLoadouts
{
    public const BASIC_ABILITIES = ['attack', 'defend', 'focus', 'counter', 'recover'];

    /**
     * Skill rank needed before its signature can be equipped. A class signature needs this
     * hero level instead.
     */
    public const SIGNATURE_RANK = 5;

    /**
     * Abilities that replace a basic ability when granted.
     *
     * @var array<string, string>
     */
    public const REPLACES = [
    ];

    /**
     * Each skill's signature ability or technique.
     *
     * @var array<string, string>
     */
    public const SIGNATURES = [
        'alchemist' => 'volatile_mixture',
        'architect' => 'fortify',
        'blacksmith' => 'forge',
        'engineer' => 'caltrops',
        'farmer' => 'hardiness',
        'healer' => 'mending',
        'infiltrator' => 'shadow_strike',
        'sorcerer' => 'channeling',
    ];

    /**
     * Each class's signature, open to a hero of that class.
     *
     * @var array<string, string>
     */
    public const CLASS_SIGNATURES = [
        'scholar' => 'combat_analysis',
    ];

    /**
     * The skill whose signature this is, or null if it isn't tied to a skill.
     */
    public function skillFor(string $key): ?string
    {
        $skill = array_search($key, self::SIGNATURES, true);

        return $skill === false ? null : $skill;
    }

    /**
     * The class whose signature this is, or null if it isn't tied to a class.
     */
    public function classFor(string $key): ?string
    {
        $class = array_search($key, self::CLASS_SIGNATURES, true);

        return $class === false ? null : $class;
    }

    /**
     * Adds abilities, removing any basic ability they replace.
     *
     * @param string[] $abilities
     * @param string[] $grants
     * @return string[]
     */
    public function withGrants(array $abilities, array $grants): array
    {
        foreach ($grants as $grant) {
            if (isset(self::REPLACES[$grant])) {
                $abilities = array_values(array_filter($abilities, fn ($a) => $a !== self::REPLACES[$grant]));
            }
            if (!in_array($grant, $abilities, true)) {
                $abilities[] = $grant;
            }
        }

        return $abilities;
    }
}
