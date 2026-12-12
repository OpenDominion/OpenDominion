@php
    $relicHelper = app(\OpenDominion\Helpers\RelicHelper::class);
    $relicCalculator = app(\OpenDominion\Calculators\Dominion\RelicCalculator::class);
    $shipsAvailable = $shipCalculator->getTreasureShipsAvailable($selectedDominion);
    $shipsAtSea = $shipCalculator->getTreasureShipsAtSea($selectedDominion);
    $huntAtSea = $shipsAtSea > 0;
    $roundLocked = $relicCalculator->isRoundLocked($selectedDominion->round);
    $underProtection = app(\OpenDominion\Services\Dominion\ProtectionService::class)->isUnderProtection($selectedDominion);
    $estimate = $shipsAvailable > 0 ? $shipCalculator->getTreasureHaulEstimate($selectedDominion) : null;
    $cannotSail = $selectedDominion->isLocked()
        || !$shipCalculator->isTreasureHuntEnabled($selectedDominion)
        || $selectedDominion->round->hasOffensiveActionsDisabled()
        || $roundLocked
        || $underProtection
        || $huntAtSea
        || $shipsAvailable < 1;
@endphp
<div class="card card-primary" id="ships">
    <div class="card-header">
        <span class="card-title"><i class="fa-solid fa-sailboat"></i> Treasure Hunt</span>
    </div>
    <div class="card-body table-responsive no-padding">
        <table class="table">
            <tbody>
                <tr>
                    <td>Treasure ships</td>
                    <td class="text-end">
                        <span data-bs-toggle="tooltip" title="Factories ready treasure ships up to 1 per factory at home, counting factories up to {{ \OpenDominion\Calculators\Dominion\ShipCalculator::MAX_FACTORY_PERCENTAGE }}% of your land">
                            {{ number_format($shipsAvailable) }} / {{ number_format($shipCalculator->getMaxTreasureShips($selectedDominion)) }}
                        </span>
                    </td>
                </tr>
                <tr>
                    <td>Readied per hour</td>
                    <td class="text-end">{{ number_format($shipCalculator->getTreasureShipsReadiedPerHour($selectedDominion), 3) }}</td>
                </tr>
                <tr>
                    <td>At sea</td>
                    <td class="text-end">
                        @if ($huntAtSea)
                            {{ number_format($shipsAtSea) }} {{ str_plural('ship', $shipsAtSea) }},
                            returning in {{ $shipCalculator->getHuntHoursRemaining($selectedDominion) }} {{ str_plural('hour', $shipCalculator->getHuntHoursRemaining($selectedDominion)) }}
                        @else
                            None
                        @endif
                    </td>
                </tr>
            </tbody>
        </table>
        @if ($estimate !== null)
            <table class="table table-sm mb-0" id="treasure-estimate">
                <thead>
                    <tr>
                        <th colspan="2">Estimated haul (~{{ number_format(round($estimate['value'], -2)) }} worth of treasure)</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($estimate['maps'] as $rarity => $count)
                        <tr>
                            <td><span class="{{ $relicHelper->getRarityClass($rarity) }}">{{ $relicHelper->getRarityLabel($rarity) }}</span> {{ str_plural('treasure map', $count) }}</td>
                            <td class="text-end">{{ number_format($count) }}</td>
                        </tr>
                    @endforeach
                    @foreach ($estimate['relics'] as $rarity => $count)
                        <tr>
                            <td><span class="{{ $relicHelper->getRarityClass($rarity) }}">{{ $relicHelper->getRarityLabel($rarity) }}</span> {{ strtolower($relicHelper->getName($count !== 1)) }}</td>
                            <td class="text-end">{{ number_format($count) }}</td>
                        </tr>
                    @endforeach
                    @if ($estimate['leftover'] > 0)
                        <tr>
                            <td>Ore, lumber and gems</td>
                            <td class="text-end">~{{ number_format(round($estimate['leftover'], -2)) }} worth</td>
                        </tr>
                    @endif
                </tbody>
            </table>
        @endif
    </div>
    <form action="{{ route('dominion.explore.expedition') }}" method="post" role="form" class="disable-after-click">
        @csrf
        <div class="card-footer">
            <p class="text-muted small">
                A treasure hunt sends every treasure ship you have out for <b>{{ \OpenDominion\Calculators\Dominion\ShipCalculator::HUNT_HOURS }} hours</b>.
                You bring back {{ strtolower($relicHelper->getName()) }}, maps, and resources based on the number of ships sent, the day of the round, and your current land size.
                Only one treasure hunt can be at sea at a time. Treasure ships must be readied again upon return.
            </p>
            @if ($roundLocked)
                <p class="form-text text-warning">Treasure hunts cannot set sail during the first three days of the round.</p>
            @elseif ($underProtection)
                <p class="form-text text-warning">You cannot send a treasure hunt while under protection.</p>
            @elseif ($huntAtSea)
                <p class="form-text text-warning">Your treasure hunt must return before another can set sail.</p>
            @endif
            <button type="submit" class="btn btn-primary w-100" {{ $cannotSail ? 'disabled' : null }}>
                Set sail with {{ number_format($shipsAvailable) }} {{ str_plural('ship', $shipsAvailable) }}
            </button>
        </div>
    </form>
</div>
