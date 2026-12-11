<?php

namespace OpenDominion\Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\Hero;
use OpenDominion\Models\Race;
use OpenDominion\Models\RoundWonder;
use OpenDominion\Models\Wonder;
use OpenDominion\Services\Dominion\Actions\WonderActionService;
use OpenDominion\Tests\AbstractTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Damage to wonders, by attacks or cyclones, earns no hero experience for any class.
 */
class HeroWonderExperienceTest extends AbstractTestCase
{
    use DatabaseTransactions;

    protected Dominion $dominion;

    protected RoundWonder $wonder;

    protected function setUp(): void
    {
        parent::setUp();

        $round = $this->createRound('-7 days');
        $this->dominion = $this->createDominionWithLegacyStats($this->createUser(), $round, Race::where('name', 'Human')->firstOrFail());
        $this->dominion->protection_ticks_remaining = 0;
        $this->dominion->military_unit4 = 1000;
        $this->dominion->military_unit2 = 20000;
        $this->dominion->military_wizards = 5000;
        $this->dominion->wizard_strength = 100;
        $this->dominion->resource_mana = 1000000;
        $this->dominion->resource_boats = 10000;
        $this->dominion->morale = 100;
        $this->dominion->save();

        $wonder = Wonder::query()->firstOrFail();
        $this->wonder = RoundWonder::create([
            'round_id' => $round->id,
            'realm_id' => null,
            'wonder_id' => $wonder->id,
            'power' => 10000000,
        ]);
    }

    protected function giveHero(string $class): Hero
    {
        $hero = Hero::factory()->ownedBy($this->dominion)->ofClass($class)->create();
        $this->dominion->load('hero');

        return $hero;
    }

    /**
     * @return array<string, array{string}>
     */
    public static function classes(): array
    {
        return [
            'scion' => ['scion'],
            'vanguard' => ['vanguard'],
            'shadow' => ['shadow'],
        ];
    }

    #[DataProvider('classes')]
    public function testAttackingAWonderGivesNoHeroExperience(string $class): void
    {
        $hero = $this->giveHero($class);

        app(WonderActionService::class)->attack($this->dominion, $this->wonder, [4 => 100]);

        $this->assertGreaterThan(0, $this->wonder->damage()->where('dominion_id', $this->dominion->id)->sum('damage'));
        $this->assertEquals(0, $hero->refresh()->experience);
    }

    #[DataProvider('classes')]
    public function testCastingCycloneGivesNoHeroExperience(string $class): void
    {
        $hero = $this->giveHero($class);

        app(WonderActionService::class)->castCyclone($this->dominion, $this->wonder);

        $this->assertGreaterThan(0, $this->wonder->damage()->where('dominion_id', $this->dominion->id)->sum('damage'));
        $this->assertEquals(0, $hero->refresh()->experience);
    }
}
