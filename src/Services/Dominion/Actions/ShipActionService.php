<?php

namespace OpenDominion\Services\Dominion\Actions;

use DB;
use Illuminate\Support\Str;
use OpenDominion\Calculators\Dominion\RelicCalculator;
use OpenDominion\Calculators\Dominion\ShipCalculator;
use OpenDominion\Exceptions\GameException;
use OpenDominion\Models\Dominion;
use OpenDominion\Services\Dominion\HistoryService;
use OpenDominion\Services\Dominion\ProtectionService;
use OpenDominion\Services\Dominion\QueueService;
use OpenDominion\Services\Dominion\RelicService;
use OpenDominion\Traits\DominionGuardsTrait;

class ShipActionService
{
    use DominionGuardsTrait;

    public function __construct(
        protected ProtectionService $protectionService,
        protected QueueService $queueService,
        protected RelicCalculator $relicCalculator,
        protected RelicService $relicService,
        protected ShipCalculator $shipCalculator
    ) {
    }

    /**
     * Sends every treasure ship at home on a treasure hunt. The haul is rolled now from the
     * hunt's treasure value: its resources sail with the ships in the queue, its maps and relics
     * wait in relic tracking. Everything arrives when the ships return; the ships do not.
     *
     * @return array{message: string, data: array{ships: int, hours: int, value: int}}
     * @throws GameException
     */
    public function sendExpedition(Dominion $dominion): array
    {
        $this->guardLockedDominion($dominion);
        $this->guardActionsDuringTick($dominion);

        if (!$this->shipCalculator->isTreasureHuntEnabled($dominion)) {
            throw new GameException('Treasure hunts are not enabled.');
        }

        if ($dominion->round->hasOffensiveActionsDisabled()) {
            throw new GameException('Treasure hunts have been disabled for the remainder of the round.');
        }

        if ($this->relicCalculator->isRoundLocked($dominion->round)) {
            throw new GameException('Treasure hunts cannot set sail during the first three days of the round.');
        }

        if ($this->protectionService->isUnderProtection($dominion)) {
            throw new GameException('You cannot send a treasure hunt while under protection.');
        }

        if ($this->shipCalculator->hasHuntAtSea($dominion)) {
            throw new GameException('Your treasure hunt must return before another can set sail.');
        }

        $ships = $this->shipCalculator->getTreasureShipsAvailable($dominion);
        if ($ships < 1) {
            throw new GameException('You need at least one treasure ship to set sail.');
        }

        $hours = ShipCalculator::HUNT_HOURS;
        $haul = $this->shipCalculator->spendTreasureValue(
            $this->shipCalculator->getTreasureHaulValue($dominion, $ships),
            $this->relicCalculator->getFinderRarity($dominion),
            true
        );
        $resources = array_filter($this->shipCalculator->splitTreasureResources($haul['leftover']));

        DB::transaction(function () use ($dominion, $ships, $hours, $haul, $resources) {
            $this->queueService->queueResources('expedition', $dominion, array_merge(['resource_ships' => $ships], $resources), $hours);
            $this->relicService->storeTreasureHunt($dominion, $ships, $haul);

            $dominion->resource_ships -= $ships;
            $dominion->save(['event' => HistoryService::EVENT_ACTION_SHIP_EXPEDITION]);
        });

        return [
            'message' => sprintf(
                '%s treasure %s set sail on a hunt and will return in %d hours.',
                number_format($ships),
                Str::plural('ship', $ships),
                $hours
            ),
            'data' => [
                'ships' => $ships,
                'hours' => $hours,
                'value' => $haul['value'],
            ],
        ];
    }
}
