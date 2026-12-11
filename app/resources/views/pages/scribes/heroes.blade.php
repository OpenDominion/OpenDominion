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
                    <p>Each dominion can select one hero that gains experience and levels up, unlocking new upgrades. Each level gives 1 skill point, and shrines add 40% more per 1% owned when the level is gained, up to 200% (3 skill points per level) at 5% owned.</p>
                    <p>Each skill point buys one skill rank. A skill's rank can't exceed the hero's level, up to rank {{ \OpenDominion\Calculators\Dominion\HeroCalculator::MAX_SKILL_RANK }}. Every skill gives its full bonus, and rank {{ \OpenDominion\HeroCombat\Content\Loadouts\HeroSkillLoadouts::SIGNATURE_RANK }} unlocks its signature for the hero's combat loadout.</p>
                    <p>A hero's class decides where it gains experience. Invasions only count against dominions at least 75% of your size, and bounties give every class experience. Before the round starts a hero can change class freely; after that it can change once per round: it keeps its level and upgrades but loses its progress toward the next level, every skill rank is refunded, and {{ number_format(\OpenDominion\Calculators\Dominion\HeroCalculator::CLASS_CHANGE_RENOWN_LOSS * 100) }}% of its skill points are lost for good. A Scion cannot invade and cannot change class again.</p>
                    <p>A hero's combat loadout can be changed at any time.</p>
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
                                    <th>Daily ops cap</th>
                                    <th>Daily PvP battle</th>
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
                                    <td>{{ $heroCalculator->getClassOpsXpCap($class) > 0 ? number_format($heroCalculator->getClassOpsXpCap($class)) : '--' }}</td>
                                    <td>{{ isset($class['daily_battle_xp']) ? number_format($class['daily_battle_xp']) : '--' }}</td>
                                    <td>{{ $class['type'] === 'basic' ? '--' : $heroHelper->getRequirementDisplay($class) }}</td>
                                </tr>
                            @endforeach
                        </table>
                    </div>
                    @php
                        $heroLevels = $heroCalculator->getExperienceLevels()->where('level', '>', 0);
                    @endphp
                    <div class="table-responsive d-none d-lg-block">
                        <table class="table table-striped table-sm" id="hero-levels-horizontal">
                            <tbody>
                                <tr>
                                    <th>Level</th>
                                    @foreach ($heroLevels as $level)
                                        <td>{{ $level['level'] }}</td>
                                    @endforeach
                                </tr>
                                <tr>
                                    <th>XP Required</th>
                                    @foreach ($heroLevels as $level)
                                        <td>{{ number_format($level['xp']) }}</td>
                                    @endforeach
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <div class="table-responsive d-lg-none">
                        <table class="table table-striped table-sm" id="hero-levels-vertical">
                            <thead>
                                <tr>
                                    <th>Level</th>
                                    <th>XP Required</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($heroLevels as $level)
                                    <tr>
                                        <td>{{ $level['level'] }}</td>
                                        <td>{{ number_format($level['xp']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
                <div class="col-lg-4">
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
                <div class="col-lg-8">
                    <h4>Skill Bonuses</h4>
                    <div class="table-responsive">
                        <table class="table table-striped" id="hero-skill-ranks">
                            <thead>
                                <tr>
                                    <th>Rank</th>
                                    @foreach ($heroHelper->getEnabledSkills() as $skill)
                                        <th>{{ $skill['name'] }}</th>
                                    @endforeach
                                </tr>
                            </thead>
                            <tbody>
                                @foreach (range(1, \OpenDominion\Calculators\Dominion\HeroCalculator::MAX_SKILL_RANK) as $rank)
                                    <tr data-rank="{{ $rank }}">
                                        <td>{{ $rank }}</td>
                                        @foreach ($heroHelper->getEnabledSkills() as $skill)
                                            <td>{{ number_format($heroCalculator->calculatePassiveBonus($skill['perk_type'], $rank), 2) }}%</td>
                                        @endforeach
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
                <div class="col-md-12">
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
                </div>
                <div class="col-md-12">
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
@endsection
