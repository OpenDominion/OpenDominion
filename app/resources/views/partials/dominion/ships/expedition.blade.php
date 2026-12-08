@php
    $totalLand = $landCalculator->getTotalLand($selectedDominion);
    $shipsAvailable = $shipCalculator->getShipsAvailable($selectedDominion);
    $discountPerShip = $totalLand > 0 ? (\OpenDominion\Calculators\Dominion\ShipCalculator::EXPLORE_DISCOUNT_PER_SHIP_PERCENT / $totalLand * 100) : 0;
    $shipsForMaxDiscount = $discountPerShip > 0 ? (int)ceil(\OpenDominion\Calculators\Dominion\ShipCalculator::MAX_EXPLORE_DISCOUNT * 100 / $discountPerShip) : 0;
    $expeditions = $queueService->getExpeditionQueue($selectedDominion)->where('resource', 'resource_ships')->sortBy('hours');
    $expeditionAtSea = $shipCalculator->hasExpeditionAtSea($selectedDominion);
    $cannotSail = $selectedDominion->isLocked() || $selectedDominion->round->hasOffensiveActionsDisabled() || $shipsAvailable < 1 || $expeditionAtSea;
@endphp
<div class="card card-primary" id="ships">
    <div class="card-header">
        <span class="card-title"><i class="fa fa-ship"></i> Ships</span>
    </div>
    <div class="card-body table-responsive no-padding">
        <table class="table">
            <tbody>
                <tr>
                    <td>Ships available</td>
                    <td class="text-end">
                        <span data-bs-toggle="tooltip" title="Shipyards ready ships up to 1 per shipyard at home, counting shipyards up to {{ \OpenDominion\Calculators\Dominion\ShipCalculator::MAX_SHIPYARD_PERCENTAGE }}% of your land">
                            {{ number_format($shipsAvailable) }} / {{ number_format($shipCalculator->getMaxShips($selectedDominion)) }}
                        </span>
                    </td>
                </tr>
                <tr>
                    <td>Readied per hour</td>
                    <td class="text-end">{{ number_format($shipCalculator->getShipsReadiedPerHour($selectedDominion), 3) }}</td>
                </tr>
                <tr>
                    <td>Currently exploring</td>
                    <td class="text-end">
                        {{ number_format($shipCalculator->getShipsOnExpedition($selectedDominion)) }}
                        @foreach ($expeditions as $expedition)
                            <br><small class="text-muted">{{ number_format($expedition->amount) }} at sea, finishing in {{ $expedition->hours }} {{ str_plural('hour', $expedition->hours) }}</small>
                        @endforeach
                    </td>
                </tr>
                <tr>
                    <td>Currently at war</td>
                    <td class="text-end">{{ number_format($shipCalculator->getShipsAtWar($selectedDominion)) }}</td>
                </tr>
                <tr>
                    <td>Exploration platinum cost</td>
                    <td class="text-end">-{{ number_format($shipCalculator->getExplorePlatinumCostReduction($selectedDominion) * 100, 2) }}%</td>
                </tr>
            </tbody>
        </table>
    </div>
    <form action="{{ route('dominion.explore.expedition') }}" method="post" role="form" class="disable-after-click">
        @csrf
        <div class="card-footer">
            <p class="text-muted small">
                Ships sent on an expedition set sail for <b>{{ \OpenDominion\Calculators\Dominion\ShipCalculator::EXPEDITION_HOURS }} hours</b>.
                While away, each ship reduces exploration platinum cost by {{ number_format($discountPerShip, 3) }}%
                (up to {{ number_format(\OpenDominion\Calculators\Dominion\ShipCalculator::MAX_EXPLORE_DISCOUNT * 100) }}% at {{ number_format($shipsForMaxDiscount) }} ships).
                Ships sent out do not return; shipyards ready new ones in their place. Only one expedition can be at sea at a time.
                @if (config('relics.sources.treasure_maps'))
                    Every expedition finds a treasure map as it sets sail, if you have room for it.
                @endif
            </p>
            @if ($expeditionAtSea)
                <p class="form-text text-warning">Your expedition must finish before another can set sail.</p>
            @endif
            <div class="input-group">
                <input type="number" name="ships" class="form-control text-center" placeholder="0" min="1" max="{{ $shipsAvailable }}" value="{{ old('ships', $shipsAvailable) }}" {{ $selectedDominion->isLocked() || $shipsAvailable < 1 || $expeditionAtSea ? 'disabled' : null }}>
                <button type="submit" class="btn btn-primary" {{ $cannotSail ? 'disabled' : null }}>Set Sail</button>
            </div>
        </div>
    </form>
</div>
