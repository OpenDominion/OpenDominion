<?php

namespace OpenDominion\Services\Dominion\Actions;

use DB;
use Illuminate\Support\Str;
use OpenDominion\Calculators\Dominion\ShipCalculator;
use OpenDominion\Exceptions\GameException;
use OpenDominion\Helpers\RelicHelper;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\Relic;
use OpenDominion\Services\Dominion\HistoryService;
use OpenDominion\Services\Dominion\QueueService;
use OpenDominion\Services\Dominion\RelicService;
use OpenDominion\Traits\DominionGuardsTrait;

class ShipActionService
{
    use DominionGuardsTrait;

    public function __construct(
        protected QueueService $queueService,
        protected RelicHelper $relicHelper,
        protected RelicService $relicService,
        protected ShipCalculator $shipCalculator
    ) {
    }

    /**
     * Outfits ships for an exploration expedition. While they are away, exploring costs
     * less platinum; they are retired when they return and must be readied again. Only one
     * expedition can be at sea at a time. With treasure maps on, every expedition finds one
     * as it sets sail.
     *
     * @return array{message: string, data: array{ships: int, hours: int, treasureMapId: int|null}}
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

        if ($this->shipCalculator->hasExpeditionAtSea($dominion)) {
            throw new GameException('You already have an expedition at sea. Wait for it to return before sending another.');
        }

        $hours = ShipCalculator::EXPEDITION_HOURS;

        $find = ['relic' => null, 'searchStopped' => false];

        DB::transaction(function () use ($dominion, $ships, $hours, &$find) {
            $this->queueService->queueResources('expedition', $dominion, ['resource_ships' => $ships], $hours);

            $find = $this->relicService->attemptExpeditionFind($dominion);

            $dominion->resource_ships -= $ships;
            $dominion->save(['event' => HistoryService::EVENT_ACTION_SHIP_EXPEDITION]);
        });

        $message = sprintf(
            '%s %s outfitted for exploration and set sail for %d hours.',
            number_format($ships),
            Str::plural('ship', $ships),
            $hours
        );

        $treasureMap = $find['relic'];

        if ($treasureMap !== null) {
            $message .= sprintf(
                ' Before leaving port, your crew turned up %s: %s!',
                $this->relicHelper->discoveryPhrase($treasureMap->rarity, $treasureMap->category),
                $treasureMap->name
            );
        }

        if ($find['searchStopped']) {
            $message .= ' Your inventory is now full, so Search has been turned off.';
        }

        return [
            'message' => $message,
            'data' => [
                'ships' => $ships,
                'hours' => $hours,
                'treasureMapId' => $treasureMap?->id,
            ],
        ];
    }
}
