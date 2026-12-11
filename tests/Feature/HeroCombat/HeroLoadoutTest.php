<?php

namespace OpenDominion\Tests\Feature\HeroCombat;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use OpenDominion\Calculators\Dominion\HeroCalculator;
use OpenDominion\Exceptions\GameException;
use OpenDominion\Helpers\HeroHelper;
use OpenDominion\Helpers\NotificationHelper;
use OpenDominion\HeroCombat\Content\Loadouts\HeroSkillLoadouts;
use OpenDominion\HeroCombat\Content\Loadouts\LoadoutOption;
use OpenDominion\HeroCombat\Content\Loadouts\LoadoutSlot;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\Hero;
use OpenDominion\Models\Race;
use OpenDominion\Models\Round;
use OpenDominion\Notifications\WebNotification;
use OpenDominion\Services\Dominion\Actions\HeroActionService;
use OpenDominion\Tests\AbstractBrowserKitTestCase;
use OpenDominion\Tests\Traits\EnablesFullHeroProgression;

class HeroLoadoutTest extends AbstractBrowserKitTestCase
{
    use DatabaseTransactions;
    use EnablesFullHeroProgression;

    protected Round $round;

    protected HeroActionService $heroActionService;

    protected HeroCalculator $heroCalculator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enableFullHeroProgression();

