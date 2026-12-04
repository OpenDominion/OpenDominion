@extends('layouts.topnav')

@section('content')
    @include('partials.scribes.nav')
    <div class="card card-primary">
        <div class="card-header">
            <span class="card-title">Heroes</span>
        </div>
        <div class="card-body">
            <div class="row">
                <div class="col-md-12">
                    <p>Each dominion can select one hero that gains experience and levels up, unlocking new upgrades. Each level is worth {{ number_format(\OpenDominion\Calculators\Dominion\HeroCalculator::RENOWN_PER_LEVEL) }} Renown, and shrines generate up to {{ \OpenDominion\Calculators\Dominion\HeroCalculator::SHRINE_RENOWN_PER_HOUR }} more each hour (at {{ \OpenDominion\Calculators\Dominion\HeroCalculator::SHRINE_RENOWN_MAX_RATIO * 100 }}% shrines).</p>
                    <p>Renown buys skill ranks at {{ number_format(\OpenDominion\Calculators\Dominion\HeroCalculator::RENOWN_PER_RANK) }} each. A skill's rank can't exceed the hero's level, up to rank {{ \OpenDominion\Calculators\Dominion\HeroCalculator::MAX_SKILL_RANK }}. Every skill gives its full bonus, and rank {{ \OpenDominion\HeroCombat\Content\Loadouts\HeroSkillLoadouts::SIGNATURE_RANK }} unlocks its signature for the hero's combat loadout. Ranks are permanent.</p>
                    <p>A hero's class decides where it gains experience. Invasions only count against dominions at least 75% of your size, and bounties give every class experience. Before the round starts a hero can change class freely; after that it can change once per round, which halves its level, clears upgrade picks above the new level and refunds every skill rank. A Scion cannot invade and cannot change class again.</p>
                    <p>All hero upgrades are <b>permanent</b>, but a hero's combat loadout can be changed at any time.</p>
                </div>
                <div class="col-md-12">
                    <h4>Classes</h4>
                    <div class="table-responsive">
                        <table class="table table-striped" id="hero-classes">
                            <thead>
                                <tr>
                                    <th></th>
                                    <th>Name</th>
                                    <th>Invasion<br><small class="text-muted fw-normal">per acre</small></th>
                                    <th>Exploration<br><small class="text-muted fw-normal">per acre</small></th>
                                    <th>Espionage<br><small class="text-muted fw-normal">per spy strength</small></th>
                                    <th>Magic<br><small class="text-muted fw-normal">per wizard strength</small></th>
                                    <th>Daily PvP battle</th>
                                    <th>Daily ops cap</th>
                                    <th>Requirement</th>
                                </tr>
                            </thead>
                            @foreach ($heroHelper->getEnabledClasses() as $class)
                                <tr data-class="{{ $class['key'] }}">
                                    <td style="font-size: 24px;"><i class="ra ra-fw {{ $class['icon'] }}"></i></td>
                                    <td>{{ $class['name'] }}</td>
                                    @foreach (['invasion', 'exploration', 'spy', 'magic'] as $source)
                                        <td>{{ isset($class['xp'][$source]) ? number_format($class['xp'][$source], 1) : '--' }}</td>
                                    @endforeach
                                    <td>{{ isset($class['daily_battle_xp']) ? number_format($class['daily_battle_xp']) : '--' }}</td>
                                    <td>{{ $heroCalculator->getClassOpsXpCap($class) > 0 ? number_format($heroCalculator->getClassOpsXpCap($class)) : '--' }}</td>
                                    <td>{{ $class['type'] === 'basic' ? '--' : $heroHelper->getRequirementDisplay($class) }}</td>
                                </tr>
                            @endforeach
                        </table>
                    </div>
                </div>
                <div class="col-md-4">
                    <h4>Skills</h4>
                    <div class="table-responsive">
                        <table class="table table-striped">
                            <thead>
                                <tr>
                                    <th></th>
                                    <th>Name</th>
                                    <th>Bonus per Rank</th>
                                </tr>
                            </thead>
                            @foreach ($heroHelper->getEnabledSkills() as $skill)
                                <tr>
                                    <td style="font-size: 24px;">
                                        <i class="ra ra-fw {{ $skill['icon'] }}"></i>
                                    </td>
                                    <td>{{ $skill['name'] }}</td>
                                    <td>{{ sprintf($heroHelper->getPassiveHelpString($skill['perk_type']), $heroCalculator->calculatePassiveBonus($skill['perk_type'], 1)) }}</td>
                                </tr>
                            @endforeach
                        </table>
                    </div>
                </div>
                <div class="col-md-8 table-responsive">
                    <h4>Hero Upgrades</h4>
                    <div class="table-responsive">
                        <table class="table table-striped">
                            <colgroup>
                                <col>
                                <col width="150">
                                <col>
                                <col>
                                <col>
                            </colgroup>
                            <thead>
                                <tr>
                                    <th></th>
                                    <th>Name</th>
                                    <th>Level</th>
                                    <th>Classes</th>
                                    <th>Description</th>
                                </tr>
                            </thead>
                            @foreach ($heroHelper->getHeroUpgrades()->where('active', true) as $upgrade)
                                <tr>
                                    <td style="font-size: 24px";>
                                        <i class="ra ra-fw {{ $upgrade->icon }}" title="{{ ucwords($upgrade->type) }}" data-bs-toggle="tooltip"></i>
                                    </td>
                                    <td>{{ $upgrade->name }}</td>
                                    <td>{{ $upgrade->type === 'directive' ? '--' : $upgrade->level }}</td>
                                    <td>{{ count($upgrade->classes) ? ucwords(implode(', ', $upgrade->classes)) : '--' }}</td>
                                    <td>{{ $heroHelper->getUpgradeDescription($upgrade) }}</td>
                                </tr>
                            @endforeach
                        </table>
                    </div>

                    <h4>Combat Loadout</h4>
                    @php
                        $heroCalculator = app(\OpenDominion\Calculators\Dominion\HeroCalculator::class);
                        $enabledLoadoutSlots = array_values(array_filter(\OpenDominion\HeroCombat\Content\Loadouts\LoadoutSlot::cases(), fn ($slot) => $heroCalculator->isLoadoutSlotEnabled($slot)));
                        $comingSoonLoadoutSlots = array_values(array_filter(\OpenDominion\HeroCombat\Content\Loadouts\LoadoutSlot::cases(), fn ($slot) => !$heroCalculator->isLoadoutSlotEnabled($slot)));
                        $loadoutSlotAmounts = collect($enabledLoadoutSlots)->map(fn ($slot) => match ($slot) {
                            \OpenDominion\HeroCombat\Content\Loadouts\LoadoutSlot::Technique => '1 technique',
                            \OpenDominion\HeroCombat\Content\Loadouts\LoadoutSlot::Ability => '1 ability',
                            \OpenDominion\HeroCombat\Content\Loadouts\LoadoutSlot::Gear => $slot->capacity() . ' different pieces of gear',
                        });
                    @endphp
                    <p>
                        Heroes bring {{ $loadoutSlotAmounts->join(', ', ' and ') }} into battle.
                        @if ($comingSoonLoadoutSlots !== [])
                            {{ ucfirst($heroHelper->getLoadoutSlotPhrase(array_map(fn ($slot) => $slot->value, $comingSoonLoadoutSlots))) }} are coming soon.
                        @endif
                    </p>
                    <div class="table-responsive">
                        <table class="table table-striped">
                            <colgroup>
                                <col>
                                <col width="150">
                                <col>
                                <col>
                                <col>
                            </colgroup>
                            <thead>
                                <tr>
                                    <th></th>
                                    <th>Name</th>
                                    <th>Type</th>
                                    <th>Requirement</th>
                                    <th>Description</th>
                                </tr>
                            </thead>
                            @foreach ($enabledLoadoutSlots as $loadoutSlot)
                                @foreach ($heroHelper->getLoadoutOptions($loadoutSlot) as $option)
                                    <tr>
                                        <td style="font-size: 24px;">
                                            <i class="ra ra-fw {{ $option->icon }}" title="{{ $loadoutSlot->label() }}" data-bs-toggle="tooltip"></i>
                                        </td>
                                        <td>{{ $heroHelper->getLoadoutOptionName($option) }}</td>
                                        <td>{{ $loadoutSlot->label() }}</td>
                                        <td>{{ str_replace('Requires ', '', $heroHelper->getLoadoutOptionRequirement($option)) }}</td>
                                        <td>
                                            {{ $heroHelper->getLoadoutOptionDescription($option) }}
                                            @include('partials.dominion.hero-rules-tooltip', ['option' => $option])
                                        </td>
                                    </tr>
                                @endforeach
                            @endforeach
                        </table>
                    </div>
                </div>
            </div>
            <em>
                <p>More information can be found on the <a href="https://wiki.opendominion.net/wiki/Heroes">wiki</a>.</p>
            </em>
        </div>
    </div>
    <div class="card">
        <div class="card-header">
            <span class="card-title">Levels</span>
        </div>
        <div class="card-body table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>Level</th>
                        <th>XP</th>
                        <th>Renown</th>
                        @foreach ($heroHelper->getEnabledSkills() as $skill)
                            <th>{{ $skill['name'] }} (max rank)</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($heroCalculator->getExperienceLevels() as $level)
                        @if ($level['level'] !== 0)
                            @php
                                $maxRank = min($level['level'], \OpenDominion\Calculators\Dominion\HeroCalculator::MAX_SKILL_RANK);
                            @endphp
                            <tr>
                                <td>{{ $level['level'] }}</td>
                                <td>{{ number_format($level['xp']) }}</td>
                                <td>{{ number_format($level['level'] * \OpenDominion\Calculators\Dominion\HeroCalculator::RENOWN_PER_LEVEL) }}</td>
                                @foreach ($heroHelper->getEnabledSkills() as $skill)
                                    <td>{{ number_format($heroCalculator->calculatePassiveBonus($skill['perk_type'], $maxRank), 2) }}%</td>
                                @endforeach
                            </tr>
                        @endif
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
@endsection
