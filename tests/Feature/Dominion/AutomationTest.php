<?php

namespace OpenDominion\Tests\Feature\Dominion;

use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use OpenDominion\Models\Dominion;
use OpenDominion\Tests\AbstractBrowserKitTestCase;

class AutomationTest extends AbstractBrowserKitTestCase
{
    use DatabaseTransactions;

    protected Dominion $dominion;

    protected function setUp(): void
    {
        parent::setUp();

        $user = $this->createAndImpersonateUser();
        $round = $this->createRound('-2 days', '+45 days');
        $this->dominion = $this->createAndSelectDominionWithLegacyStats($user, $round);

        $currentTick = $round->getTick();
        $this->dominion->update([
            'protection_finished' => true,
            'protection_ticks_remaining' => 0,
            'ai_enabled' => true,
            'ai_config' => [
                $currentTick + 1 => [
                    [
                        'action' => 'daily_bonus',
                        'key' => 'platinum',
                        'key2' => null,
                        'amount' => null,
                    ],
                ],
            ],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function testAutomationPageRendersTheUpgradedControls(): void
    {
        $this->visitRoute('dominion.bonuses.actions')
            ->seeStatusCode(200)
            ->see('Saved Templates')
            ->see('Quick fill')
            ->see('Copy complete tick');

        $this->assertCount(3, $this->crawler->filter('.automation-template'));
        $this->assertCount(1, $this->crawler->filter('#automation-studio-title .ra-robot-arm'));
        $this->assertCount(3, $this->crawler->filter('.automation-quota-track > i'));
        $this->assertCount(12, $this->crawler->filter('.automation-tick-row'));
        $this->assertCount(1, $this->crawler->filter('.automation-tick-row.is-occupied'));
        $this->assertCount(11, $this->crawler->filter('.automation-open-tick'));
        $this->assertCount(1, $this->crawler->filter('[id^="copyTickModal-"]'));
        $this->assertGreaterThan(0, $this->crawler->filter('[role="combobox"]')->count());
    }

    public function testAutomationFormOffersResourceExchangesAndInvestments(): void
    {
        $currentTick = $this->dominion->round->getTick();
        $this->dominion->update([
            'ai_config' => [
                $currentTick + 1 => [
                    ['action' => 'bank', 'key' => 'resource_ore', 'key2' => 'resource_platinum', 'amount' => null],
                    ['action' => 'invest', 'key' => 'gems', 'key2' => 'keep', 'amount' => 5000],
                ],
            ],
        ]);

        $this->visitRoute('dominion.bonuses.actions')
            ->seeStatusCode(200);

        $this->assertGreaterThan(0, $this->crawler->filter('select[name="action"] option[value="bank"]')->count());
        $this->assertGreaterThan(0, $this->crawler->filter('select[name="action"] option[value="invest"]')->count());
        $this->assertGreaterThan(0, $this->crawler->filter('.action-options.bank select[name="key"] option[value="resource_ore"]')->count());
        $this->assertCount(0, $this->crawler->filter('.action-options.bank select[name="key"] option[value="resource_food"]'));
        $this->assertGreaterThan(0, $this->crawler->filter('.action-options.bank select[name="key2"] option[value="resource_food"]')->count());
        $this->assertCount(0, $this->crawler->filter('.action-options.bank select[name="key2"] option[value="resource_gems"]'));
        $this->assertGreaterThan(0, $this->crawler->filter('.action-options.invest select[name="key"] option[value="gems"]')->count());
        $this->assertGreaterThan(0, $this->crawler->filter('.action-options.invest select[name="key2"] option[value="keep"]')->count());
    }

    public function testSchedulingAnExchangeWithABlankAmountStoresItAsEverything(): void
    {
        $tick = $this->dominion->round->getTick() + 2;

        $this->post(route('dominion.bonuses.actions'), [
            'tick' => $tick,
            'action' => 'bank',
            'key' => 'resource_ore',
            'key2' => 'resource_platinum',
            'amount' => '',
        ]);

        $this->assertSame(
            [['action' => 'bank', 'key' => 'resource_ore', 'key2' => 'resource_platinum', 'amount' => null]],
            $this->dominion->refresh()->ai_config[$tick]
        );
    }

    public function testResourceActionsAcceptAmountsAboveTheStandardCap(): void
    {
        $tick = $this->dominion->round->getTick() + 2;

        $this->post(route('dominion.bonuses.actions'), [
            'tick' => $tick,
            'action' => 'invest',
            'key' => 'gems',
            'key2' => 'keep',
            'amount' => 250000,
        ]);

        $this->assertEquals(250000, $this->dominion->refresh()->ai_config[$tick][0]['amount']);
    }

    public function testOtherActionsKeepTheStandardAmountCap(): void
    {
        $tick = $this->dominion->round->getTick() + 2;

        $this->post(route('dominion.bonuses.actions'), [
            'tick' => $tick,
            'action' => 'release',
            'amount' => 250000,
        ]);

        $this->assertArrayNotHasKey($tick, $this->dominion->refresh()->ai_config);
    }

    public function testResourceActionsRequireATarget(): void
    {
        $tick = $this->dominion->round->getTick() + 2;

        $this->post(route('dominion.bonuses.actions'), [
            'tick' => $tick,
            'action' => 'bank',
            'key' => 'resource_ore',
            'amount' => 1000,
        ]);

        $this->assertArrayNotHasKey($tick, $this->dominion->refresh()->ai_config);
    }

    public function testAutomationTickRowsDisplayTheirClockTime(): void
    {
        Carbon::setTestNow(now()->startOfHour()->addMinutes(10));

        $this->visitRoute('dominion.bonuses.actions')
            ->seeStatusCode(200);

        $times = $this->crawler->filter('.automation-tick-time time');
        $this->assertCount(12, $times);

        $expected = collect(range(1, 12))->map(function (int $hours) {
            return now()->startOfHour()->addHours($hours)->format('H:i');
        })->all();

        $this->assertSame($expected, $times->each(function ($node) {
            return trim($node->text());
        }));
    }
}
