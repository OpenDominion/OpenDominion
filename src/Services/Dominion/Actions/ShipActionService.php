<?php

namespace OpenDominion\Services\Dominion\Actions;

use DB;
use Illuminate\Support\Str;
use OpenDominion\Calculators\Dominion\ShipCalculator;
use OpenDominion\Exceptions\GameException;
use OpenDominion\Models\Dominion;
use OpenDominion\Services\Dominion\HistoryService;
use OpenDominion\Services\Dominion\QueueService;
use OpenDominion\Traits\DominionGuardsTrait;

class ShipActionService
{
    use DominionGuardsTrait;

    public function __construct(
        protected QueueService $queueService,
        protected ShipCalculator $shipCalculator
    ) {
    }

    /**
     * Outfits ships for an exploration expedition. While they are away, exploring costs
     * less platinum; they are retired when they return and must be readied again.
     *
     * @return array{message: string, data: array{ships: int, hours: int}}
     * @throws GameException
     */
    public function sendExpedition(Dominion $dominion, int $ships): array
    {
        $this->guardLockedDominion($dominion);
        $this->guardActionsDuringTick($dominion);

        if ($dominion->round->hasOffensiveActionsDisabled()) {
            throw new GameException('Expeditions have been disabled for the remainder of the round.');
        }

        if ($ships <= 0) {
            throw new GameException('You need to send at least one ship.');
        }

        if ($ships > $this->shipCalculator->getShipsAvailable($dominion)) {
            throw new GameException('You do not have enough ships readied to send this many.');
        }

        $hours = ShipCalculator::EXPEDITION_HOURS;

        DB::transaction(function () use ($dominion, $ships, $hours) {
            $this->queueService->queueResources('expedition', $dominion, ['resource_ships' => $ships], $hours);

            $dominion->resource_ships -= $ships;
            $dominion->save(['event' => HistoryService::EVENT_ACTION_SHIP_EXPEDITION]);
        });

        return [
            'message' => sprintf(
                '%s %s outfitted for exploration and set sail for %d hours.',
                number_format($ships),
                Str::plural('ship', $ships),
                $hours
            ),
            'data' => [
                'ships' => $ships,
                'hours' => $hours,
            ],
        ];
    }
}
