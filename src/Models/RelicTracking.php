<?php

namespace OpenDominion\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A dominion's relic bookkeeping, one row per dominion. Progress counts toward its next info-op
 * relic find: each eligible info op that finds nothing adds a point, raising the next roll's
 * chance; a find resets it. A treasure hunt at sea keeps the maps and relics it rolled here until
 * the ships return.
 *
 * @property int $id
 * @property int $dominion_id
 * @property int $progress
 * @property array{ships: int, value: int, maps: array<string, int>, relics: array<string, int>}|null $treasure_hunt
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \OpenDominion\Models\Dominion $dominion
 */
class RelicTracking extends AbstractModel
{
    protected $table = 'relic_tracking';

    protected $casts = [
        'progress' => 'integer',
        'treasure_hunt' => 'array',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function dominion(): BelongsTo
    {
        return $this->belongsTo(Dominion::class);
    }
}
