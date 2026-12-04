<div class="hero-class-row{{ $row['rank'] > 0 ? ' active' : ' unplayed' }}" data-skill="{{ $row['skill']['key'] }}" data-rank="{{ $row['rank'] }}">
    <i class="ra {{ $row['skill']['icon'] }}"></i>
    <div>
        <div class="hero-class-name">{{ $row['skill']['name'] }}</div>
        <div class="hero-class-bonus">
            <span class="{{ $row['rank'] > 0 ? 'text-green' : '' }}">{{ $row['description'] }}</span>
            @if ($row['baseBonus'])
                <span class="hero-class-note" title="Before your hero bonus increase" data-bs-toggle="tooltip">({{ sprintf('%+.2f%%', $row['baseBonus']) }})</span>
            @endif
        </div>
    </div>
    <span class="hero-class-level">Rank {{ $row['rank'] }}</span>
    @if (!$row['skill']['enabled'])
        <span class="hero-class-level" data-rank-up-status="retired">Retired</span>
    @else
        @php
            $rankUpStatus = $row['atMaxRank'] ? 'max-rank' : ($row['atLevelCap'] ? 'level-cap' : ($row['canRankUp'] ? 'available' : 'renown'));
            $isCapped = $row['atMaxRank'] || $row['atLevelCap'];
        @endphp
        <form action="{{ route('dominion.heroes.skills') }}" method="post" class="disable-after-click">
            @csrf
            <input type="hidden" name="skill" value="{{ $row['skill']['key'] }}">
            <span class="d-inline-block" @if ($row['blocker']) title="{{ $row['blocker'] }}" data-bs-toggle="tooltip" @endif>
                <button type="submit" class="btn btn-primary btn-sm" data-rank-up-status="{{ $rankUpStatus }}" {{ $isCapped || $selectedDominion->isLocked() ? 'disabled' : null }}>Rank up</button>
            </span>
        </form>
    @endif
</div>
