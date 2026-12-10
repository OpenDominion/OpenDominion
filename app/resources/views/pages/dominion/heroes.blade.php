@extends('layouts.master')

@section('page-header', 'Heroes')

@section('content')
    <div class="row">

        <div class="col-sm-12 col-md-9">
            @if ($hero === null)
                <form action="{{ route('dominion.heroes.create') }}" method="post" role="form">
                    @csrf
                    <div class="card card-primary">
                    <div class="card-header">
                        <span class="card-title"><i class="ra ra-knight-helmet"></i> Heroes</span>
                    </div>
                    <div class="card-body">
                        <div class="row">
                            <div class="col-md-6">
                                <div class="row mb-3">
                                    <label class="col-sm-3 col-form-label">Name</label>
                                    <div class="col-sm-9">
                                        <div class="input-group">
                                            <input name="name" id="name" class="form-control" />
                                            <button id="randomize" class="btn btn-secondary" type="button">Randomize</button>
                                        </div>
                                    </div>
                                </div>
                                <div class="row mb-3">
                                    <label class="col-sm-3 col-form-label">Class</label>
                                    <div class="col-sm-9">
                                        <select name="class" class="form-select">
                                            @foreach ($heroHelper->getBasicClasses() as $class)
                                                <option value="{{ $class['key'] }}">
                                                    {{ $class['name'] }} - experience from {{ $heroHelper->getClassExperienceSourcesDisplay($class) }}
                                                </option>
                                            @endforeach
                                        </select>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="card-footer">
                        <button type="submit" class="btn btn-primary" {{ $selectedDominion->isLocked() ? 'disabled' : null }}>Create Hero</button>
                    </div>
                </div>

                <div class="card">
                    <div class="card-header">
                        <span class="card-title">Skill Bonuses</span>
                    </div>
                    <div class="card-body table-responsive">
                            <table class="table">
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
                                        <tr>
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
                </form>
            @else
                <div class="card card-primary">
                    <div class="card-header">
                        <span class="card-title"><i class="ra ra-knight-helmet"></i> Heroes</span>
                    </div>
                    <div class="card-body">
                        @php
                            $heroLevel = $heroCalculator->getHeroLevel($hero);
                            $unlockedUpgrades = $hero->upgrades->pluck('key')->all();
                            $upgradeTypesByLevel = $heroHelper->getUpgradeTypesByLevel($hero->class);
                            $dominionSlots = [];
                            foreach ($heroCalculator->getUpgradeSlots($hero) as $level => $upgrade) {
                                $dominionSlots[$level] = ['upgrade' => $upgrade, 'types' => $upgradeTypesByLevel[$level] ?? []];
                            }
                            $dominionUpgrades = $heroHelper->getHeroUpgradesByClass($hero->class)->where('active', true);
                            $loadoutSlotTypes = \OpenDominion\HeroCombat\Content\Loadouts\LoadoutSlot::cases();
                            $loadout = $heroCalculator->getLoadout($hero);
                            $loadoutStatBonuses = $heroCalculator->getLoadoutStatBonuses($hero);
                            $availableLoadoutOptions = $heroCalculator->getAvailableLoadoutOptions($hero);
                            $equippedLoadoutKeys = collect($loadout)->flatten()->pluck('key')->all();
                            $loadoutTiles = [];
                            foreach ($loadoutSlotTypes as $loadoutSlot) {
                                for ($index = 0; $index < $loadoutSlot->capacity(); $index++) {
                                    $loadoutTiles[] = [
                                        'slot' => $loadoutSlot,
                                        'option' => $loadout[$loadoutSlot->value][$index] ?? null,
                                        'available' => $index < $heroCalculator->getLoadoutSlotCapacity($hero, $loadoutSlot) && $heroCalculator->getAvailableLoadoutOptions($hero, $loadoutSlot) !== [],
                                        'enabled' => $heroCalculator->isLoadoutSlotEnabled($loadoutSlot),
                                        'index' => $index,
                                    ];
                                }
                            }
                            $passiveBonusMultiplier = $heroCalculator->getPassiveBonusMultiplier($selectedDominion);
                            $skillPoints = $heroCalculator->renownToSkillPoints($heroCalculator->getAvailableRenown($hero));
                            $wholeSkillPoints = (int) floor($skillPoints);
                            $skillPointProgress = (int) floor(round(($skillPoints - $wholeSkillPoints) * 100, 6));
                            $maxSkillRank = $heroCalculator->getMaxSkillRank($hero);
                            $shrineBonus = $heroCalculator->getShrineMultiplierBonus($selectedDominion);
                            $skillPointsPerLevel = $heroCalculator->renownToSkillPoints($heroCalculator->getLevelUpRenown($selectedDominion));
                            $rankedSkills = [];
                            $unrankedSkills = [];
                            foreach ($heroHelper->getSkills() as $skill) {
                                $rank = $heroCalculator->getSkillRank($hero, $skill['key']);
                                if (!$skill['enabled'] && $rank === 0) {
                                    continue;
                                }
                                $row = [
                                    'skill' => $skill,
                                    'rank' => $rank,
                                    'description' => $heroCalculator->getPassiveDescription($hero, $skill['perk_type']),
                                    'baseBonus' => $passiveBonusMultiplier > 1 ? $heroCalculator->getPassiveBonus($hero, $skill['perk_type']) : 0,
                                    'canRankUp' => $heroCalculator->canRankUpSkill($hero, $skill['key']),
                                    'blocker' => $heroCalculator->getRankUpBlocker($hero, $skill['key']),
                                    'atMaxRank' => $rank >= \OpenDominion\Calculators\Dominion\HeroCalculator::MAX_SKILL_RANK,
                                    'atLevelCap' => $rank >= $maxSkillRank,
                                ];
                                if ($rank > 0) {
                                    $rankedSkills[] = $row;
                                } else {
                                    $unrankedSkills[] = $row;
                                }
                            }
                        @endphp
                        @include('partials.dominion.hero-banner')

                        <div class="row g-4 mt-0">
                            <div class="col-xl-6">
                                <div class="hero-section-head"><i class="ra ra-tower"></i> Dominion Bonuses</div>
                                <div class="hero-tiles">
                                    @foreach ($hero->upgrades->filter(fn ($upgrade) => $upgrade->type === 'directive' || (int) $upgrade->level === 0) as $upgrade)
                                        @include('partials.dominion.hero-upgrade-tile', ['upgrade' => $upgrade, 'level' => $upgrade->level, 'types' => [$upgrade->type]])
                                    @endforeach
                                    @foreach ($dominionSlots as $level => $slot)
                                        @include('partials.dominion.hero-upgrade-tile', ['upgrade' => $slot['upgrade'], 'level' => $level, 'types' => $slot['types']])
                                    @endforeach
                                </div>

                                <div class="hero-sub-label">
                                    Skills
                                    <span class="float-end hero-skill-points" data-skill-points="{{ $wholeSkillPoints }}">
                                        <b>{{ number_format($wholeSkillPoints) }}</b> {{ Str::plural('skill point', $wholeSkillPoints) }}
                                        @if ($skillPointProgress > 0)
                                            <span class="progress hero-skill-point-progress" role="progressbar" aria-label="Progress toward the next skill point" aria-valuenow="{{ $skillPointProgress }}" aria-valuemin="0" aria-valuemax="100" title="{{ $skillPointProgress }}% toward the next skill point" data-bs-toggle="tooltip" data-skill-point-progress="{{ $skillPointProgress }}">
                                                <span class="progress-bar" style="width: {{ $skillPointProgress }}%"></span>
                                            </span>
                                        @endif
                                        @if ($shrineBonus > 0)
                                            · <span title="Includes +{{ number_format($shrineBonus * 100, 1) }}% from shrines" data-bs-toggle="tooltip" data-shrine-skill-point-bonus="{{ $shrineBonus * 100 }}">{{ $heroHelper->formatSkillPoints($skillPointsPerLevel) }} per level</span>
                                        @endif
                                    </span>
                                </div>
                                <div class="hero-classes">
                                    @foreach ($rankedSkills as $row)
                                        @include('partials.dominion.hero-skill-row', ['row' => $row])
                                    @endforeach
                                    @if ($unrankedSkills)
                                        <div class="collapse{{ $rankedSkills ? '' : ' show' }}" id="hero-unranked-skills">
                                            @foreach ($unrankedSkills as $row)
                                                @include('partials.dominion.hero-skill-row', ['row' => $row])
                                            @endforeach
                                        </div>
                                        @if ($rankedSkills)
                                            <button type="button" class="hero-classes-toggle collapsed" data-bs-toggle="collapse" data-bs-target="#hero-unranked-skills" aria-expanded="false" aria-controls="hero-unranked-skills">
                                                <span class="when-collapsed">Show {{ count($unrankedSkills) }} more skills</span>
                                                <span class="when-expanded">Show fewer skills</span>
                                            </button>
                                        @endif
                                    @endif
                                </div>
                                <div class="hero-classes-note">
                                    Each rank costs 1 skill point and can't exceed your hero's level ({{ $maxSkillRank }}).
                                    @if ($passiveBonusMultiplier > 1)
                                        Your hero bonuses are being increased by {{ number_format(($passiveBonusMultiplier - 1) * 100, 2) }}%.
                                    @endif
                                </div>
                            </div>

                            <div class="col-xl-6">
                                <div class="hero-section-head"><i class="ra ra-axe"></i> Hero Battles</div>
                                <div class="hero-tiles">
                                    @foreach ($loadoutTiles as $tile)
                                        @include('partials.dominion.hero-loadout-tile', $tile)
                                    @endforeach
                                </div>
                                <div class="hero-stats">
                                    <div class="hero-stat hero-stat-rating" title="PvP rating, with your Win - Loss - Draw record" data-bs-toggle="tooltip">
                                        <div class="hero-stat-label">Rating</div>
                                        <div class="hero-stat-value">{{ $hero->combat_rating }}</div>
                                        <div class="hero-stat-change">{{ sprintf('%s-%s-%s', $hero->stat_combat_wins, $hero->stat_combat_losses, $hero->stat_combat_draws) }}</div>
                                    </div>
                                    @foreach ($heroCalculator->getHeroCombatStats($hero) as $stat => $value)
                                        @php($statBonus = $loadoutStatBonuses[$stat] ?? 0)
                                        <div class="hero-stat" title="{{ $heroHelper->getCombatStatTooltip($stat) }}" data-bs-toggle="tooltip">
                                            <div class="hero-stat-label">{{ ucwords($stat) }}</div>
                                            <div class="hero-stat-value">{{ $value }}</div>
                                            <div @class(['hero-stat-change', 'text-green' => $statBonus > 0, 'text-red' => $statBonus < 0])>{{ $statBonus ? sprintf('%+g', $statBonus) : '' }}</div>
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <form action="{{ route('dominion.heroes') }}" method="post" role="form" class="disable-after-click" id="hero-upgrades">
                    @csrf
                    <div class="card">
                        <div class="card-header">
                            <span class="card-title"><i class="ra ra-tower me-1"></i> Hero Upgrades</span>
                        </div>
                        <div class="card-body table-responsive">
                            <table class="table hero-upgrades-table">
                                <colgroup>
                                    <col width="40">
                                    <col width="45">
                                    <col width="200">
                                    <col width="60">
                                    <col>
                                </colgroup>
                                <thead>
                                    <tr>
                                        <th></th>
                                        <th></th>
                                        <th>Name</th>
                                        <th>Level</th>
                                        <th>Description</th>
                                    </tr>
                                </thead>
                                @foreach ($dominionUpgrades as $upgrade)
                                    <tr class="hero-upgrade {{ $heroCalculator->canUnlockUpgrade($hero, $upgrade) ? 'text-default' : 'text-muted' }}" data-level="{{ $upgrade->type === 'directive' || (int) $upgrade->level === 0 ? '--' : $upgrade->level }}">
                                        <td class="text-center{{ in_array($upgrade->key, $unlockedUpgrades) ? ' text-green' : null }}">
                                            @if (in_array($upgrade->key, $unlockedUpgrades))
                                                <i class="fa fa-check"></i>
                                            @else
                                                <input type="radio" class="form-check-input" name="key" id="upgrade_{{ $upgrade->key }}" value="{{ $upgrade->key }}" {{ $heroCalculator->canUnlockUpgrade($hero, $upgrade) ? null : 'disabled' }}>
                                            @endif
                                        </td>
                                        <td>
                                            <i class="ra ra-fw {{ $upgrade->icon }}" style="font-size: 24px;" title="{{ ucwords($upgrade->type) }}" data-bs-toggle="tooltip"></i>
                                        </td>
                                        <td>
                                            <label for="upgrade_{{ $upgrade->key }}" style="font-weight: normal;">
                                                {{ $upgrade->name }}
                                            </label>
                                        </td>
                                        <td>
                                            {{ $upgrade->type === 'directive' || (int) $upgrade->level === 0 ? '--' : $upgrade->level }}
                                        </td>
                                        <td>
                                            <label for="upgrade_{{ $upgrade->key }}" style="font-weight: normal;">
                                                {!! $heroHelper->getUpgradeDescription($upgrade, '<br/>') !!}
                                            </label>
                                        </td>
                                    </tr>
                                @endforeach
                            </table>
                        </div>
                        <div class="card-footer">
                            <button type="submit" class="btn btn-primary" {{ (!$heroCalculator->getUnlockableUpgradeCount($hero) || $selectedDominion->isLocked()) ? 'disabled' : null }}>Unlock</button>
                        </div>
                    </div>
                </form>

                <form action="{{ route('dominion.heroes.loadout') }}" method="post" role="form" class="disable-after-click" id="hero-loadout">
                    @csrf
                    <div class="card">
                        <div class="card-header">
                            <span class="card-title"><i class="ra ra-axe me-1"></i> Combat Loadout</span>
                        </div>
                        <div class="card-body table-responsive">
                            <p>Your hero brings this loadout into every battle, including when a realmmate borrows your hero. You can change it at any time; battles already underway are not affected.</p>
                            @foreach ($loadoutSlotTypes as $loadoutSlot)
                                @if (!$heroCalculator->isLoadoutSlotEnabled($loadoutSlot))
                                    <div class="hero-sub-label">{{ $loadoutSlot->label() }} (coming soon)</div>
                                    @continue
                                @endif
                                @php($isMultiple = $loadoutSlot->capacity() > 1)
                                @php($slotCapacity = $heroCalculator->getLoadoutSlotCapacity($hero, $loadoutSlot))
                                <div class="hero-sub-label">{{ $loadoutSlot->label() }} ({{ $slotCapacity > 1 ? 'choose up to ' . $slotCapacity : 'choose 1' }}{{ $slotCapacity < $loadoutSlot->capacity() ? '; ' . strtolower($heroHelper->getLoadoutSlotRequirement($loadoutSlot, $slotCapacity)) . ' for another' : '' }})</div>
                                <table class="table hero-upgrades-table">
                                    <colgroup>
                                        <col width="40">
                                        <col width="45">
                                        <col width="200">
                                        <col>
                                    </colgroup>
                                    <thead>
                                        <tr>
                                            <th></th>
                                            <th></th>
                                            <th>Name</th>
                                            <th>Description</th>
                                        </tr>
                                    </thead>
                                    @if (!$isMultiple)
                                        <tr class="hero-loadout-option" data-slot="{{ $loadoutSlot->value }}">
                                            <td class="text-center">
                                                <input type="radio" class="form-check-input" name="{{ $loadoutSlot->value }}" id="loadout_{{ $loadoutSlot->value }}_none" value="" {{ $loadout[$loadoutSlot->value] === [] ? 'checked' : null }}>
                                            </td>
                                            <td></td>
                                            <td colspan="2">
                                                <label for="loadout_{{ $loadoutSlot->value }}_none" style="font-weight: normal;">None</label>
                                            </td>
                                        </tr>
                                    @endif
                                    @php($relicOptions = $loadoutSlot === \OpenDominion\HeroCombat\Content\Loadouts\LoadoutSlot::Gear ? $heroCalculator->getRelicLoadoutOptions($hero) : [])
                                    @php($relicsByKey = $selectedDominion->relics->keyBy(fn ($relic) => $relic->loadoutKey()))
                                    @foreach ($heroHelper->getLoadoutOptions($loadoutSlot) + $relicOptions as $option)
                                        @php($isAvailable = isset($availableLoadoutOptions[$option->key]))
                                        @php($relic = $relicsByKey->get($option->key))
                                        <tr class="hero-loadout-option {{ $isAvailable ? 'text-default' : 'text-muted' }}" data-slot="{{ $loadoutSlot->value }}" {{ $isAvailable ? 'data-available' : null }}>
                                            <td class="text-center">
                                                <input
                                                    type="{{ $isMultiple ? 'checkbox' : 'radio' }}"
                                                    class="form-check-input"
                                                    name="{{ $loadoutSlot->value }}{{ $isMultiple ? '[]' : null }}"
                                                    id="loadout_{{ $option->key }}"
                                                    value="{{ $option->key }}"
                                                    {{ in_array($option->key, $equippedLoadoutKeys) ? 'checked' : null }}
                                                    {{ $isAvailable ? null : 'disabled data-locked' }}
                                                >
                                            </td>
                                            <td>
                                                <i class="ra ra-fw {{ $option->icon }}" style="font-size: 24px;" title="{{ $loadoutSlot->label() }}" data-bs-toggle="tooltip"></i>
                                            </td>
                                            <td>
                                                <label for="loadout_{{ $option->key }}" style="font-weight: normal;" @if ($relic) class="{{ app(\OpenDominion\Helpers\RelicHelper::class)->getRarityClass($relic->rarity) }}" @endif>
                                                    {{ $heroHelper->getLoadoutOptionName($option) }}
                                                </label>
                                                @if ($relic)
                                                    <br/><small class="text-muted">{{ $relic->is_bound ? 'Bound' : 'Binds when equipped: it can no longer be sold or stolen' }}</small>
                                                @endif
                                            </td>
                                            <td>
                                                <label for="loadout_{{ $option->key }}" style="font-weight: normal;">
                                                    {{ $heroHelper->getLoadoutOptionDescription($option) }}
                                                    @include('partials.dominion.hero-rules-tooltip', ['option' => $option])
                                                    @if (!$isAvailable || $heroHelper->isSignatureLoadoutOption($option))
                                                        <br/><small class="text-muted">{{ $heroHelper->getLoadoutOptionRequirement($option) }}</small>
                                                    @endif
                                                </label>
                                            </td>
                                        </tr>
                                    @endforeach
                                </table>
                            @endforeach
                        </div>
                        <div class="card-footer">
                            <button type="submit" class="btn btn-primary" {{ $selectedDominion->isLocked() ? 'disabled' : null }}>Save Loadout</button>
                        </div>
                    </div>
                </form>
            @endif
        </div>

        <div class="col-sm-12 col-md-3">
            <div class="card">
                <div class="card-header">
                    <span class="card-title">Information</span>
                </div>
                <div class="card-body">
                    @php($heroClass = $hero?->class === null ? null : $heroHelper->getClasses()->get($hero->class))
                    @if ($heroClass !== null)
                        <p>As a {{ $heroClass['name'] }}, your hero gains:</p>
                        <ul data-hero-experience-rates>
                            @foreach ($heroHelper->getClassExperienceRates($heroClass) as $rate)
                                <li>{{ $rate }}</li>
                            @endforeach
                            @if ($heroCalculator->getClassOpsXpCap($heroClass) > 0)
                                <li>up to {{ number_format($heroCalculator->getClassOpsXpCap($heroClass)) }} XP a day from operations and spells</li>
                            @endif
                            <li>10 XP per bounty</li>
                        </ul>
                    @else
                        <p>Your hero's class decides where it gains experience:</p>
                        <ul>
                            @foreach ($heroHelper->getBasicClasses() as $class)
                                <li><b>{{ $class['name'] }}</b>: {{ $heroHelper->getClassExperienceSourcesDisplay($class) }}</li>
                            @endforeach
                        </ul>
                    @endif
                    <p>Each hero level gives 1 skill point, and shrines add up to 200% more (up to 3 skill points) when the level is gained. Spend 1 skill point to raise a skill one rank. A skill's rank can't exceed your hero's level, up to rank {{ \OpenDominion\Calculators\Dominion\HeroCalculator::MAX_SKILL_RANK }}. Every skill gives its full bonus, and rank {{ \OpenDominion\HeroCombat\Content\Loadouts\HeroSkillLoadouts::SIGNATURE_RANK }} unlocks its signature for your combat loadout. Ranks are <b>permanent</b>.</p>
                    <p>Before the round starts you can change class freely. After that, your hero can change class once: it keeps its level and upgrades but loses its progress toward the next level, every skill rank is refunded, and {{ number_format(\OpenDominion\Calculators\Dominion\HeroCalculator::CLASS_CHANGE_RENOWN_LOSS * 100) }}% of its skill points are lost for good. A Scion cannot invade or change class again.</p>
                    @if ($hero !== null)
                        <p id="hero-class-change">
                            @if ($heroCalculator->getAvailableClassChanges($hero)->isNotEmpty())
                                <a href="{{ route('dominion.heroes.class') }}" class="btn btn-secondary btn-sm">Change class</a>
                            @elseif ($hero->class === 'scion')
                                <i>A Scion cannot change class.</i>
                            @elseif ($heroCalculator->hasChangedClass($hero))
                                <i>Your hero has changed class this round.</i>
                            @else
                                <i>There is no class your hero can change to right now.</i>
                            @endif
                        </p>
                    @endif
                    <p>All hero upgrades are <b>permanent</b>, but your combat loadout can be changed at any time.</p>
                </div>
            </div>

            <div class="card">
                <div class="card-header">
                    <span class="card-title">Levels</span>
                </div>
                <div class="card-body">
                    <table class="table table-sm table-striped mb-0" id="hero-levels">
                        <thead>
                            <tr>
                                <th>Level</th>
                                <th class="text-end">XP</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($heroCalculator->getExperienceLevels()->where('level', '>', 0) as $level)
                                <tr @class(['table-active fw-bold' => $hero !== null && $level['level'] == $heroCalculator->getHeroLevel($hero)]) data-level="{{ $level['level'] }}">
                                    <td>{{ $level['level'] }}</td>
                                    <td class="text-end">{{ number_format($level['xp']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>

        </div>

    </div>
@endsection

@push('inline-scripts')
    <script type="text/javascript">
        (function ($) {
            const names = @json($heroHelper->getNamesByRace($selectedDominion->race->key));

            var buttonElement = $('#randomize'),
                nameElement = $('#name');

            function randomizeName() {
                var random = names[Math.floor(Math.random() * names.length)];
                nameElement.val(random);
            }

            buttonElement.click(function() {
                randomizeName();
            });

            var upgradeRadios = $('input[type=radio][name=key]');
            upgradeRadios.change(function() {
                $('.hero-upgrade').removeClass('danger');
                var level = $(this).parent().parent().data('level');
                $('.hero-upgrade[data-level='+level+']').addClass('danger');
                $(this).parent().parent().removeClass('danger');
            });

            $('.hero-tile-open[data-upgrade-level]').click(function (event) {
                var rows = $('.hero-upgrade[data-level=' + $(this).data('upgrade-level') + ']');
                if (!rows.length) {
                    return;
                }
                event.preventDefault();
                rows[0].scrollIntoView({ behavior: 'smooth', block: 'center' });
                rows.removeClass('hero-upgrade-highlight');
                setTimeout(function () {
                    rows.addClass('hero-upgrade-highlight');
                });
            });

            $('.hero-tile-open[data-loadout-slot]').click(function (event) {
                var rows = $('.hero-loadout-option[data-available][data-slot=' + $(this).data('loadout-slot') + ']');
                if (!rows.length) {
                    return;
                }
                event.preventDefault();
                rows[0].scrollIntoView({ behavior: 'smooth', block: 'center' });
                rows.removeClass('hero-upgrade-highlight');
                setTimeout(function () {
                    rows.addClass('hero-upgrade-highlight');
                });
            });

            var gearCheckboxes = $('input[type=checkbox][name="gear[]"]');
            var maximumGear = {{ isset($hero) ? $heroCalculator->getLoadoutSlotCapacity($hero, \OpenDominion\HeroCombat\Content\Loadouts\LoadoutSlot::Gear) : 0 }};

            function limitGear() {
                var atLimit = gearCheckboxes.filter(':checked').length >= maximumGear;
                gearCheckboxes.not('[data-locked]').not(':checked').prop('disabled', atLimit);
            }

            gearCheckboxes.change(limitGear);
            limitGear();

            randomizeName();
        })(jQuery);
    </script>
@endpush
