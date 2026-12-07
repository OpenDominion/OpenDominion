@extends('layouts.master')

@section('page-header', 'Search Dominions')

@section('content')
    <div class="row">

        <div class="col-sm-12 col-md-9">
            <div class="card card-primary">
                <div class="card-header">
                    <span class="card-title"><i class="fa fa-search"></i> Search Dominions</span>
                </div>
                <div class="card-body" id="dominion-search">
                    <div class="row no-margin">
                        <div class="col-sm-12 col-md-6 col-lg-4">
                            <div class="row mb-3">
                                <label class="col-sm-6 col-form-label text-md-end">Race:</label>
                                <div class="col-sm-6">
                                    <select class="form-select" name="race">
                                        <option value="">All</option>
                                        @foreach ($dominions->pluck('race.name')->sort()->unique() as $race)
                                            <option value="{{ $race }}">{{ $race }}</option>
                                        @endforeach
                                    </select>
                                </div>
                            </div>
                            <div class="row mb-3">
                                <label class="col-sm-6 col-form-label text-md-end">Limit:</label>
                                <div class="col-sm-6">
                                    <select class="form-select" name="range">
                                        <option value="">No Limit</option>
                                        <option value="true">My Range</option>
                                    </select>
                                </div>
                            </div>
                            <div class="row mb-3">
                                <label class="col-sm-6 col-form-label text-md-end">Bots:</label>
                                <div class="col-sm-6">
                                    <select class="form-select" name="bots">
                                        <option value="">Include</option>
                                        <option value="false">Exclude</option>
                                        <option value="true">Only</option>
                                    </select>
                                </div>
                            </div>
                        </div>
                        <div class="col-sm-12 col-lg-8">
                            <div class="row">
                                <div class="col-sm-6">
                                    <div class="row mb-3">
                                        <label class="col-sm-6 col-form-label text-md-end">Land Min:</label>
                                        <div class="col-sm-6">
                                            <input type="number" name="landMin" class="form-control form-control-sm" min="0" placeholder="0" />
                                        </div>
                                    </div>
                                    <div class="row mb-3">
                                        <label class="col-sm-6 col-form-label text-md-end">Land Max:</label>
                                        <div class="col-sm-6">
                                            <input type="number" name="landMax" class="form-control form-control-sm" placeholder="--" />
                                        </div>
                                    </div>
                                </div>
                                <div class="col-sm-6">
                                    <div class="row mb-3">
                                        <label class="col-sm-6 col-form-label text-md-end">Networth Min:</label>
                                        <div class="col-sm-6">
                                            <input type="number" name="networthMin" class="form-control form-control-sm" min="0" placeholder="0" />
                                        </div>
                                    </div>
                                    <div class="row mb-3">
                                        <label class="col-sm-6 col-form-label text-md-end">Networth Max:</label>
                                        <div class="col-sm-6">
                                            <input type="number" name="networthMax" class="form-control form-control-sm" placeholder="--" />
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <div class="btn-group w-100 mt-0">
                                <button class="btn btn-primary search-range" data-min="{{ rceil($landCalculator->getTotalLand($selectedDominion) * 0.85) }}">85%+</button>
                                <button class="btn btn-primary search-range" data-min="{{ rceil($landCalculator->getTotalLand($selectedDominion) * 0.95) }}">95%+</button>
                                <button class="btn btn-primary search-range" data-min="{{ $landCalculator->getTotalLand($selectedDominion) }}">100%+</button>
                                <button class="btn btn-info search-range" data-min="{{ rceil($landCalculator->getTotalLand($selectedDominion) * 0.40) }}" data-max="{{ rfloor($landCalculator->getTotalLand($selectedDominion) / 0.40) }}">40%</button>
                                <button class="btn btn-success search-range" data-min="{{ rceil($landCalculator->getTotalLand($selectedDominion) * 0.60) }}" data-max="{{ rfloor($landCalculator->getTotalLand($selectedDominion) / 0.60) }}">60%</button>
                                <button class="btn btn-warning search-range" data-min="{{ rceil($landCalculator->getTotalLand($selectedDominion) * 0.75) }}" data-max="{{ rfloor($landCalculator->getTotalLand($selectedDominion) / 0.75) }}">75%</button>
                            </div>
                            <div class="row mt-3">
                                <div class="col-sm-6 offset-sm-6">
                                    <button id="dominion-search" class="btn btn-block btn-primary">Search</button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="table-responsive">
                        <table class="table table-hover" id="dominions-table">
                            <colgroup>
                                <col>
                                <col width="100">
                                <col width="100">
                                <col width="100">
                                <col width="100">
                                <col width="60">
                                <col width="100" class="d-none">
                                <col width="100" class="d-none">
                            </colgroup>
                            <thead>
                                <tr>
                                    <th>Dominion</th>
                                    <th class="text-center">Realm</th>
                                    <th class="text-center">Race</th>
                                    <th class="text-center">Land</th>
                                    <th class="text-center">Networth</th>
                                    <th class="text-center"><span title="Invaded, raided or attacked a wonder within the last 12 ticks, so troops may still be out" data-bs-toggle="tooltip">Out</span></th>
                                    <th class="text-center d-none">My Range</th>
                                    <th class="text-center d-none">Bot</th>
                                </tr>
                            </thead>
                            <tbody>
                                @if ($selectedDominion->round->start_date <= now())
                                    @foreach ($dominions as $dominion)
                                        @if (!$protectionService->isUnderProtection($dominion))
                                            <tr>
                                                <td data-search="{{ $dominion->name }}" data-order="{{ $dominion->name }}">
                                                    @if ($guardMembershipService->isEliteGuardMember($dominion))
                                                        <i class="ra ra-heavy-shield ra-lg text-orange" title="Elite Guard"></i>
                                                    @elseif ($guardMembershipService->isRoyalGuardMember($dominion))
                                                        <i class="ra ra-heavy-shield ra-lg text-green" title="Royal Guard"></i>
                                                    @endif
                                                    @if ($guardMembershipService->isBlackGuardMember($dominion) && ((isset($dominion->settings['black_guard_icon']) && $dominion->settings['black_guard_icon'] == 'public') || $guardMembershipService->isBlackGuardMember($selectedDominion) || ($dominion->realm_id == $selectedDominion->realm_id)))
                                                        <i class="ra ra-fire-shield ra-lg text-purple" title="Chaos League"></i>
                                                    @endif
                                                    <a href="{{ route('dominion.op-center.show', $dominion) }}">{{ $dominion->name }}</a>
                                                    @if ($dominion->locked_at !== null)
                                                        <span class="badge text-bg-danger">Locked</span>
                                                    @elseif ($dominion->isAbandoned())
                                                        <span class="badge text-bg-warning">Abandoned</span>
                                                    @endif
                                                </td>
                                                <td class="text-center">
                                                    <a href="{{ route('dominion.realm', [$dominion->realm->number]) }}">
                                                        {{ $dominion->realm->number }}
                                                    </a>
                                                </td>
                                                <td class="text-center">
                                                    {{ $dominion->race->name }}
                                                </td>
                                                <td class="text-center" data-order="{{ $landCalculator->getTotalLand($dominion) }}" data-search="{{ $landCalculator->getTotalLand($dominion) }}">
                                                    {{ number_format($landCalculator->getTotalLand($dominion)) }}
                                                </td>
                                                <td class="text-center" data-order="{{ $networthCalculator->getDominionNetworth($dominion) }}" data-search="{{ $networthCalculator->getDominionNetworth($dominion) }}">
                                                    {{ number_format($networthCalculator->getDominionNetworth($dominion)) }}
                                                </td>
                                                @php
                                                    $lastAttackAt = $recentAttackTimes[$dominion->id] ?? null;
                                                @endphp
                                                <td class="text-center recent-attack" data-order="{{ $lastAttackAt?->timestamp ?? 0 }}">
                                                    @if ($lastAttackAt !== null)
                                                        <i class="ra ra-crossed-swords" title="{{ $selectedDominion->round->getDateTooltip($lastAttackAt->copy()) }}" data-bs-toggle="tooltip"></i>
                                                    @endif
                                                </td>
                                                <td class="d-none">
                                                    @if ($rangeCalculator->isInRange($selectedDominion, $dominion) && $selectedDominion->realm_id != $dominion->realm_id)
                                                        true
                                                    @else
                                                        false
                                                    @endif
                                                </td>
                                                <td class="d-none">
                                                    @if ($dominion->user_id == null)
                                                        true
                                                    @else
                                                        false
                                                    @endif
                                                </td>
                                            </tr>
                                        @endif
                                    @endforeach
                                @endif
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-sm-12 col-md-3">
            <div class="card">
                <div class="card-header">
                    <span class="card-title">Information</span>
                </div>
                <div class="card-body">
                    <p>Advanced search for locating dominions in other realms.</p>
                    <p>By default, it is limited to targets that you can perform actions against due to range restrictions.</p>
                    @if (!$selectedDominion->round->hasStarted())
                        <p>The current round has not started. No dominions will be listed.</p>
                    @endif
                </div>
            </div>
        </div>

    </div>
