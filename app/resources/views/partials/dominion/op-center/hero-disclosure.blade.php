{{-- One disclosed hero. Snapshots stored before the class rework have inactive_classes and a single bonus instead of skills. --}}
@php
    $isLegacyHero = !isset($hero['skills']);
    $allUpgrades = $heroHelper->getHeroUpgrades();
    $cannotInvade = collect(array_keys($hero['upgrades'] ?? []))
        ->contains(fn ($key) => isset($allUpgrades[$key]) && $allUpgrades[$key]->getPerkValue('cannot_invade'));
@endphp
<h4 class="text-center">{{ $hero['name'] }}</h4>
@if ($isLegacyHero)
    <table class="table table-sm" data-hero-shape="legacy">
        <colgroup>
            <col width="30%">
            <col width="10%">
            <col width="15%">
            <col width="30%">
            <col width="15%">
        </colgroup>
        <thead>
            <tr>
                <th>Class</th>
                <th>Level</th>
                <th>Experience</th>
                <th>Bonus</th>
                <th>Amount</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td><b>{{ ucwords($hero['class']) }}</b></td>
                <td>{{ $hero['level'] }}</td>
                <td>{{ $hero['experience'] }} / {{ $hero['next_level_xp'] }}</td>
                <td>{{ ucwords(str_replace('_', ' ', $heroHelper->getPassivePerkType($hero['class']))) }}</td>
                <td>{{ number_format($hero['bonus'], 2) }}%</td>
            </tr>
            @foreach ($hero['inactive_classes'] ?? [] as $inactiveClass)
                <tr>
                    <td>{{ ucwords($inactiveClass['key']) }}</td>
                    <td>{{ $inactiveClass['level'] }}</td>
                    <td>{{ $inactiveClass['experience'] }}</td>
                    <td>{{ ucwords(str_replace('_', ' ', $heroHelper->getPassivePerkType($inactiveClass['key']))) }}</td>
                    <td>{{ number_format($inactiveClass['bonus'], 2) }}%</td>
                </tr>
            @endforeach
        </tbody>
    </table>
@else
    <table class="table table-sm" data-hero-shape="classes">
        <colgroup>
            <col width="40%">
            <col width="15%">
            <col width="25%">
            <col width="20%">
        </colgroup>
        <thead>
            <tr>
                <th>Class</th>
                <th>Level</th>
                <th>Experience</th>
                <th>Skill Points</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td>
                    <b>{{ $hero['class'] ? $heroHelper->getClassDisplayName($hero['class']) : '--' }}</b>
                    @if ($cannotInvade)
                        <span class="badge text-bg-danger" data-hero-cannot-invade>Cannot invade</span>
                    @endif
                </td>
                <td>{{ $hero['level'] }}</td>
                <td>{{ $hero['experience'] }} / {{ $hero['next_level_xp'] }}</td>
                <td data-hero-skill-points>{{ number_format(floor($hero['renown'] / \OpenDominion\Calculators\Dominion\HeroCalculator::RENOWN_PER_RANK)) }}</td>
            </tr>
        </tbody>
    </table>
    @if ($hero['skills'])
        <table class="table table-sm" data-hero-skills>
            <colgroup>
                <col width="40%">
                <col width="15%">
                <col width="25%">
                <col width="20%">
            </colgroup>
            <thead>
                <tr>
                    <th>Skill</th>
                    <th>Rank</th>
                    <th>Bonus</th>
                    <th>Amount</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($hero['skills'] as $skill)
                    <tr data-skill="{{ $skill['key'] }}">
                        <td>
                            {{ $heroHelper->getSkillDisplayName($skill['key']) }}
                            @if ($skill['rank'] >= \OpenDominion\HeroCombat\Content\Loadouts\HeroSkillLoadouts::SIGNATURE_RANK && isset(\OpenDominion\HeroCombat\Content\Loadouts\HeroSkillLoadouts::SIGNATURES[$skill['key']]))
                                <i class="ra ra-sword" title="Signature unlocked" data-bs-toggle="tooltip"></i>
                            @endif
                        </td>
                        <td>{{ $skill['rank'] }}</td>
                        <td>{{ ucwords(str_replace('_', ' ', $heroHelper->getPassivePerkType($skill['key']))) }}</td>
                        <td>{{ number_format($skill['bonus'], 2) }}%</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
@endif
@if (isset($hero['relics']))
    @include('partials.dominion.relics-disclosure-table', ['relics' => $hero['relics']])
@endif
