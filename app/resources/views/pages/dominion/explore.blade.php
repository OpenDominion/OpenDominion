@extends('layouts.master')

@php
    $advisorData = $infoMapper->mapLand($selectedDominion);
@endphp

@section('page-header', 'Explore')

@section('content')
    <div class="row">

        <div class="col-sm-12 col-md-9">
            <div class="card card-primary">
                <div class="card-header">
                    <span class="card-title"><i class="ra ra-telescope"></i> Explore Land</span>
                </div>
                <form action="{{ route('dominion.explore') }}" method="post" role="form" class="disable-after-click">
                    @csrf
                    <div class="card-body table-responsive no-padding">
                        <table class="table">
                            <colgroup>
                                <col>
                                <col width="10%">
                                <col width="10%">
                                <col width="10%">
                                <col width="10%">
                            </colgroup>
                            <thead>
                                <tr>
                                    <th>Terrain</th>
                                    <th class="text-center">Owned</th>
                                    <th class="text-center">Barren</th>
                                    <th class="text-center">Incoming</th>
                                    <th class="text-center">Explore</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($landHelper->getLandTypes() as $landType)
                                    <tr>
                                        <td>
                                            {{ ucfirst($landType) }}
                                            @if ($landType === $selectedDominion->race->home_land_type)
                                                <br>
                                                <small class="text-muted"><i><span title="This is the land type where your {{ strtolower($selectedDominion->race->name) }} race constructs home buildings on">Home land type</span></i></small>
                                            @endif
                                        </td>
                                        <td class="text-center">
                                            {{ number_format($selectedDominion->{'land_' . $landType}) }}
                                            <small>
                                                ({{ number_format((($selectedDominion->{'land_' . $landType} / $landCalculator->getTotalLand($selectedDominion)) * 100), 1) }}%)
                                            </small>
                                        </td>
                                        <td class="text-center">{{ number_format($landCalculator->getTotalBarrenLandByLandType($selectedDominion, $landType)) }}</td>
                                        <td class="text-center">{{ number_format($queueService->getExplorationQueueTotalByResource($selectedDominion, "land_{$landType}")) }}</td>
                                        <td class="text-center">
                                            <input type="number" name="explore[land_{{ $landType }}]" class="form-control text-center" placeholder="0" min="0" max="{{ $explorationCalculator->getMaxAfford($selectedDominion) }}" value="{{ old('explore.' . $landType) }}" {{ $selectedDominion->isLocked() ? 'disabled' : null }}>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="card-footer">
                        <button type="submit" class="btn btn-primary" {{ $selectedDominion->isLocked() || $selectedDominion->round->hasOffensiveActionsDisabled() ? 'disabled' : null }}>Explore</button>
                    </div>
                </form>
            </div>
        </div>

        <div class="col-sm-12 col-md-3">
            <div class="card">
                <div class="card-header">
                    <span class="card-title">Information</span>
                    <a href="{{ route('dominion.explore') }}#advisor" class="float-end">Land Advisor</a>
                </div>
                <div class="card-body">
                    <p>Exploration will net you additional acres of barren land to construct buildings upon and will take <b>12 hours</b> to process.</p>
                    <p>Exploration per acre of barren land will come at a cost of {{ number_format($explorationCalculator->getPlatinumCost($selectedDominion)) }} platinum and {{ number_format($explorationCalculator->getDrafteeCost($selectedDominion)) }} {{ str_plural('draftee', $explorationCalculator->getDrafteeCost($selectedDominion)) }}.</p>
                    <p>You have {{ number_format($selectedDominion->resource_platinum) }} platinum and {{ number_format($selectedDominion->military_draftees) }} {{ str_plural('draftee', $selectedDominion->military_draftees) }}.</p>
                    <p>You can afford to explore for <b>{{ number_format($explorationCalculator->getMaxAfford($selectedDominion)) }} {{ str_plural('acre', $explorationCalculator->getMaxAfford($selectedDominion)) }} of barren land</b> at that rate.</p>
                    @if ($shipCalculator->getExplorePlatinumCostReduction($selectedDominion) > 0)
                        <p>Expedition vessels are reducing your exploration platinum cost by <b>{{ number_format($shipCalculator->getExplorePlatinumCostReduction($selectedDominion) * 100, 2) }}%</b>.</p>
                    @endif
                </div>
            </div>
        </div>

        <div class="col-sm-12 col-md-6" id="advisor">
            <div class="card card-primary">
                <div class="card-header">
                    <span class="card-title"><i class="ra ra-honeycomb"></i> Land Advisor</span>
                </div>
                <div class="card-body table-responsive no-padding">
                    @include('partials.dominion.info.land-table', ['data' => $advisorData, 'race' => $selectedDominion->race])
                </div>
            </div>
        </div>

        <div class="col-sm-12 col-md-6">
            <div class="card">
                <div class="card-header">
                    <span class="card-title"><i class="fa fa-clock-o"></i> Incoming land breakdown</span>
                </div>
                <div class="card-body table-responsive no-padding">
                    @include('partials.dominion.info.land-incoming-table', ['data' => $advisorData, 'race' => $selectedDominion->race])
                </div>
            </div>
        </div>

        @if ($shipCalculator->showShips($selectedDominion))
            <div class="col-sm-12 col-md-6">
                @include('partials.dominion.ships.expedition')
            </div>
        @endif

    </div>
@endsection