@endsection

@push('page-styles')
    <link rel="stylesheet" href="{{ asset('assets/vendor/datatables/css/dataTables.bootstrap5.css') }}">
    <style>
        #dominion-search #dominions-table_filter { display: none !important; }
    </style>
@endpush

@push('page-scripts')
    <script type="text/javascript" src="{{ asset('assets/vendor/datatables/js/jquery.dataTables.js') }}"></script>
    <script type="text/javascript" src="{{ asset('assets/vendor/datatables/js/dataTables.bootstrap5.js') }}"></script>
@endpush

@push('inline-scripts')
    <script type="text/javascript">
        $.fn.dataTable.ext.search.push(
            function(settings, data, dataIndex) {
                var race = $('select[name=race]').val();
                if (race && race != data[2]) return false;

                var landMin = parseInt($('input[name=landMin]').val());
                var landMax = parseInt($('input[name=landMax]').val());
                var land = parseFloat(data[3]) || 0;
        
                if (!(isNaN(landMin) && isNaN(landMax)) &&
                    !(isNaN(landMin) && land <= landMax) &&
                    !(landMin <= land && isNaN(landMax)) &&
                    !(landMin <= land && land <= landMax))
                {
                    return false;
                }

                var nwMin = parseInt($('input[name=networthMin]').val());
                var nwMax = parseInt($('input[name=networthMax]').val());
                var nw = parseFloat(data[4]) || 0;
        
                if (!(isNaN(nwMin) && isNaN(nwMax)) &&
                    !(isNaN(nwMin) && nw <= nwMax) &&
                    !(nwMin <= nw && isNaN(nwMax)) &&
                    !(nwMin <= nw && nw <= nwMax))
                {
                    return false;
                }

                var range = $('select[name=range]').val();
                if (range && data[6] != "true") return false;

                var bots = $('select[name=bots]').val();
                if (bots == "true" && data[7] == "false") return false;
                if (bots == "false" && data[7] == "true") return false;

                return true;
            }
        );
        (function ($) {
            var table = $('#dominions-table').DataTable({
                order: [[3, 'desc']],
                columnDefs: [
                    { targets: 5, orderSequence: ['desc', 'asc'] }
                ],
                paging: false
            });
            $('#dominion-search').click(function() {
                table.draw();
            });
            $('.search-range').click(function() {
                if ($(this).data('min')) {
                    $('input[name=landMin]').val($(this).data('min'));
                }
                if ($(this).data('max')) {
                    $('input[name=landMax]').val($(this).data('max'));
                }
            })
        })(jQuery);
    </script>
@endpush
