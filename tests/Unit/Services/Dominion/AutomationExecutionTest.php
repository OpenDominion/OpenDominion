<?php

namespace OpenDominion\Tests\Unit\Services\Dominion;

use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use OpenDominion\Calculators\Dominion\Actions\BankingCalculator;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\Round;
use OpenDominion\Services\Dominion\AIService;
use OpenDominion\Services\Dominion\AutomationService;
use OpenDominion\Tests\AbstractBrowserKitTestCase;

class AutomationExecutionTest extends AbstractBrowserKitTestCase
{
    use DatabaseTransactions;

    protected Dominion $dominion;

    protected Round $round;

    protected AIService $aiService;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-07-14 14:00:00');
        $this->round = $this->createRound('-2 days', '+45 days');
        $this->dominion = $this->createDominion(
            $this->createUser(),
            $this->round,
            null,
            null,
            [
                'protection_finished' => true,
                'protection_ticks_remaining' => 0,
                'daily_actions' => AutomationService::DAILY_ACTIONS,
                'resource_platinum' => 100000,
                'resource_ore' => 50000,
                'resource_gems' => 20000,
                'resource_lumber' => 30000,
            ]
        );
        $this->aiService = $this->app->make(AIService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function testItExchangesAFixedAmountOfResources(): void
    {
        $this->scheduleNow([$this->automationAction('bank', 'resource_ore', 'resource_platinum', 10000)]);

        $this->aiService->performActions($this->dominion);

        $this->dominion->refresh();
        $this->assertSame(40000, $this->dominion->resource_ore);
        $this->assertSame(100000 + $this->expectedExchange(10000, 0.5, 1.0), $this->dominion->resource_platinum);
    }

    public function testItExchangesNoMoreThanTheDominionHolds(): void
    {
        $this->scheduleNow([$this->automationAction('bank', 'resource_gems', 'resource_lumber', 999999)]);

        $this->aiService->performActions($this->dominion);

        $this->dominion->refresh();
        $this->assertSame(0, $this->dominion->resource_gems);
        $this->assertSame(30000 + $this->expectedExchange(20000, 2.0, 1.0), $this->dominion->resource_lumber);
    }

    public function testABlankExchangeAmountExchangesTheWholeStockpile(): void
    {
        $this->scheduleNow([$this->automationAction('bank', 'resource_ore', 'resource_food', null)]);
        $foodBefore = $this->dominion->resource_food;

        $this->aiService->performActions($this->dominion);

        $this->dominion->refresh();
        $this->assertSame(0, $this->dominion->resource_ore);
        $this->assertSame($foodBefore + $this->expectedExchange(50000, 0.5, 0.5), $this->dominion->resource_food);
    }

    public function testItInvestsAFixedAmountIntoAnImprovement(): void
    {
        $this->scheduleNow([$this->automationAction('invest', 'gems', 'keep', 5000)]);
        $keepBefore = $this->dominion->improvement_keep;

        $this->aiService->performActions($this->dominion);

        $this->dominion->refresh();
        $this->assertSame(15000, $this->dominion->resource_gems);
        $this->assertGreaterThan($keepBefore, $this->dominion->improvement_keep);
    }

    public function testABlankInvestmentAmountInvestsTheWholeStockpile(): void
    {
        $this->scheduleNow([$this->automationAction('invest', 'lumber', 'walls', null)]);
        $wallsBefore = $this->dominion->improvement_walls;

        $this->aiService->performActions($this->dominion);

        $this->dominion->refresh();
        $this->assertSame(0, $this->dominion->resource_lumber);
        $this->assertGreaterThan($wallsBefore, $this->dominion->improvement_walls);
    }

    public function testResourceActionsClearTheTickAndUseOneDailyAction(): void
    {
        $this->scheduleNow([
            $this->automationAction('bank', 'resource_ore', 'resource_platinum', 1000),
            $this->automationAction('invest', 'platinum', 'science', 1000),
        ]);

        $this->aiService->performActions($this->dominion);

        $this->dominion->refresh();
        $this->assertEmpty($this->dominion->ai_config);
        $this->assertFalse($this->dominion->ai_enabled);
        $this->assertSame(AutomationService::DAILY_ACTIONS - 1, $this->dominion->daily_actions);
    }

    public function testInvalidResourceActionsAreSkippedWithoutBlockingTheTick(): void
    {
        $this->scheduleNow([
            $this->automationAction('bank', 'resource_mana', 'resource_platinum', 1000),
            $this->automationAction('invest', 'food', 'keep', 1000),
            $this->automationAction('bank', 'resource_ore', 'resource_platinum', 1000),
        ]);
        $manaBefore = $this->dominion->resource_mana;

        $this->aiService->performActions($this->dominion);

        $this->dominion->refresh();
        $this->assertSame($manaBefore, $this->dominion->resource_mana);
        $this->assertSame(49000, $this->dominion->resource_ore);
        $this->assertEmpty($this->dominion->ai_config);
        $this->assertSame(AutomationService::DAILY_ACTIONS - 1, $this->dominion->daily_actions);
    }

    protected function scheduleNow(array $actions): void
    {
        $this->dominion->ai_config = [$this->round->getTick() => $actions];
        $this->dominion->ai_enabled = true;
        $this->dominion->save();
    }

    protected function automationAction(string $action, string $key, ?string $key2, ?int $amount): array
    {
        return [
            'action' => $action,
            'key' => $key,
            'key2' => $key2,
            'amount' => $amount,
        ];
    }

    protected function expectedExchange(int $amount, float $sell, float $buy): int
    {
        $exchangeBonus = $this->app->make(BankingCalculator::class)->getExchangeBonus($this->dominion);

        return (int) rfloor($amount * $sell * $buy * $exchangeBonus);
    }
}
