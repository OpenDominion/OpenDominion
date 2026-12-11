<?php

namespace OpenDominion\Tests\Feature\Http\Dominion;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use OpenDominion\Calculators\Dominion\LandCalculator;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\DominionSpell;
use OpenDominion\Models\Race;
use OpenDominion\Models\Spell;
use OpenDominion\Services\Dominion\QueueService;
use OpenDominion\Services\RoundPerkService;
use OpenDominion\Tests\AbstractTestCase;

class CalculationsMilitaryTest extends AbstractTestCase
{
    use DatabaseTransactions;

    public function testOffensivePenaltyEffectSpellDefaultsToOff(): void
    {
        $dominion = $this->createVampireDominion();

        $input = $this->offenseEffectSpellInput($dominion);

        $this->assertNotNull($input, 'Satiated Thirst should render as an offense calc field');
        $this->assertStringNotContainsString('checked', $input);
    }

    public function testOffensivePenaltyEffectSpellStaysOffEvenWhenActive(): void
    {
        $dominion = $this->createVampireDominion();

        DominionSpell::create([
            'dominion_id' => $dominion->id,
            'spell_id' => Spell::where('key', 'satiated_thirst')->value('id'),
            'duration' => 48,
            'cast_by_dominion_id' => $dominion->id,
        ]);

        $input = $this->offenseEffectSpellInput($dominion);

        $this->assertNotNull($input);
        $this->assertStringNotContainsString('checked', $input);
    }

    public function testRacialOffensiveBonusSpellDefaultsToOn(): void
    {
        $dominion = $this->createVampireDominion(Race::where('key', 'orc')->firstOrFail());

        $response = $this->get(route('dominion.calculations.military', ['dominion' => $dominion->id]));
        $response->assertOk();

        // Bloodrage is +10% offense
        $this->assertMatchesRegularExpression(
            '/<input[^>]*name="calc\[bloodrage\]"[^>]*\bchecked\b[^>]*>/',
            $response->getContent()
        );
    }

    public function testOffenseEffectSpellIsNotRenderedForOtherRaces(): void
    {
        $dominion = $this->createVampireDominion(Race::where('key', 'human')->firstOrFail());

        $this->assertNull($this->offenseEffectSpellInput($dominion));
    }

    public function testRacialSpellThatOnlyReducesOffenseDefaultsToOff(): void
    {
        $dominion = $this->createVampireDominion(Race::where('key', 'demon')->firstOrFail());

        $response = $this->get(route('dominion.calculations.military', ['dominion' => $dominion->id]));
        $response->assertOk();

        // Infernal Command is -0.5 Infernal Imp offense, so leaving it off is the worst case
        $matched = preg_match(
            '/<input[^>]*name="calc\[infernal_command\]"[^>]*>/',
            $response->getContent(),
            $matches
        );

        $this->assertSame(1, $matched, 'Infernal Command should still render as an offense calc field');
        $this->assertStringNotContainsString('checked', $matches[0]);
    }

    public function testDefenseCalculatorApiReturnsResult(): void
    {
        $dominion = $this->createVampireDominion(Race::where('key', 'human')->firstOrFail());

        $response = $this->getJson(route('api.calculator.defense', [
            'race' => $dominion->race_id,
            'calc' => ['land' => 500, 'unit2' => 1000],
        ]));

        $response->assertOk();
        $response->assertJsonPath('result', 'success');
    }

    public function testOffenseCalculatorApiReturnsResult(): void
    {
        $dominion = $this->createVampireDominion(Race::where('key', 'human')->firstOrFail());

        $response = $this->getJson(route('api.calculator.offense', [
            'race' => $dominion->race_id,
            'calc' => ['land' => 500, 'unit4' => 1000, 'target_race' => $dominion->race_id],
        ]));

        $response->assertOk();
        $response->assertJsonPath('result', 'success');
    }

    public function testGryphonNestFieldShowsByDefaultWithoutWarships(): void
    {
        $dominion = $this->createVampireDominion();

        $html = $this->militaryCalculatorHtml($dominion);

        $this->assertNotNull($this->calcInput($html, 'gryphon_nest_percent'));
        $this->assertNull($this->calcInput($html, 'warships_percent'));
    }

    public function testWarshipsFieldReplacesGryphonNestWhenRoundTogglesThem(): void
    {
        $dominion = $this->createVampireDominion();
        app(RoundPerkService::class)->create($dominion->round, ['key' => 'disable_building', 'value' => 'gryphon_nest']);
        app(RoundPerkService::class)->create($dominion->round, ['key' => 'enable_building', 'value' => 'shipyard']);

        $html = $this->militaryCalculatorHtml($dominion);

        $this->assertNull($this->calcInput($html, 'gryphon_nest_percent'));
        $this->assertNotNull($this->calcInput($html, 'warships_percent'));
    }

