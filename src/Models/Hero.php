<?php

namespace OpenDominion\Models;

use Database\Factories\HeroFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use OpenDominion\Calculators\Dominion\HeroCalculator;
use OpenDominion\Services\NotificationService;

/**
 * OpenDominion\Models\Hero
 *
 * @property int $id
 * @property int $dominion_id
 * @property string $name
 * @property string|null $class playstyle class key (vanguard, shadow, champion, scion)
 * @property int $experience
 * @property array<string, int>|null $skills skill key => rank
 * @property int $shrine_renown Renown earned from shrines on level-ups; level Renown and Renown spent on skill ranks are derived
 * @property array{technique?: string|null, ability?: string|null, gear?: string[]}|null $loadout equipped combat option keys by slot
 * @property \Illuminate\Support\Carbon|null $class_changed_at when the hero used its one class change after round start
 * @property \Illuminate\Support\Carbon|null $last_pvp_reward_at when the hero last earned its daily PvP battle experience
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \OpenDominion\Models\Dominion $dominion
 * @property-read \Illuminate\Database\Eloquent\Collection|\OpenDominion\Models\HeroBattle[] $battles
 * @method static \Illuminate\Database\Eloquent\Builder|\OpenDominion\Models\Hero newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder|\OpenDominion\Models\Hero newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder|\OpenDominion\Models\Hero query()
 * @mixin \Eloquent
 */
class Hero extends AbstractModel
{
    use HasFactory;

    protected $fillable = [
        'dominion_id',
        'name',
        'class',
        'experience',
        'skills',
        'shrine_renown',
        'loadout',
        'class_changed_at',
    ];

    protected $casts = [
        'skills' => 'array',
        'shrine_renown' => 'integer',
        'loadout' => 'array',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'class_changed_at' => 'datetime',
        'last_pvp_reward_at' => 'datetime',
    ];

    protected static function newFactory(): HeroFactory
    {
        return HeroFactory::new();
    }

    public function dominion()
    {
        return $this->belongsTo(Dominion::class);
    }

    public function battles()
    {
        return $this->belongsToMany(HeroBattle::class, HeroCombatant::class);
    }

    public function combatants()
    {
        return $this->hasMany(HeroCombatant::class);
    }

    public function queue()
    {
        return $this->hasMany(HeroBattleQueue::class);
    }

    public function combatActionRequired(): int
    {
        $ongoingBattles = $this->combatants()
            ->join('hero_battles', 'hero_battles.id', '=', 'hero_combatants.hero_battle_id')
            ->where('hero_battles.finished', false)
            ->where(function ($query) {
                $query->where('automated', null)
                    ->orWhere(function ($query) {
                        $query->where('automated', false)
                            ->where(function ($query) {
                                $query->whereNull('actions')
                                ->orWhere('actions', '[]');
                            });
                    });
            });

        return $ongoingBattles->count();
    }

    public function isInQueue(): bool
    {
        return $this->queue()->exists();
    }

    public function upgrades()
    {
        return $this->belongsToMany(
            HeroUpgrade::class,
            HeroHeroUpgrade::class
        )
        ->withTimestamps();
    }

    public function getPerks() {
        return $this->upgrades->flatMap(
            function ($upgrade) {
                return $upgrade->perks;
            }
        );
    }

    /**
     * @param string $key
     * @return float
     */
    public function getPerkValue(string $key): float
    {
        $perks = $this->getPerks()->groupBy('key');
        if (isset($perks[$key])) {
            return (float)$perks[$key]->sum('value');
        }
        return 0;
    }

    /**
     * @param string $key
     * @return float
     */
    public function getPerkMultiplier(string $key): float
    {
        return ($this->getPerkValue($key) / 100);
    }

    public function save(array $options = [])
    {
        $original = $this->getOriginal();

        if ($original && isset($original['experience'])) {
            $heroCalculator = app(HeroCalculator::class);

            $previousLevel = $heroCalculator->getExperienceLevel($original['experience']);
            $currentLevel = $heroCalculator->getHeroLevel($this);
            if ($currentLevel > $previousLevel) {
                $levelsGained = (int) ($currentLevel - $previousLevel);
                $this->shrine_renown += $heroCalculator->getShrineLevelUpRenown($this->dominion, $levelsGained);

                $notificationService = app(NotificationService::class);
                $notificationService->queueNotification('hero_level', [
                    'level' => $currentLevel,
                    'renown' => $heroCalculator->getLevelUpRenown($this->dominion, $levelsGained),
                    'unlocks' => $heroCalculator->getNewLoadoutSlots($this, $original['experience']),
                ])->sendNotifications($this->dominion, 'irregular_dominion');
            }
        }

        $saved = parent::save($options);

        return $saved;
    }
}
