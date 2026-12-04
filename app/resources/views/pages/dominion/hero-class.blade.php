@extends('layouts.master')

@section('page-header', 'Heroes')

@section('content')
    @php
        $roundStarted = $selectedDominion->round->hasStarted();
        $currentLevel = (int) $heroCalculator->getHeroLevel($hero);
        $currentRenown = $heroCalculator->getAvailableRenown($hero);
        $currentMaxRank = $heroCalculator->getMaxSkillRank($hero);
        $skills = $heroHelper->getSkills();
    @endphp
    <div class="row">

        <div class="col-sm-12 col-md-9">
            <div class="card card-primary">
                <div class="card-header">
                    <span class="card-title"><i class="ra ra-knight-helmet"></i> Change Class</span>
                    <div class="card-tools float-end">
                        <a href="{{ route('dominion.heroes') }}" class="btn btn-sm btn-secondary">Back to Heroes</a>
                    </div>
                </div>
                <div class="card-body">
                    @include('partials.dominion.hero-banner')

                    @if ($availableClasses->isEmpty())
                        <p class="mt-3 mb-0" data-class-change-unavailable>
                            @if ($hero->class === 'scion')
                                A Scion cannot change class.
                            @elseif ($heroCalculator->hasChangedClass($hero))
                                Your hero has already changed class this round.
                            @else
                                There is no class your hero can change to right now.
                            @endif
                        </p>
                    @else
                        <form action="{{ route('dominion.heroes.class') }}" method="post" class="hero-class-form mt-3" id="hero-class-form">
                            @csrf
                            <div class="row g-2 align-items-end">
                                <div class="col-sm-6 col-lg-4">
                                    <label for="hero-class-select" class="form-label">New class</label>
                                    <select name="class" id="hero-class-select" class="form-select">
                                        @foreach ($availableClasses as $class)
                                            <option value="{{ $class['key'] }}" {{ $class['key'] === $selectedClass ? 'selected' : null }}>{{ $class['name'] }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-auto">
                                    <button type="submit" class="btn btn-primary" {{ $selectedDominion->isLocked() ? 'disabled' : null }}>Change class</button>
                                </div>
                            </div>
                            <div class="form-text">
                                @if ($roundStarted)
                                    Your hero can change class <b>once</b> this round, and the change can't be undone. Read what it does below.
                                @else
                                    Changing class is free until the round starts.
                                @endif
                            </div>
                        </form>

                        @foreach ($availableClasses as $class)
                            @php
                                $preview = $previews[$class['key']];
                                $opsXpCap = $heroCalculator->getClassOpsXpCap($class);
                            @endphp
                            <div class="hero-class-preview mt-4{{ $class['key'] === $selectedClass ? '' : ' d-none' }}" data-class-preview="{{ $class['key'] }}">
                                <div class="hero-section-head"><i class="ra {{ $class['icon'] }}"></i> Becoming a {{ $class['name'] }}</div>

                                <div class="hero-stats hero-class-preview-stats">
                                    <div class="hero-stat" data-preview-stat="level">
                                        <div class="hero-stat-label">Level</div>
                                        <div class="hero-stat-value">{{ $preview['level'] }}</div>
                                        <div @class(['hero-stat-change', 'text-red' => $preview['level'] < $currentLevel])>{{ $preview['level'] !== $currentLevel ? 'now ' . $currentLevel : 'unchanged' }}</div>
                                    </div>
                                    <div class="hero-stat" data-preview-stat="experience">
                                        <div class="hero-stat-label">XP</div>
                                        <div class="hero-stat-value">{{ number_format(rfloor($preview['experience'])) }}</div>
                                        <div @class(['hero-stat-change', 'text-red' => $preview['experience'] < $hero->experience])>{{ $preview['experience'] < $hero->experience ? 'now ' . number_format(rfloor($hero->experience)) : 'unchanged' }}</div>
                                    </div>
                                    <div class="hero-stat" data-preview-stat="renown">
                                        <div class="hero-stat-label">Renown</div>
                                        <div class="hero-stat-value">{{ number_format(floor($preview['availableRenown'])) }}</div>
                                        <div @class(['hero-stat-change', 'text-green' => $preview['availableRenown'] > $currentRenown, 'text-red' => $preview['availableRenown'] < $currentRenown])>{{ floor($preview['availableRenown']) != floor($currentRenown) ? 'now ' . number_format(floor($currentRenown)) : 'unchanged' }}</div>
                                    </div>
                                    <div class="hero-stat" data-preview-stat="max-rank">
                                        <div class="hero-stat-label">Max rank</div>
                                        <div class="hero-stat-value">{{ $preview['maxSkillRank'] }}</div>
                                        <div @class(['hero-stat-change', 'text-red' => $preview['maxSkillRank'] < $currentMaxRank])>{{ $preview['maxSkillRank'] !== $currentMaxRank ? 'now ' . $currentMaxRank : 'unchanged' }}</div>
                                    </div>
                                </div>

                                @if ($preview['grantedUpgrades']->contains(fn ($upgrade) => $upgrade->getPerkValue('cannot_invade')))
                                    <div class="alert alert-danger mt-3 mb-0" data-preview-cannot-invade>
                                        <b>{{ $class['name'] }} is final.</b> Your hero can't change class again this round, and your dominion
                                        <b>cannot invade other dominions</b> for the rest of the round. Wonders and raids are still open to you.
                                    </div>
                                @endif

                                <div class="row g-4 mt-0">
                                    <div class="col-lg-6">
                                        <div class="hero-sub-label">Experience</div>
                                        <ul class="mb-0 ps-3" data-preview-experience>
                                            @foreach ($heroHelper->getClassExperienceRates($class) as $rate)
                                                <li>{{ $rate }}</li>
                                            @endforeach
                                            @if ($opsXpCap > 0)
                                                <li>Up to {{ number_format($opsXpCap) }} XP a day from operations and spells</li>
                                            @endif
                                            <li>10 XP per bounty, as every class</li>
                                        </ul>

                                        <div class="hero-sub-label">Skill ranks</div>
                                        @if (!$roundStarted)
                                            <p class="mb-0">Your skill ranks are kept.</p>
                                        @elseif ($preview['refundedRanks'] === [])
                                            <p class="mb-0">Your hero has no skill ranks to refund.</p>
                                        @else
                                            <table class="table table-sm mb-1" data-preview-refunds>
                                                <thead>
                                                    <tr>
                                                        <th>Skill</th>
                                                        <th class="text-end">Rank</th>
                                                        <th class="text-end">Renown refunded</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    @foreach ($preview['refundedRanks'] as $skillKey => $rank)
                                                        <tr data-skill="{{ $skillKey }}">
                                                            <td>{{ $skills->has($skillKey) ? $skills[$skillKey]['name'] : ucfirst($skillKey) }}</td>
                                                            <td class="text-end">{{ $rank }} → 0</td>
                                                            <td class="text-end">{{ number_format($rank * \OpenDominion\Calculators\Dominion\HeroCalculator::RENOWN_PER_RANK) }}</td>
                                                        </tr>
                                                    @endforeach
                                                </tbody>
                                            </table>
                                            <p class="mb-0 small">
                                                Every rank is refunded ({{ number_format($preview['refundedRenown']) }} Renown). Your hero's lower level is worth less Renown,
                                                so you'll have {{ number_format(floor($preview['availableRenown'])) }} to spend, on ranks up to {{ $preview['maxSkillRank'] }}.
                                            </p>
                                        @endif
                                    </div>

                                    <div class="col-lg-6">
                                        @if ($preview['grantedUpgrades']->isNotEmpty())
                                            <div class="hero-sub-label">Gained</div>
                                            <div class="hero-tiles" data-preview-granted>
                                                @foreach ($preview['grantedUpgrades'] as $upgrade)
                                                    @include('partials.dominion.hero-upgrade-tile', ['upgrade' => $upgrade, 'level' => $upgrade->level, 'types' => [$upgrade->type], 'heroLevel' => $preview['level']])
                                                @endforeach
                                            </div>
                                        @endif

                                        @if ($preview['optionalUpgrades']->isNotEmpty())
                                            <div class="hero-sub-label">Optional</div>
                                            <div class="mb-3" data-preview-optional>
                                                @foreach ($preview['optionalUpgrades'] as $upgrade)
                                                    @php($techRefund = $heroCalculator->getTechRefund($selectedDominion, $upgrade))
                                                    <div class="form-check" data-optional-upgrade="{{ $upgrade->key }}">
                                                        <input type="checkbox" class="form-check-input" form="hero-class-form" name="upgrades[{{ $class['key'] }}][]" value="{{ $upgrade->key }}" id="optional-{{ $class['key'] }}-{{ $upgrade->key }}">
                                                        <label class="form-check-label" for="optional-{{ $class['key'] }}-{{ $upgrade->key }}">
                                                            <i class="ra ra-fw {{ $upgrade->icon }}"></i> <b>{{ $upgrade->name }}:</b>
                                                            {!! $heroHelper->getUpgradeDescription($upgrade, ' ') !!}
                                                        </label>
                                                        @if ($upgrade->getPerkValue('tech_refund'))
                                                            <div class="form-text" data-tech-refund="{{ $techRefund }}">
                                                                You would get {{ number_format($techRefund) }} research points back.
                                                            </div>
                                                        @endif
                                                    </div>
                                                @endforeach
                                                <div class="form-text">Only offered with this change: it can't be taken later.</div>
                                            </div>
                                        @endif

                                        <div class="hero-sub-label">Upgrades</div>
                                        @if ($preview['clearedUpgrades']->isEmpty())
                                            <p class="mb-0">
                                                @if ($preview['keptUpgrades']->isEmpty())
                                                    Your hero has no upgrades yet.
                                                @else
                                                    All {{ $preview['keptUpgrades']->count() }} of your hero's upgrades are kept.
                                                @endif
                                            </p>
                                        @else
                                            <ul class="mb-0 ps-3" data-preview-cleared>
                                                @foreach ($preview['clearedUpgrades'] as $upgrade)
                                                    <li data-upgrade="{{ $upgrade->key }}"><span class="text-red">Cleared:</span> {{ $upgrade->name }} (level {{ $upgrade->level }})</li>
                                                @endforeach
                                                @foreach ($preview['keptUpgrades'] as $upgrade)
                                                    <li data-upgrade="{{ $upgrade->key }}">Kept: {{ $upgrade->name }}</li>
                                                @endforeach
                                            </ul>
                                            <p class="mb-0 small">A cleared level can be picked again once your hero reaches it.</p>
                                        @endif

                                        @if ($preview['unequippedLoadout'] !== [])
                                            <div class="hero-sub-label">Combat loadout</div>
                                            <ul class="mb-0 ps-3" data-preview-unequipped>
                                                @foreach ($preview['unequippedLoadout'] as $option)
                                                    <li data-option="{{ $option->key }}">{{ $heroHelper->getLoadoutOptionName($option) }} <span class="text-muted">({{ $heroHelper->getLoadoutOptionRequirement($option) }})</span></li>
                                                @endforeach
                                            </ul>
                                            <p class="mb-0 small">These leave your loadout until your hero qualifies for them again.</p>
                                        @endif
                                    </div>
                                </div>
                            </div>
                        @endforeach
                    @endif
                </div>
            </div>
        </div>

        <div class="col-sm-12 col-md-3">
            <div class="card">
                <div class="card-header">
                    <span class="card-title">Information</span>
                </div>
                <div class="card-body">
                    <p>Your hero's class decides where it gains experience.</p>
                    <p>Before the round starts, your hero can change between basic classes as often as you like, at no cost.</p>
                    <p>After the round starts, your hero can change class <b>once</b>:</p>
                    <ul>
                        <li>it drops to half its level, rounded down;</li>
                        <li>upgrades above that level are cleared;</li>
                        <li>every skill rank is refunded, so you can spend the Renown again.</li>
                    </ul>
                    <p class="mb-0">A Scion cannot invade other dominions and cannot change class again.</p>
                </div>
            </div>

            <div class="card">
                <div class="card-header">
                    <span class="card-title">Classes</span>
                </div>
                <div class="card-body">
                    <table class="table table-sm mb-0" id="hero-class-statuses">
                        @foreach ($heroHelper->getEnabledClasses() as $class)
                            @php($blocker = $heroCalculator->getClassChangeBlocker($hero, $class['key']))
                            <tr data-class="{{ $class['key'] }}" data-class-status="{{ $hero->class === $class['key'] ? 'current' : ($blocker === null ? 'available' : 'blocked') }}">
                                <td class="text-center"><i class="ra ra-fw {{ $class['icon'] }}"></i></td>
                                <td>
                                    <b>{{ $class['name'] }}</b>
                                    <div class="small text-muted">{{ ucfirst($heroHelper->getClassExperienceSourcesDisplay($class)) }}</div>
                                    @if ($hero->class === $class['key'])
                                        <div class="small">Current class</div>
                                    @elseif ($blocker !== null)
                                        <div class="small text-muted">{{ $blocker }}</div>
                                    @endif
                                    @if (isset($class['requirement_stat']) && $hero->class !== $class['key'])
                                        <div class="small text-muted">
                                            Progress: {{ number_format($selectedDominion->{$class['requirement_stat']}) }} / {{ $heroHelper->getRequirementDisplay($class) }}
                                        </div>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </table>
                </div>
            </div>
        </div>

    </div>
@endsection

@push('inline-scripts')
    <script type="text/javascript">
        (function ($) {
            $('#hero-class-select').change(function () {
                var selected = $(this).val();
                $('.hero-class-preview').each(function () {
                    $(this).toggleClass('d-none', $(this).data('class-preview') !== selected);
                });
            });
        })(jQuery);
    </script>
@endpush
