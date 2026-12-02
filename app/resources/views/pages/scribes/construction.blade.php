@extends('layouts.topnav')

@section('content')
    @include('partials.scribes.nav')
    <div class="card card-primary">
        <div class="card-header">
            <span class="card-title">Construction</span>
        </div>
        <div class="card-body">
            <div class="row">
                <div class="col-md-12">
                    <p>Buildings are the backbone of your dominion and provide you with production and various bonuses.</p>
                    <p>They can only be constructed on acres of barren land.</p>
                    <em>
                        <p>More information can be found on the <a href="https://wiki.opendominion.net/wiki/Buildings">wiki</a>.</p>
                    </em>
                </div>
            </div>
        </div>
    </div>
    <div class="card">
        <div class="card-header">
            <span class="card-title">Buildings</span>
        </div>
        <div class="card-body table-responsive">
            <div class="row">
                <div class="col-md-12">
                    <table class="table table-striped" style="margin-bottom: 0">
                        <colgroup>
                            <col>
                            <col>
                            <col>
                        </colgroup>
                        <thead>
                            <tr>
                                <th></th>
                                <th>Land</th>
                                <th>&nbsp;</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($buildingTypeWithLandType as $buildingType => $landType)
                                <tr class="{{ $buildingHelper->isDisabledByDefault($buildingType) ? 'text-muted' : null }}">
                                    <td>
                                        {{ $buildingHelper->getBuildingName($buildingType) }}
                                        @if ($buildingHelper->isDisabledByDefault($buildingType))
                                            <span class="badge text-bg-secondary">Disabled</span>
                                        @endif
                                    </td>
                                    <td>
                                        @if ($landType !== NULL)
                                            {!! $landHelper->getLandTypeIconHtml($landType) !!} {{ ucfirst($landType) }}
                                        @else
                                            Race dependant
                                        @endif
                                    </td>
                                    <td>
                                        {!! $buildingHelper->getBuildingHelpString($buildingType)  !!}
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
@endsection
