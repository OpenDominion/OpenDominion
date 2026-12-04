@php
    $bannerLevel = $heroCalculator->getHeroLevel($hero);
    $bannerClassName = $hero->class ? $heroHelper->getClassDisplayName($hero->class) : 'Hero';
    $bannerClassIcon = $hero->class ? $heroHelper->getClassIcon($hero->class) : 'ra-knight-helmet';
    $bannerCurrentXp = $heroCalculator->getCurrentLevelXP($hero);
    $bannerNextXp = $heroCalculator->getNextLevelXP($hero);
    $bannerIsMaxLevel = $bannerLevel >= $heroCalculator->getExperienceLevels()->max('level');
    $bannerProgress = $bannerIsMaxLevel ? 100 : min(100, max(0, ($hero->experience - $bannerCurrentXp) / ($bannerNextXp - $bannerCurrentXp) * 100));
@endphp
<div class="hero-banner">
    <div class="hero-medallion" title="Class: {{ $bannerClassName }}" data-bs-toggle="tooltip">
        <i class="ra {{ $bannerClassIcon }}"></i>
    </div>
    <div class="hero-identity">
        <div class="hero-title">
            <span class="hero-name">{{ $hero->name }}</span>
            <span class="hero-subtitle">Level {{ $bannerLevel }} {{ $bannerClassName }}</span>
            @if ($hero->getPerkValue('cannot_invade'))
                <span class="hero-banner-badge" data-hero-cannot-invade>Cannot invade</span>
            @endif
        </div>
        <div class="hero-xp-bar"><div style="width: {{ round($bannerProgress, 1) }}%"></div></div>
        <div class="hero-xp-text">
            @if ($bannerIsMaxLevel)
                {{ number_format(rfloor($hero->experience)) }} XP · Max level
            @else
                {{ number_format(rfloor($hero->experience)) }} / {{ number_format($bannerNextXp) }} XP · {{ number_format(ceil($bannerNextXp - $hero->experience)) }} to level {{ $bannerLevel + 1 }}
            @endif
        </div>
    </div>
</div>
