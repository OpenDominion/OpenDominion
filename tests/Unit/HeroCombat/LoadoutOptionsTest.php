<?php

namespace OpenDominion\Tests\Unit\HeroCombat;

use OpenDominion\Helpers\HeroHelper;
use OpenDominion\HeroCombat\Content\Loadouts\HeroSkillLoadouts;
use OpenDominion\HeroCombat\Content\Loadouts\HeroLoadoutOptions;
use OpenDominion\HeroCombat\Content\Loadouts\LoadoutOption;
use OpenDominion\HeroCombat\Content\Loadouts\LoadoutSlot;
use OpenDominion\HeroCombat\Engine\Stats\Stat;
use OpenDominion\HeroCombat\Registry\CombatRegistry;
use OpenDominion\Tests\AbstractTestCase;

class LoadoutOptionsTest extends AbstractTestCase
{
    protected function registry(): CombatRegistry
    {
        return $this->app->make(CombatRegistry::class);
    }

    public function testSlotsHoldOneTechniqueOneAbilityAndTwoGear(): void
    {
        $this->assertEquals(1, LoadoutSlot::Technique->capacity());
        $this->assertEquals(1, LoadoutSlot::Ability->capacity());
        $this->assertEquals(2, LoadoutSlot::Gear->capacity());
    }

    public function testEveryTechniqueIsImplemented(): void
    {
        $techniques = $this->registry()->loadoutOptions(LoadoutSlot::Technique);

        $this->assertCount(12, $techniques);
        foreach ($techniques as $key => $option) {
            $this->assertTrue($this->registry()->hasEffect($key), "Technique {$key} has no effect class");
        }
    }

    public function testEveryAbilityIsImplementedAndIsASignatureOrOpenToEveryClass(): void
    {
        $loadouts = new HeroSkillLoadouts();
        $abilities = $this->registry()->loadoutOptions(LoadoutSlot::Ability);

        $this->assertCount(8, $abilities);
        foreach ($abilities as $key => $option) {
            $this->assertTrue($this->registry()->hasAbility($key) || $this->registry()->hasEffect($key), "Ability {$key} has no ability or effect class");
            $isSignature = $loadouts->skillFor($key) !== null || $loadouts->classFor($key) !== null;
            $expectedLevel = $isSignature ? HeroSkillLoadouts::SIGNATURE_RANK : HeroLoadoutOptions::UNIVERSAL_ABILITY_LEVEL;
            $this->assertSame($expectedLevel, $option->level, "{$key} is on the wrong level");
        }

        $universal = array_keys(array_filter($abilities, fn (LoadoutOption $option) => $loadouts->skillFor($option->key) === null && $loadouts->classFor($option->key) === null));
        $this->assertEqualsCanonicalizing(['blade_flurry', 'whirlwind'], $universal);
    }

    public function testEverySkillSignatureIsAnAbilityOrTechniqueWithTheSkillIcon(): void
    {
        $classes = $this->app->make(HeroHelper::class)->getSkills();

        foreach (HeroSkillLoadouts::SIGNATURES as $class => $key) {
            $this->assertTrue($this->registry()->hasLoadoutOption($key), "{$class} signature {$key} has no loadout option");

            $option = $this->registry()->loadoutOption($key);
            $this->assertContains($option->slot, [LoadoutSlot::Ability, LoadoutSlot::Technique]);
            $this->assertSame(HeroSkillLoadouts::SIGNATURE_RANK, $option->level, "{$key} unlocks at skill rank 5");
            $this->assertSame($classes[$class]['icon'], $option->icon, "{$key} should use the {$class} icon");
        }
    }

    public function testEveryClassSignatureIsAnAbilityOrTechniqueWithTheClassIcon(): void
    {
        $classes = $this->app->make(HeroHelper::class)->getClasses();

        foreach (HeroSkillLoadouts::CLASS_SIGNATURES as $class => $key) {
            $this->assertArrayNotHasKey($key, array_flip(HeroSkillLoadouts::SIGNATURES), "{$key} is also a skill signature");

            $option = $this->registry()->loadoutOption($key);
            $this->assertContains($option->slot, [LoadoutSlot::Ability, LoadoutSlot::Technique]);
            $this->assertSame(HeroSkillLoadouts::SIGNATURE_RANK, $option->level);
            if ($classes->has($class)) {
                $this->assertSame($classes[$class]['icon'], $option->icon, "{$key} should use the {$class} icon");
            }
        }
    }

    public function testASignatureOfARemovedClassIsOpenToNoOne(): void
    {
        $classes = $this->app->make(HeroHelper::class)->getClasses();
        $heroCalculator = $this->app->make(\OpenDominion\Calculators\Dominion\HeroCalculator::class);

        foreach (array_diff_key(HeroSkillLoadouts::CLASS_SIGNATURES, $classes->all()) as $removedClass => $key) {
            foreach ([...$classes->keys()->all(), $removedClass] as $class) {
                $hero = \OpenDominion\Models\Hero::factory()->ofClass($class)->atLevel(10)->make();
                $available = collect($heroCalculator->getAvailableLoadoutOptions($hero))->flatten()->pluck('key')->all();
                $this->assertNotContains($key, $available, "{$key} for a {$class}");
            }
        }
    }

    public function testOptionsSitOnTheirRequiredLevels(): void
    {
        $expected = [
            LoadoutSlot::Technique->value => [3, 7, HeroSkillLoadouts::SIGNATURE_RANK],
            LoadoutSlot::Ability->value => [HeroSkillLoadouts::SIGNATURE_RANK, HeroLoadoutOptions::UNIVERSAL_ABILITY_LEVEL],
            LoadoutSlot::Gear->value => [3],
        ];

        foreach ($this->registry()->loadoutOptions() as $key => $option) {
            $this->assertContains($option->level, $expected[$option->slot->value], "{$key} is on the wrong level");
        }
    }

    public function testOnlyGearHasStatsAndAName(): void
    {
        $stats = array_map(fn (Stat $stat) => $stat->value, Stat::cases());

        foreach ($this->registry()->loadoutOptions() as $key => $option) {
            if ($option->slot !== LoadoutSlot::Gear) {
                $this->assertSame([], $option->stats, "{$key} grants stats; only gear may");
                $this->assertNull($option->name, "{$key} takes its name from its effect or ability");
                continue;
            }

            $this->assertNotNull($option->name, "Gear {$key} needs a name");
            $this->assertNotEmpty($option->stats, "Gear {$key} needs stats");
            $this->assertSame([], array_diff(array_keys($option->stats), $stats), "Gear {$key} has an unknown stat");
        }
    }

    public function testOptionsCanBeListedBySlot(): void
    {
        $gear = $this->registry()->loadoutOptions(LoadoutSlot::Gear);

        $this->assertCount(6, $gear);
        $this->assertContainsOnlyInstancesOf(LoadoutOption::class, $gear);
        $this->assertArrayHasKey('greatsword', $gear);
        $this->assertArrayNotHasKey('backstab', $gear);
    }
}
