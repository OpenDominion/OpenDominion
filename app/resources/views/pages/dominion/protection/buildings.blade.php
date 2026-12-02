@extends('layouts.master')

@section('page-header', 'Starting Buildings')

@section('content')
    <div class="row">
        @php
            $defaultBuildings = $buildingHelper->getDefaultBuildings($selectedDominion->protection_type == 'quick');
        @endphp
        <div class="col-sm-12 col-md-9">
            <div class="card card-primary">
                <div class="card-header">
                    <span class="card-title"><i class="fa fa-home"></i> Select Starting Buildings</span>
                </div>
                <form action="{{ route('dominion.protection.buildings') }}" method="post" role="form">
                    @csrf
                    <div class="card-body">
                        <div class="row">

                            <div class="col-md-12 col-lg-6">
                                <table class="table table-sm" style="margin-bottom: 0px;">
                                    <colgroup>
                                        <col width="50%">
                                        <col width="50%">
                                    </colgroup>
                                    @foreach ($buildingsByLandType->only(['plain', 'mountain', 'swamp']) as $landType => $buildingTypes)
                                        <thead>
                                            <tr>
                                                <th colspan=2>
                                                    <h6>{{ ucwords($landType) }}</h6>
                                                </th>
                                            </tr>
                                            <tr>
                                                <th>Building</th>
                                                <th class="text-center">Amount</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach ($buildingTypes as $buildingType)
                                                <tr>
                                                    <td>
                                                        <span data-bs-toggle="tooltip" data-bs-placement="top" title="{{ $buildingHelper->getBuildingHelpString($buildingType) }}">
                                                            {{ $buildingHelper->getBuildingName($buildingType) }}
                                                        </span>
                                                    </td>
                                                    <td>
                                                        <input type="number" name="construct[building_{{ $buildingType }}]" class="form-control text-center" placeholder="{{ array_get($defaultBuildings, $buildingType, 0) }}" value="{{ $selectedDominion->{"building_{$buildingType}"} ?: null }}" {{ $buildingHelper->isBuildingDisabled($buildingType, $selectedDominion->race) ? 'disabled' : null }}>
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    @endforeach
                                </table>
                            </div>
                            
                            <div class="col-md-12 col-lg-6">
                                <table class="table table-sm" style="margin-bottom: 0px;">
                                    <colgroup>
                                        <col width="50%">
                                        <col width="50%">
                                    </colgroup>
                                    @foreach ($buildingsByLandType->only(['cavern', 'forest', 'hill', 'water']) as $landType => $buildingTypes)
                                        <thead>
                                            <tr>
                                                <th colspan=2>
                                                    <h6>{{ ucwords($landType) }}</h6>
                                                </th>
                                            </tr>
                                            <tr>
                                                <th>Building</th>
                                                <th class="text-center">Amount</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach ($buildingTypes as $buildingType)
                                                <tr>
                                                    <td>
                                                        <span data-bs-toggle="tooltip" data-bs-placement="top" title="{{ $buildingHelper->getBuildingHelpString($buildingType) }}">
                                                            {{ $buildingHelper->getBuildingName($buildingType) }}
                                                        </span>
                                                    </td>
                                                    <td>
                                                        <input type="number" name="construct[building_{{ $buildingType }}]" class="form-control text-center" placeholder="{{ array_get($defaultBuildings, $buildingType, 0) }}" value="{{ $selectedDominion->{"building_{$buildingType}"} ?: null }}" {{ $buildingHelper->isBuildingDisabled($buildingType, $selectedDominion->race) ? 'disabled' : null }}>
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    @endforeach
                                </table>
                            </div>

                        </div>
                    </div>
                    <div class="card-footer">
                        <button type="submit" class="btn btn-primary" {{ $selectedDominion->isLocked() ? 'disabled' : null }} disabled>Build</button>
                        <div class="float-end">
                            <h4>
                                Total Buildings:
                                <span id="total_buildings">600</span>
                                /
                                <span id="total_land">{{ number_format($landCalculator->getTotalLand($selectedDominion)) }}</span>
                            </h4>
                        </div>
                    </div>
                </form>
            </div>
        </div>

        <div class="col-sm-12 col-md-3">
            <div class="card">
                <div class="card-header">
                    <span class="card-title">Information</span>
                </div>
                <div class="card-body">
                    <p>You can choose to start with whichever buildings you want.</p>
                    <p>You have <b>{{ number_format($landCalculator->getTotalLand($selectedDominion)) }} acres</b> of land.</p>
                    @if ($selectedDominion->protection_type == 'quick')
                        @php
                            $totalLandIncoming = $landCalculator->getTotalLandIncoming($selectedDominion) + 20;
                        @endphp
                        <p>You also have <b>60 acres of plains</b> incoming.</p>
                        <p>Additionally, you can take one land bonus during protection to gain 20 acres of your race's home land.</p>
                        <p>Common Percentages of {{ $totalLandIncoming }}:</p>
                        <ul>
                            <li>3.5% - {{ round(0.035 * $totalLandIncoming, 2) }}</li>
                            <li>5% - {{ round(0.05 * $totalLandIncoming, 2) }}</li>
                            <li>10% - {{ round(0.1 * $totalLandIncoming, 2) }}</li>
                            <li>18% - {{ round(0.18 * $totalLandIncoming, 2) }}</li>
                            <li>20% - {{ round(0.2 * $totalLandIncoming, 2) }}</li>
                        </ul>
                        <p>If you use your incoming plains to build smithies, then you'll only need {{ rceil(0.18 * $totalLandIncoming) - 60 }} now to reach the maximum of 18%.</p>
                    @endif
                </div>
            </div>
        </div>

    </div>
@endsection

@push('inline-scripts')
    <script type="text/javascript">
        (function ($) {
            var submitButtonElement = $('button[type=submit]');
            var totalBuildingsElement = $('#total_buildings');
            var totalLandElement = $('#total_land');

            function sumBuildingInputs() {
                var total = 0;
                $('input[name*="construct"]').each(function() {
                    total += parseInt($(this).val()) || 0;
                });
                return total;
            }

            function updateTotal() {
                var total = sumBuildingInputs();
                totalBuildingsElement.text(total);
                var expectedTotal = parseInt(totalLandElement.text());
                if (total == expectedTotal) {
                    totalBuildingsElement.removeClass('text-red');
                    totalBuildingsElement.addClass('text-green');
                    submitButtonElement.removeAttr('disabled');
                } else {
                    totalBuildingsElement.removeClass('text-green');
                    totalBuildingsElement.addClass('text-red');
                    submitButtonElement.attr('disabled', 'disabled');
                }
            }

            updateTotal();

            $('input[name*="construct"]').on('change keyup', function() {
                updateTotal();
            });
        })(jQuery);
    </script>
@endpush