    public function testOffenseBuildingFieldsAndToggleAreHiddenWhenBothBuildingsAreOff(): void
    {
        $dominion = $this->createVampireDominion();
        app(RoundPerkService::class)->create($dominion->round, ['key' => 'disable_building', 'value' => 'gryphon_nest']);

        $html = $this->militaryCalculatorHtml($dominion);

        $this->assertNull($this->calcInput($html, 'gryphon_nest_percent'));
        $this->assertNull($this->calcInput($html, 'warships_percent'));
        $this->assertStringNotContainsString('id="offense-use-incoming"', $html);
    }

    public function testIncomingToggleIsOnByDefaultAndNotSubmittedWithTheForm(): void
    {
        $dominion = $this->createVampireDominion();

        $html = $this->militaryCalculatorHtml($dominion);

        $this->assertSame(1, preg_match('/<input[^>]*id="offense-use-incoming"[^>]*>/', $html, $matches));
        $this->assertStringContainsString('type="checkbox"', $matches[0]);
        $this->assertMatchesRegularExpression('/\bchecked\b/', $matches[0]);
        $this->assertStringNotContainsString('name=', $matches[0]);
    }

    public function testGryphonNestIncomingCountsConstructionAndIncomingLand(): void
    {
        $dominion = $this->createVampireDominion();
        $dominion->building_gryphon_nest = 50;
        $dominion->save();
        $queueService = app(QueueService::class);
        $queueService->queueResources('construction', $dominion, ['building_gryphon_nest' => 30], 6);
        $queueService->queueResources('exploration', $dominion, ['land_plain' => 60], 6);
        $queueService->queueResources('exploration', $dominion, ['land_swamp' => 40], 9);
        $totalLand = app(LandCalculator::class)->getTotalLand($dominion->fresh());

        $input = $this->calcInput($this->militaryCalculatorHtml($dominion), 'gryphon_nest_percent');

        $current = (string)round(50 / $totalLand * 100, 6);
        $incoming = (string)round(80 / ($totalLand + 100) * 100, 6);
        $this->assertStringContainsString('value="' . $incoming . '"', $input);
        $this->assertStringContainsString('data-current="' . $current . '"', $input);
        $this->assertStringContainsString('data-incoming="' . $incoming . '"', $input);
    }

    public function testGuardTowerStartsOnCurrentWithIncomingAvailable(): void
    {
        $dominion = $this->createVampireDominion();
        $dominion->building_guard_tower = 40;
        $dominion->save();
        $queueService = app(QueueService::class);
        $queueService->queueResources('construction', $dominion, ['building_guard_tower' => 20], 6);
        $queueService->queueResources('exploration', $dominion, ['land_plain' => 50], 6);
        $totalLand = app(LandCalculator::class)->getTotalLand($dominion->fresh());

        $html = $this->militaryCalculatorHtml($dominion);
        $input = $this->calcInput($html, 'guard_tower_percent');

        $current = (string)round(40 / $totalLand * 100, 6);
        $incoming = (string)round(60 / ($totalLand + 50) * 100, 6);
        $this->assertStringContainsString('value="' . $current . '"', $input);
        $this->assertStringContainsString('data-current="' . $current . '"', $input);
        $this->assertStringContainsString('data-incoming="' . $incoming . '"', $input);
    }

    public function testDefenseIncomingToggleIsOffByDefaultAndNotSubmittedWithTheForm(): void
    {
        $dominion = $this->createVampireDominion();

        $html = $this->militaryCalculatorHtml($dominion);

        $this->assertSame(1, preg_match('/<input[^>]*id="defense-use-incoming"[^>]*>/', $html, $matches));
        $this->assertStringContainsString('type="checkbox"', $matches[0]);
        $this->assertDoesNotMatchRegularExpression('/\bchecked\b/', $matches[0]);
        $this->assertStringNotContainsString('name=', $matches[0]);
    }

    protected function militaryCalculatorHtml(Dominion $dominion): string
    {
        return $this->get(route('dominion.calculations.military', ['dominion' => $dominion->id]))
            ->assertOk()
            ->getContent();
    }

    /**
     * Returns the rendered `calc[$name]` input tag, or null when absent.
     */
    protected function calcInput(string $html, string $name): ?string
    {
        $matched = preg_match('/<input[^>]*name="calc\[' . preg_quote($name, '/') . '\]"[^>]*>/s', $html, $matches);

        return $matched ? $matches[0] : null;
    }

    protected function createVampireDominion(?Race $race = null): Dominion
    {
        $user = $this->createAndImpersonateUser();
        $round = $this->createRound('-7 days');
        $race = $race ?: Race::where('key', 'vampire')->firstOrFail();
        $dominion = $this->createDominion($user, $round, $race);

        $this->selectDominion($dominion->fresh());

        return $dominion;
    }

    /**
     * Returns the rendered `calc[satiated_thirst]` input tag, or null when absent.
     */
    protected function offenseEffectSpellInput(Dominion $dominion): ?string
    {
        $response = $this->get(route('dominion.calculations.military', ['dominion' => $dominion->id]));
        $response->assertOk();

        $matched = preg_match(
            '/<input[^>]*name="calc\[satiated_thirst\]"[^>]*>/',
            $response->getContent(),
            $matches
        );

        return $matched ? $matches[0] : null;
    }
}