        $this->round = $this->createRound('-3 days midnight');
        $this->heroActionService = $this->app->make(HeroActionService::class);
        $this->heroCalculator = $this->app->make(HeroCalculator::class);
    }

    /**
     * @param array<string, array<string, mixed>> $classData
     */
    /**
     * A hero at this experience. Without explicit skill ranks, the given skill is ranked as high
     * as the hero's level allows.
     *
     * @param array<string, int>|null $skills
     */
    protected function dominionWithHero(float $experience, string $skill = 'blacksmith', ?array $skills = null): Dominion
    {
        $dominion = $this->createDominionWithLegacyStats($this->createUser(), $this->round, Race::where('name', 'Human')->firstOrFail());

        $level = (int) $this->heroCalculator->getExperienceLevel($experience);
        $skills ??= $level > 0 ? [$skill => min($level, HeroCalculator::MAX_SKILL_RANK)] : [];

        Hero::factory()->ownedBy($dominion)->withSkills($skills)->create([
            'name' => 'Loadout Hero',
            'experience' => $experience,
        ]);

        return $dominion->refresh();
    }

    /**
     * @return string[]
     */
    protected function availableKeys(Hero $hero, LoadoutSlot $slot): array
    {
        return array_keys($this->heroCalculator->getAvailableLoadoutOptions($hero, $slot));
    }

    /**
     * @return string[]
     */
    protected function equippedKeys(Hero $hero, LoadoutSlot $slot): array
    {
        return array_map(fn (LoadoutOption $option) => $option->key, $this->heroCalculator->getLoadout($hero)[$slot->value]);
    }

    public function testTechniquesOpenAtLevelsThreeAndSeven(): void
    {
        $this->assertSame([], $this->availableKeys($this->dominionWithHero($this->xpForLevel(2))->hero, LoadoutSlot::Technique), 'Level 2');

        $levelThree = $this->availableKeys($this->dominionWithHero($this->xpForLevel(3))->hero, LoadoutSlot::Technique);
        $this->assertCount(5, $levelThree);
        $this->assertContains('backstab', $levelThree);
        $this->assertNotContains('riposte', $levelThree);

        $this->assertCount(5, $this->availableKeys($this->dominionWithHero($this->xpForLevel(6))->hero, LoadoutSlot::Technique), 'Level 6');

        $levelSeven = $this->availableKeys($this->dominionWithHero($this->xpForLevel(7))->hero, LoadoutSlot::Technique);
        $this->assertCount(9, $levelSeven);
        $this->assertContains('riposte', $levelSeven);
    }

    public function testGearOpensAtLevelThree(): void
    {
        $this->assertSame([], $this->availableKeys($this->dominionWithHero($this->xpForLevel(2))->hero, LoadoutSlot::Gear), 'Level 2');
        $this->assertCount(6, $this->availableKeys($this->dominionWithHero($this->xpForLevel(3))->hero, LoadoutSlot::Gear));
    }

    public function testClassAbilitiesOpenAtClassLevelFiveWithoutAHeroLevelRequirement(): void
    {
        $this->assertSame([], $this->availableKeys($this->dominionWithHero($this->xpForLevel(4))->hero, LoadoutSlot::Ability), 'Level 4');
        $this->assertEqualsCanonicalizing(['forge', 'blade_flurry', 'whirlwind'], $this->availableKeys($this->dominionWithHero($this->xpForLevel(5))->hero, LoadoutSlot::Ability), 'Only the class played, plus the abilities open to every class');
    }

    public function testHealersAndSorcerersUnlockTheirTechniqueAtClassLevelFive(): void
    {
        $this->assertNotContains('mending', $this->availableKeys($this->dominionWithHero($this->xpForLevel(4), 'healer')->hero, LoadoutSlot::Technique), 'Healer level 4');
        $this->assertContains('mending', $this->availableKeys($this->dominionWithHero($this->xpForLevel(5), 'healer')->hero, LoadoutSlot::Technique));
        $this->assertContains('channeling', $this->availableKeys($this->dominionWithHero($this->xpForLevel(5), 'sorcerer')->hero, LoadoutSlot::Technique));

        $blacksmith = $this->availableKeys($this->dominionWithHero($this->xpForLevel(9))->hero, LoadoutSlot::Technique);
        $this->assertNotContains('mending', $blacksmith, 'Only for Healers');
        $this->assertNotContains('channeling', $blacksmith, 'Only for Sorcerers');
    }

    public function testEveryClassCanEquipBladeFlurryAndWhirlwindAtLevelFive(): void
    {
        foreach (array_keys(HeroSkillLoadouts::SIGNATURES) as $class) {
            $this->assertSame([], $this->availableKeys($this->dominionWithHero($this->xpForLevel(4), $class)->hero, LoadoutSlot::Ability), "{$class} at level 4");

            $available = $this->availableKeys($this->dominionWithHero($this->xpForLevel(5), $class)->hero, LoadoutSlot::Ability);
            $this->assertContains('blade_flurry', $available, $class);
            $this->assertContains('whirlwind', $available, $class);
        }
    }

    public function testSignaturesOpenForEverySkillAtRankFive(): void
    {
        $hero = $this->dominionWithHero($this->xpForLevel(9), 'blacksmith', ['blacksmith' => 5, 'farmer' => 5, 'alchemist' => 4])->hero;

        $this->assertEqualsCanonicalizing(['forge', 'blade_flurry', 'whirlwind'], $this->availableKeys($hero, LoadoutSlot::Ability));
        $this->assertContains('hardiness', $this->availableKeys($hero, LoadoutSlot::Technique), 'Farmer rank 5');
        $this->assertNotContains('volatile_mixture', $this->availableKeys($hero, LoadoutSlot::Ability), 'Alchemist rank 4');
    }

    public function testRankingUpASkillKeepsTheLoadout(): void
    {
        $dominion = $this->dominionWithHero($this->xpForLevel(12));
        $this->heroActionService->updateLoadout($dominion, 'riposte', 'forge', ['greatsword', 'hooded_cloak']);

        $this->heroActionService->rankUpSkill($dominion->refresh(), 'farmer');

        $hero = $dominion->refresh()->hero;
        $this->assertEquals(1, $hero->skills['farmer']);
        $this->assertEquals(['riposte'], $this->equippedKeys($hero, LoadoutSlot::Technique));
        $this->assertEquals(['forge'], $this->equippedKeys($hero, LoadoutSlot::Ability));
        $this->assertEquals(['greatsword', 'hooded_cloak'], $this->equippedKeys($hero, LoadoutSlot::Gear));
    }

    public function testUpdatingTheLoadoutStoresEverySlot(): void
    {
        $dominion = $this->dominionWithHero($this->xpForLevel(12));

        $result = $this->heroActionService->updateLoadout($dominion, 'backstab', 'forge', ['greatsword', 'hooded_cloak']);

        $this->assertEquals('Your combat loadout has been updated.', $result['message']);
        $this->assertEquals(
            ['technique' => 'backstab', 'ability' => 'forge', 'gear' => ['greatsword', 'hooded_cloak']],
            $dominion->hero->fresh()->loadout
        );
    }

    public function testSlotsCanBeClearedAndSwappedFreely(): void
    {
        $dominion = $this->dominionWithHero($this->xpForLevel(12));
        $this->heroActionService->updateLoadout($dominion, 'backstab', 'forge', ['greatsword', 'hooded_cloak']);

        $this->heroActionService->updateLoadout($dominion->refresh(), 'feint', '', []);
        $this->heroActionService->updateLoadout($dominion->refresh(), 'riposte', null, ['crystal_wand']);

        $this->assertEquals(
            ['technique' => 'riposte', 'ability' => null, 'gear' => ['crystal_wand']],
            $dominion->hero->fresh()->loadout
        );
    }

    public function testCannotEquipOptionsAboveTheHerosLevel(): void
    {
        $dominion = $this->dominionWithHero($this->xpForLevel(6)); // Level 6

        $this->expectException(GameException::class);
        $this->heroActionService->updateLoadout($dominion, 'riposte', null, []);
    }

    public function testCannotEquipAnotherClassesAbility(): void
    {
        $dominion = $this->dominionWithHero($this->xpForLevel(9));

        $this->expectException(GameException::class);
        $this->heroActionService->updateLoadout($dominion, null, 'shadow_strike', []);
    }

    public function testCannotEquipAnOptionInTheWrongSlot(): void
    {
        $dominion = $this->dominionWithHero($this->xpForLevel(9));

        $this->expectException(GameException::class);
        $this->heroActionService->updateLoadout($dominion, 'greatsword', null, []);
    }

    public function testCannotEquipUnknownOptions(): void
    {
        $dominion = $this->dominionWithHero($this->xpForLevel(9));

        $this->expectException(GameException::class);
        $this->heroActionService->updateLoadout($dominion, 'overpower', null, []);
    }

    public function testCannotEquipTwoOfTheSamePieceOfGear(): void
    {
        $dominion = $this->dominionWithHero($this->xpForLevel(12));

        $this->expectException(GameException::class);
        $this->expectExceptionMessage('one of each piece of gear');
        $this->heroActionService->updateLoadout($dominion, null, null, ['greatsword', 'greatsword']);
    }

    public function testCannotBringThreePiecesOfGear(): void
    {
        $dominion = $this->dominionWithHero($this->xpForLevel(12));

        $this->expectException(GameException::class);
        $this->expectExceptionMessage('2 pieces of gear');
        $this->heroActionService->updateLoadout($dominion, null, null, ['greatsword', 'swordbreaker', 'hooded_cloak']);
    }

    public function testTheSecondPieceOfGearOpensAtLevelSeven(): void
    {
        $dominion = $this->dominionWithHero($this->xpForLevel(6)); // Level 6

        try {
            $this->heroActionService->updateLoadout($dominion, null, null, ['greatsword', 'hooded_cloak']);
            $this->fail('A level 6 hero brings one piece of gear');
        } catch (GameException) {
            $this->assertNull($dominion->hero->fresh()->loadout);
        }

        $dominion->hero->update(['experience' => $this->xpForLevel(7)]);
        $this->heroActionService->updateLoadout($dominion->refresh(), null, null, ['greatsword', 'hooded_cloak']);
        $this->assertEquals(['greatsword', 'hooded_cloak'], $this->equippedKeys($dominion->hero->fresh(), LoadoutSlot::Gear));
    }

    public function testGearCannotTakeEvasionBelowZero(): void
    {
        $dominion = $this->dominionWithHero($this->xpForLevel(12));

        $this->expectException(GameException::class);
        $this->heroActionService->updateLoadout($dominion, null, null, ['greatsword', 'plate_armor']);
    }

    public function testAStoredLoadoutThatTakesEvasionBelowZeroKeepsOnlyTheFirstPiece(): void
    {
        $hero = $this->dominionWithHero($this->xpForLevel(12))->hero;
        $hero->loadout = ['gear' => ['greatsword', 'plate_armor']];

        $this->assertEquals(['greatsword'], $this->equippedKeys($hero, LoadoutSlot::Gear));
    }

    public function testRejectedChangesLeaveTheLoadoutAlone(): void
    {
        $dominion = $this->dominionWithHero($this->xpForLevel(9));
        $this->heroActionService->updateLoadout($dominion, 'backstab', null, []);

        try {
            $this->heroActionService->updateLoadout($dominion->refresh(), 'feint', null, ['greatsword', 'greatsword']);
            $this->fail('Duplicate gear should be rejected');
        } catch (GameException) {
            $this->assertEquals('backstab', $dominion->hero->fresh()->loadout['technique']);
        }
    }

    public function testLockedDominionsCannotChangeTheLoadout(): void
    {
        $dominion = $this->dominionWithHero($this->xpForLevel(9));
        $dominion->locked_at = now();
        $dominion->save();

        $this->expectException(GameException::class);
        $this->heroActionService->updateLoadout($dominion->refresh(), 'backstab', null, []);
    }

    public function testDominionsWithoutAHeroCannotSetALoadout(): void
    {
        $dominion = $this->createDominionWithLegacyStats($this->createUser(), $this->round, Race::where('name', 'Human')->firstOrFail());

        $this->expectException(GameException::class);
        $this->heroActionService->updateLoadout($dominion, 'backstab', null, []);
    }

    public function testStoredOptionsTheHeroCannotUseAreIgnored(): void
    {
        $hero = $this->dominionWithHero($this->xpForLevel(2))->hero;
        $hero->loadout = ['technique' => 'overpower', 'ability' => 'hardiness', 'gear' => ['greatsword']];

        $this->assertSame([], $this->equippedKeys($hero, LoadoutSlot::Technique));
        $this->assertSame([], $this->equippedKeys($hero, LoadoutSlot::Ability));
        $this->assertSame([], $this->equippedKeys($hero, LoadoutSlot::Gear));
        $this->assertEquals($this->heroCalculator->getBaseCombatStats(2), $this->heroCalculator->getHeroCombatStats($hero));
    }

    public function testBothPiecesOfGearChangeCombatStats(): void
    {
        $hero = $this->dominionWithHero($this->xpForLevel(12))->hero;
        $base = $this->heroCalculator->getBaseCombatStats(12);

        $hero->loadout = ['gear' => ['greatsword', 'swordbreaker']];
        $stats = $this->heroCalculator->getHeroCombatStats($hero);

        $this->assertEquals($base['attack'] + 2, $stats['attack']);
        $this->assertEquals($base['evasion'] - 10, $stats['evasion']);
        $this->assertEquals($base['counter'] + 6, $stats['counter']);
        $this->assertEquals(['attack' => 2, 'evasion' => -10, 'counter' => 6], $this->heroCalculator->getLoadoutStatBonuses($hero));
    }

    public function testEmptySlotCountOnlyIncludesSlotsTheHeroCanFill(): void
    {
        $this->assertEquals(0, $this->heroCalculator->getEmptyLoadoutSlotCount(null));
        $this->assertEquals(0, $this->heroCalculator->getEmptyLoadoutSlotCount($this->dominionWithHero($this->xpForLevel(2))->hero), 'Level 2');
        $this->assertEquals(2, $this->heroCalculator->getEmptyLoadoutSlotCount($this->dominionWithHero($this->xpForLevel(3))->hero), 'Level 3: technique, one gear');
        $this->assertEquals(3, $this->heroCalculator->getEmptyLoadoutSlotCount($this->dominionWithHero($this->xpForLevel(5))->hero), 'Level 5: technique, ability, one gear');
        $this->assertEquals(4, $this->heroCalculator->getEmptyLoadoutSlotCount($this->dominionWithHero($this->xpForLevel(7))->hero), 'Level 7: everything');
    }

    public function testFillingSlotsReducesTheEmptySlotCount(): void
    {
        $hero = $this->dominionWithHero($this->xpForLevel(5))->hero;

        $hero->loadout = ['technique' => 'backstab', 'gear' => ['greatsword']];
        $this->assertEquals(1, $this->heroCalculator->getEmptyLoadoutSlotCount($hero));

        $hero->loadout = ['technique' => 'backstab', 'ability' => 'forge', 'gear' => ['greatsword']];
        $this->assertEquals(0, $this->heroCalculator->getEmptyLoadoutSlotCount($hero), 'One gear slot at level 5');
    }

    public function testNewLoadoutSlotsFollowEachRequirement(): void
    {
        $hero = $this->dominionWithHero($this->xpForLevel(9))->hero;

        $hero->experience = $this->xpForLevel(3);
        $this->assertEquals(['technique', 'gear'], $this->heroCalculator->getNewLoadoutSlots($hero, $this->xpForLevel(2)));

        $hero->experience = $this->xpForLevel(5);
        $this->assertEquals(['ability'], $this->heroCalculator->getNewLoadoutSlots($hero, $this->xpForLevel(4)));

        $hero->experience = $this->xpForLevel(7);
        $this->assertEquals(['technique', 'gear'], $this->heroCalculator->getNewLoadoutSlots($hero, $this->xpForLevel(6)), 'Technique II and the second gear slot');

        $hero->experience = $this->xpForLevel(9);
        $this->assertSame([], $this->heroCalculator->getNewLoadoutSlots($hero, $this->xpForLevel(8)));

        $hero->experience = $this->xpForLevel(4);
        $this->assertSame([], $this->heroCalculator->getNewLoadoutSlots($hero, $this->xpForLevel(3)));
    }

    public function testSignaturesNeedRankFiveEvenOnAHighLevelHero(): void
    {
        $hero = $this->dominionWithHero($this->xpForLevel(9), 'alchemist', ['alchemist' => 4, 'blacksmith' => 5])->hero;

        $abilities = $this->availableKeys($hero, LoadoutSlot::Ability);
        $this->assertContains('forge', $abilities);
        $this->assertNotContains('volatile_mixture', $abilities);
    }

    public function testLevelUpNotificationMentionsNewCombatOptions(): void
    {
        $dominion = $this->dominionWithHero($this->xpForLevel(2));
        $hero = $dominion->hero;

        $hero->experience = $this->xpForLevel(3);
        $hero->save();

        Notification::assertSentTo($dominion, WebNotification::class, function (WebNotification $notification) use ($dominion) {
            $data = $notification->toArray($dominion)['data'];

            return $data['level'] == 3
                && $data['renown'] == HeroCalculator::RENOWN_PER_LEVEL
                && $data['unlocks'] === ['technique', 'gear'];
        });
    }

    public function testLevelUpNotificationStaysPlainWithoutNewOptions(): void
    {
        $dominion = $this->dominionWithHero($this->xpForLevel(3));
        $hero = $dominion->hero;

        $hero->experience = $this->xpForLevel(4);
        $hero->save();

        Notification::assertSentTo($dominion, WebNotification::class, function (WebNotification $notification) use ($dominion) {
            return $notification->toArray($dominion)['data']['unlocks'] === [];
        });
    }

    public function testLevelUpNotificationCountsEveryLevelGained(): void
    {
        $dominion = $this->dominionWithHero($this->xpForLevel(2));
        $hero = $dominion->hero;

        $hero->experience = $this->xpForLevel(4);
        $hero->save();

        Notification::assertSentTo($dominion, WebNotification::class, function (WebNotification $notification) use ($dominion) {
            $data = $notification->toArray($dominion)['data'];

            return $data['level'] == 4 && $data['renown'] == 2 * HeroCalculator::RENOWN_PER_LEVEL;
        });
    }

    public function testLosingExperienceSendsNoLevelNotification(): void
    {
        $dominion = $this->dominionWithHero($this->xpForLevel(4));
        $hero = $dominion->hero;

        $hero->experience = $this->xpForLevel(3);
        $hero->save();

        Notification::assertNothingSent();
    }

    public function testNotificationMessagesHandleOldAndCombinedData(): void
    {
        $helper = $this->app->make(NotificationHelper::class);

        $legacy = $helper->getNotificationMessage('irregular_dominion', 'hero_level', ['level' => 4]);
        $this->assertStringContainsString('4', $legacy, 'Notifications stored before loadouts have no unlocks');
        $this->assertStringNotContainsString('skill point', $legacy, 'Notifications stored before Renown leave it out');

        $unlocks = ['technique', 'ability', 'gear'];
        $combined = $helper->getNotificationMessage('irregular_dominion', 'hero_level', ['level' => 9, 'renown' => 2000, 'unlocks' => $unlocks]);
        $this->assertMatchesRegularExpression('/\\b2 skill points\\b/', $combined);
        $this->assertStringContainsString($this->app->make(HeroHelper::class)->getLoadoutSlotPhrase($unlocks), $combined);
    }
}
