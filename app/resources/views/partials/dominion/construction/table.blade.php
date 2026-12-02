<table class="table">
    <colgroup>
        <col>
        <col width="10%">
        <col width="10%">
        <col width="10%">
    </colgroup>

    @foreach ($landTypesBuildingTypes as $landType => $buildingTypes)

        @if (empty($buildingTypes))
            @continue
        @endif

        <thead>
            <tr>
                <th colspan="4">
                    {{ ucfirst($landType) }}
                    <span class="float-end fw-medium">Barren: <strong>{{ number_format($landCalculator->getTotalBarrenLandByLandType($selectedDominion, $landType)) }}</strong></span>
                </th>
            </tr>
            <tr>
                <th>Building</th>
                <th class="text-center">Owned</th>
                <th class="text-center">Incoming</th>
                <th class="text-center">Build</th>
            </tr>
        </thead>

        <tbody>
            @foreach ($buildingTypes as $buildingType)
                <tr>
                    <td class="text-wrap">
                        <span data-bs-toggle="tooltip" data-bs-placement="top" title="{{ $buildingHelper->getBuildingHelpString($buildingType) }}">
                            {{ $buildingHelper->getBuildingName($buildingType) }}
                        </span>
                    </td>
                    <td class="text-center">
                        {{ $selectedDominion->{'building_' . $buildingType} }}
                        <span class="small d-block d-sm-inline">
                            ({{ number_format((($selectedDominion->{'building_' . $buildingType} / $landCalculator->getTotalLand($selectedDominion)) * 100), 1) }}%)
                        </span>
                    </td>
                    <td class="text-center">{{ number_format($queueService->getConstructionQueueTotalByResource($selectedDominion, "building_{$buildingType}")) }}</td>
                    <td class="text-center">
                        <input type="number" name="construct[building_{{ $buildingType }}]" class="form-control text-center" placeholder="0" min="0" data-max="{{ $constructionCalculator->getMaxAfford($selectedDominion) }}" value="{{ old('construct.' . $buildingType) }}" {{ ($selectedDominion->isLocked() || $buildingHelper->isBuildingDisabled($buildingType, $selectedDominion->race)) ? 'disabled' : null }}>
                    </td>
                </tr>
            @endforeach
        </tbody>

    @endforeach

</table>
