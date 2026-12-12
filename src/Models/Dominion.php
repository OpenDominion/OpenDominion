<?php

namespace OpenDominion\Models;

use Cache;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Arr;
use OpenDominion\Events\DominionSavedEvent;
use OpenDominion\Exceptions\GameException;
use OpenDominion\Services\Dominion\HistoryService;
use OpenDominion\Services\Dominion\SelectorService;

/**
 * OpenDominion\Models\Dominion
 *
 * @property int $id
 * @property int $user_id
 * @property int $round_id
 * @property int|null $pack_id
 * @property int $realm_id
 * @property int $race_id
 * @property string $name
 * @property string|null $ruler_name
 * @property int $prestige
 * @property int $peasants
 * @property int $peasants_last_hour
 * @property int $draft_rate
 * @property int $morale
 * @property int $valor
 * @property int $chaos
 * @property float $racial_value
 * @property float $spy_strength
 * @property float $wizard_strength
 * @property int $spy_mastery
 * @property int $wizard_mastery
 * @property int $resilience
 * @property int $fireball_meter
 * @property int $lightning_bolt_meter
 * @property float $relic_search_meter
 * @property bool $daily_platinum
 * @property bool $daily_land
 * @property int $daily_actions
 * @property int $resource_platinum
 * @property int $resource_food
 * @property int $resource_lumber
 * @property int $resource_mana
 * @property int $resource_ore
 * @property int $resource_gems
 * @property int $resource_tech
 * @property float $resource_boats
 * @property float $resource_ships
 * @property float $resource_warships
 * @property int $improvement_science
 * @property int $improvement_keep
 * @property int $improvement_spires
 * @property int $improvement_forges
 * @property int $improvement_walls
 * @property int $improvement_harbor
 * @property int $military_draftees
 * @property int $military_unit1
 * @property int $military_unit2
 * @property int $military_unit3
 * @property int $military_unit4
 * @property int $military_spies
 * @property int $military_assassins
 * @property int $military_wizards
 * @property int $military_archmages
 * @property int $land_plain
 * @property int $land_mountain
 * @property int $land_swamp
 * @property int $land_cavern
 * @property int $land_forest
 * @property int $land_hill
 * @property int $land_water
 * @property int $discounted_land
 * @property int $building_home
 * @property int $building_alchemy
 * @property int $building_farm
 * @property int $building_smithy
 * @property int $building_masonry
 * @property int $building_ore_mine
 * @property int $building_gryphon_nest
 * @property int $building_tower
 * @property int $building_wizard_guild
 * @property int $building_temple
 * @property int $building_diamond_mine
 * @property int $building_school
 * @property int $building_lumberyard
 * @property int $building_forest_haven
 * @property int $building_factory
 * @property int $building_guard_tower
 * @property int $building_shrine
 * @property int $building_barracks
 * @property int $building_dock
 * @property int $building_shipyard
 * @property int $highest_land_achieved
 * @property int $calculated_networth
 * @property \Illuminate\Support\Carbon|null $council_last_read
 * @property \Illuminate\Support\Carbon|null $forum_last_read
 * @property \Illuminate\Support\Carbon|null $town_crier_last_seen
 * @property \Illuminate\Support\Carbon|null $wonders_last_seen
 * @property \Illuminate\Support\Carbon|null $royal_guard_active_at
 * @property \Illuminate\Support\Carbon|null $elite_guard_active_at
 * @property \Illuminate\Support\Carbon|null $black_guard_active_at
 * @property \Illuminate\Support\Carbon|null $black_guard_inactive_at
 * @property \Illuminate\Support\Carbon|null $last_tick_at
 * @property string|null $hourly_activity
 * @property \Illuminate\Support\Carbon|null $locked_at
 * @property \Illuminate\Support\Carbon|null $abandoned_at
 * @property string|null $protection_type
 * @property int $protection_ticks
 * @property int $protection_ticks_remaining
 * @property bool $protection_finished
 * @property bool $ai_enabled
 * @property array|null $ai_config
 * @property array|null $automation_templates
 * @property int $monarchy_vote_for_dominion_id
 * @property array|null $settings
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \Illuminate\Database\Eloquent\Collection|\OpenDominion\Models\Council\Post[] $councilPosts
 * @property-read \Illuminate\Database\Eloquent\Collection|\OpenDominion\Models\Council\Thread[] $councilThreads
 * @property-read \Illuminate\Database\Eloquent\Collection|\OpenDominion\Models\Dominion\History[] $history
 * @property-read \Illuminate\Database\Eloquent\Collection|\OpenDominion\Models\Dominion\Journal[] $journals
 * @property-read \Illuminate\Database\Eloquent\Collection|\OpenDominion\Models\UserOrigin[] $origins
 * @property-read \Illuminate\Notifications\DatabaseNotificationCollection|\Illuminate\Notifications\DatabaseNotification[] $notifications
 * @property-read \OpenDominion\Models\Pack|null $pack
 * @property-read \OpenDominion\Models\Race $race
 * @property-read \OpenDominion\Models\Realm $realm
 * @property-read \OpenDominion\Models\Round $round
 * @property-read \OpenDominion\Models\User $user
 * @method static \Illuminate\Database\Eloquent\Builder|\OpenDominion\Models\Dominion active()
 * @method static \Illuminate\Database\Eloquent\Builder|\OpenDominion\Models\Dominion newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder|\OpenDominion\Models\Dominion newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder|\OpenDominion\Models\Dominion query()
 * @mixin \Eloquent
 */
class Dominion extends AbstractModel
{
    use Notifiable;

    protected $casts = [
        'prestige' => 'integer',
        'peasants' => 'integer',
        'peasants_last_hour' => 'integer',
        'draft_rate' => 'integer',
        'morale' => 'integer',
        'valor' => 'integer',
        'chaos' => 'integer',
        'racial_value' => 'float',
        'spy_strength' => 'float',
        'wizard_strength' => 'float',
        'relic_search_meter' => 'float',
        'spy_mastery' => 'integer',
        'wizard_mastery' => 'integer',
        'resilience' => 'integer',
        'daily_platinum' => 'boolean',
        'daily_land' => 'boolean',
        'daily_actions' => 'integer',
        'daily_xp' => 'float',
        'resource_platinum' => 'integer',
        'resource_food' => 'integer',
        'resource_lumber' => 'integer',
        'resource_mana' => 'integer',
        'resource_ore' => 'integer',
        'resource_gems' => 'integer',
        'resource_tech' => 'integer',
        'resource_boats' => 'float',
        'resource_ships' => 'float',
        'resource_warships' => 'float',
        'improvement_science' => 'integer',
        'improvement_keep' => 'integer',
        'improvement_spires' => 'integer',
        'improvement_forges' => 'integer',
        'improvement_walls' => 'integer',
        'improvement_harbor' => 'integer',
        'military_draftees' => 'integer',
        'military_unit1' => 'integer',
        'military_unit2' => 'integer',
        'military_unit3' => 'integer',
        'military_unit4' => 'integer',
        'military_spies' => 'integer',
        'military_assassins' => 'integer',
        'military_wizards' => 'integer',
        'military_archmages' => 'integer',
        'land_plain' => 'integer',
        'land_mountain' => 'integer',
        'land_swamp' => 'integer',
        'land_cavern' => 'integer',
        'land_forest' => 'integer',
        'land_hill' => 'integer',
        'land_water' => 'integer',
        'building_home' => 'integer',
        'building_alchemy' => 'integer',
        'building_farm' => 'integer',
        'building_smithy' => 'integer',
        'building_masonry' => 'integer',
        'building_ore_mine' => 'integer',
        'building_gryphon_nest' => 'integer',
        'building_tower' => 'integer',
        'building_wizard_guild' => 'integer',
        'building_temple' => 'integer',
        'building_diamond_mine' => 'integer',
        'building_school' => 'integer',
        'building_lumberyard' => 'integer',
        'building_forest_haven' => 'integer',
        'building_factory' => 'integer',
        'building_guard_tower' => 'integer',
        'building_shrine' => 'integer',
        'building_barracks' => 'integer',
        'building_dock' => 'integer',
        'building_shipyard' => 'integer',
        'highest_land_achieved' => 'integer',
        'calculated_networth' => 'integer',
        'council_last_read' => 'datetime',
        'forum_last_read' => 'datetime',
        'town_crier_last_seen' => 'datetime',
        'wonders_last_seen' => 'datetime',
        'royal_guard_active_at' => 'datetime',
        'elite_guard_active_at' => 'datetime',
        'black_guard_active_at' => 'datetime',
        'black_guard_inactive_at' => 'datetime',
        'last_tick_at' => 'datetime',
        'hourly_activity' => 'string',
        'locked_at' => 'datetime',
        'abandoned_at' => 'datetime',
        'protection_type' => 'string',
        'protection_ticks' => 'integer',
        'protection_ticks_remaining' => 'integer',
        'protection_finished' => 'boolean',
        'ai_enabled' => 'boolean',
        'ai_config' => 'array',
        'automation_templates' => 'array',
        'settings' => 'array',
    ];

    protected $dispatchesEvents = [
        'saved' => DominionSavedEvent::class,
    ];

    //protected $with = ['race', 'realm'];

    // Transient properties

    public $calc = null;

    /**
     * Warships sent with the attack being made or previewed. Not a column:
     * set by InvadeActionService and InvadeCalculationService, read by MilitaryCalculator.
     */
    public int $warshipsSent = 0;

    // Relations

    public function councilThreads()
    {
        return $this->hasMany(Council\Thread::class);
    }

    public function councilPosts()
    {
        return $this->hasMany(Council\Post::class);
    }

    public function events()
    {
        return $this->sourceEvents()->union($this->targetEvents());
    }

    public function journals()
    {
        return $this->hasMany(Journal::class);
    }

    public function origins()
    {
        return $this->hasMany(UserOrigin::class);
    }

    public function sourceEvents()
    {
        return $this->hasMany(GameEvent::class, 'source_id', 'id')->where('source_type', Dominion::class);
    }

    public function targetEvents()
    {
        return $this->hasMany(GameEvent::class, 'target_id', 'id')->where('target_type', Dominion::class);
    }

    public function recentInvasions()
    {
        return $this->targetEvents()
            ->where('type', 'invasion')
            ->where('created_at', '>', now()->subHours(24));
    }

    public function infoOps()
    {
        return $this->hasMany(InfoOp::class, 'target_dominion_id', 'id');
    }

    public function history()
    {
        return $this->hasMany(Dominion\History::class);
    }

    public function recentSpellCasts()
    {
        return $this->history()
            ->where('event', 'cast spell')
            ->where('created_at', '>', now()->subHours(24))
            ->orderByDesc('created_at');
    }

    public function hero()
    {
        return $this->hasOne(Hero::class);
    }

    public function relics(): HasMany
    {
        return $this->hasMany(Relic::class);
    }

    public function heroes()
    {
        return $this->hasMany(Hero::class);
    }

    public function pack()
    {
        return $this->belongsTo(Pack::class);
    }

    public function race()
    {
        return $this->belongsTo(Race::class);
    }

    public function raidContributions()
    {
        return $this->hasMany(RaidContribution::class);
    }

    public function rankings()
    {
        return $this->hasMany(DailyRanking::class);
    }

    public function realm()
    {
        return $this->belongsTo(Realm::class);
    }

    public function round()
    {
        return $this->belongsTo(Round::class);
    }

    public function spells()
    {
        return $this->belongsToMany(
            Spell::class,
            DominionSpell::class
        )
        ->withPivot('duration', 'cast_by_dominion_id')
        ->wherePivot('duration', '>', 0)
        ->withTimestamps();
    }

    public function techs()
    {
        return $this->belongsToMany(
            Tech::class,
            DominionTech::class
        )
        ->withPivot('source_type', 'source_id')
        ->withTimestamps();
    }

    public function queues()
    {
        return $this->hasMany(Dominion\Queue::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function tick()
    {
        return $this->hasOne(Dominion\Tick::class);
    }

    // Eloquent Query Scopes

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereHas('round', function (Builder $query) {
            $query->where('start_date', '<=', now())
                ->where('end_date', '>', now());
        });
    }

    public function scopeBot(Builder $query): Builder
    {
        return $query->where('user_id', null);
    }

    public function scopeHuman(Builder $query): Builder
    {
        return $query->where('user_id', '!=', null);
    }

    /**
     * Eager-loads the relations used to resolve perks, units, spells, techs,
     * and wonder effects on a Dominion. Use this whenever a Dominion is loaded
     * outside of SelectorService (e.g. an action target) so downstream
     * calculators and perk lookups don't lazy-load row by row.
     */
    public function scopeWithCachedRace(Builder $query): Builder
    {
        return $query->afterQuery(function ($dominions) {
            foreach ($dominions as $dominion) {
                $dominion->setRelation('race', Race::findWithRelationsCached($dominion->race_id));
            }
        });
    }

    public function scopeWithCachedRound(Builder $query): Builder
    {
        return $query->afterQuery(function ($dominions) {
            foreach ($dominions as $dominion) {
                $dominion->setRelation('round', Round::findCached($dominion->round_id));
            }
        });
    }

    public function scopeWithGameRelations(Builder $query): Builder
    {
        return $query->with([
            'hero',
            'hero.upgrades',
            'queues',
            'realm',
            'realm.wonders',
            'realm.wonders.perks',
            'spells',
            'spells.perks',
            'techs',
            'techs.perks',
        ])->withCachedRace()->withCachedRound();
    }

    // Methods

    // todo: move to eloquent events, see $dispatchesEvents
    public function save(array $options = [])
    {
        $recordChanges = isset($options['event']);
        if ($recordChanges) {
            $dominionHistoryService = app(HistoryService::class);
            if (isset($options['delta'])) {
                $deltaAttributes = $options['delta'];
            } else {
                $deltaAttributes = $dominionHistoryService->getDeltaAttributes($this);
            }
        }

        // Verify tick hasn't happened during this request
        if ($this->exists && !isset($options['protection'])) {
            $currentLastTickAt = $this::query()->whereKey($this->id)->value('last_tick_at');
            if ($this->last_tick_at != $currentLastTickAt) {
                throw new GameException('The Emperor is currently collecting taxes and cannot fulfill your request. Please try again.');
            }
        }

        $saved = parent::save($options);

        if ($saved && $recordChanges) {
            $extraAttributes = ['action', 'defense_reduced', 'queue', 'source_dominion_id', 'target_dominion_id', 'target_wonder_id', 'timestamp'];
            foreach ($extraAttributes as $attr) {
                if (isset($options[$attr])) {
                    $deltaAttributes[$attr] = $options[$attr];
                }
            }
            /** @noinspection PhpUndefinedVariableInspection */
            $dominionHistoryService->record($this, $deltaAttributes, $options['event']);
        }

        return $saved;
    }

    public function getDirty()
    {
        $dirty = parent::getDirty();

        $query = $this->newModelQuery();

        $dominionHistoryService = app(HistoryService::class);
        $deltaAttributes = $dominionHistoryService->getDeltaAttributes($this);

        foreach ($deltaAttributes as $attr => $value) {
            if (gettype($this->getAttribute($attr)) != 'boolean') {
                $wrapped = $query->toBase()->grammar->wrap($attr);
                $dirty[$attr] = $query->toBase()->raw("$wrapped + $value");
            }
        }

        return $dirty;
    }

    /**
     * Route notifications for the mail channel.
     *
     * @return string
     */
    public function routeNotificationForMail(): string
    {
        // todo: test this
        return $this->user->email;
    }

    /**
     * Returns whether this Dominion instance is selected by the logged in user.
     *
     * @return bool
     */
    public function isSelectedByAuthUser()
    {
        // todo: move to SelectorService
        $dominionSelectorService = app(SelectorService::class);

        $selectedDominion = $dominionSelectorService->getUserSelectedDominion();

        if ($selectedDominion === null) {
            return false;
        }

        return ($this->id === $selectedDominion->id);
    }

    /**
     * Returns whether this Dominion is locked due to abandonment, the round having ended, or administrative action.
     *
     * Locked Dominions cannot perform actions and are read-only.
     *
     * @return bool
     */
    public function isLocked()
    {
        return ($this->isAbandoned() || $this->round->hasEnded() || $this->locked_at !== null);
    }

    /**
     * Returns whether this Dominion has been abandoned.
     *
     * @return bool
     */
    public function isAbandoned()
    {
        return ($this->abandoned_at !== null && $this->abandoned_at <= now());
    }

    /**
     * Marks the dominion as having requested abandonment.
     *
     * @return void
     */
    public function requestAbandonment()
    {
        $this->abandoned_at = now()->addHours(24)->startOfHour();
    }

    /**
     * Resets the abandonment request timer.
     *
     * @return void
     */
    public function resetAbandonment(int $hours = 24)
    {
        $resetTime = now()->addHours($hours)->startOfHour();
        if ($this->abandoned_at !== null && $this->abandoned_at < $resetTime) {
            $this->abandoned_at = $resetTime;
        }
    }

    /**
     * Marks the dominion as no longer having requested abandonment.
     *
     * @return void
     */
    public function cancelAbandonment()
    {
        $this->abandoned_at = null;
    }

    /**
     * Returns the choice for monarch of a Dominion.
     *
     * @return Dominion
     */
    public function monarchVote()
    {
        return $this->hasOne(static::class, 'id', 'monarchy_vote_for_dominion_id');
    }

    /**
     * Returns whether this Dominion is the monarch for its realm.
     *
     * @return bool
     */
    public function isMonarch()
    {
        $monarch = $this->realm->monarch;
        return ($monarch !== null && $this->id == $monarch->id);
    }

    /**
     * Returns whether this Dominion is the general for its realm.
     *
     * @return bool
     */
    public function isGeneral()
    {
        $general = $this->realm->general;
        return ($general !== null && $this->id == $general->id);
    }

    /**
     * Returns whether this Dominion is the spymaster for its realm.
     *
     * @return bool
     */
    public function isSpymaster()
    {
        $spymaster = $this->realm->spymaster;
        return ($spymaster !== null && $this->id == $spymaster->id);
    }

    /**
     * Returns whether this Dominion is the magister for its realm.
     *
     * @return bool
     */
    public function isMagister()
    {
        $magister = $this->realm->magister;
        return ($magister !== null && $this->id == $magister->id);
    }

    /**
     * Returns whether this Dominion is the mage for its realm.
     *
     * @return bool
     */
    public function isMage()
    {
        $mage = $this->realm->mage;
        return ($mage !== null && $this->id == $mage->id);
    }

    /**
     * Returns whether this Dominion is the jester for its realm.
     *
     * @return bool
     */
    public function isJester()
    {
        $jester = $this->realm->jester;
        return ($jester !== null && $this->id == $jester->id);
    }

    /**
     * Returns whether this Dominion holds any poisition in its realm.
     *
     * @return bool
     */
    public function isCourtMember()
    {
        return (
            $this->isMonarch() ||
            $this->isGeneral() ||
            $this->isSpymaster() ||
            $this->isMagister() ||
            $this->isMage() ||
            $this->isJester()
        );
    }

    /**
     * Returns the key for the court seat held by a Dominion.
     *
     * @return bool
     */
    public function getCourtSeat()
    {
        if ($this->isMonarch()) {
            return 'monarch';
        }
        if ($this->isGeneral()) {
            return 'general';
        }
        if ($this->isSpymaster()) {
            return 'spymaster';
        }
        if ($this->isMagister()) {
            return 'magister';
        }
        if ($this->isMage()) {
            return 'mage';
        }
        if ($this->isJester()) {
            return 'jester';
        }
    }

    /**
     * Return a boolean whether or not the dominion has protection ticks remaining.
     */
    public function isActive(): bool
    {
        return $this->protection_ticks_remaining == 0;
    }

    /**
     * Return a boolean whether or not the dominion is in their starting building phase of protection.
     */
    public function isBuildingPhase(): bool
    {
        return $this->protection_ticks_remaining > $this->protection_ticks;
    }

    /**
     * Returns the amount of morale gained per hour.
     */
    public function getMoraleGain(): int
    {
        $moraleGain = 3;

        if ($this->morale < 80) {
            $moraleGain = 6;
        }

        return min($moraleGain, 100 - $this->morale);
    }

    public function getSpellPerks() {
        return $this->spells->flatMap(
            function ($spell) {
                return $spell->perks->map(
                    function ($perk) use ($spell) {
                        $perk->category = $spell->category;
                        return $perk;
                    }
                );
            }
        );
    }

    /**
     * @param string $key
     * @param array $types
     * @return float
     */
    public function getSpellPerkValue(string $key, array $types = ['self', 'friendly']): float
    {
        // TODO: Group by category and remove resolveSpellPerk
        $perks = $this->getSpellPerks()->whereIn('category', $types)->groupBy('key');
        if (isset($perks[$key])) {
            if ($perks[$key]->count() == 1) {
                return $perks[$key]->first()->pivot->value;
            }
            // Spell perks do not stack
            $perkValue = (float)$perks[$key]->max('pivot.value');
            if ($perkValue < 0) {
                $perkValue = (float)$perks[$key]->min('pivot.value');
            }
            return $perkValue;
        }
        return 0;
    }

    /**
     * @param string $key
     * @return float
     */
    public function getSpellPerkMultiplier(string $key): float
    {
        return ($this->getSpellPerkValue($key) / 100);
    }

    public function hasSurrealPerception(): bool
    {
        return $this->getSpellPerkValue('surreal_perception') || $this->getWonderPerkValue('surreal_perception');
    }

    protected function getTechPerks() {
        return $this->techs->flatMap(
            function ($tech) {
                return $tech->perks;
            }
        );
    }

    /**
     * @param string $key
     * @return float
     */
    public function getTechPerkValue(string $key): float
    {
        $perks = $this->getTechPerks()->groupBy('key');
        if (isset($perks[$key])) {
            return (float)$perks[$key]->sum('pivot.value');
        }
        return 0;
    }

    /**
     * @param string $key
     * @return float
     */
    public function getTechPerkMultiplier(string $key): float
    {
        return ($this->getTechPerkValue($key) / 100);
    }

    protected function getWonderPerks() {
        if ($this->realm !== null) {
            return $this->realm->wonders->flatMap(
                function ($wonder) {
                    return $wonder->perks;
                }
            );
        } else {
            return collect([]);
        }
    }

    /**
     * @param string $key
     * @return float
     */
    public function getWonderPerkValue(string $key): float
    {
        $perks = $this->getWonderPerks()->groupBy('key');
        if (isset($perks[$key])) {
            $max = (float)$perks[$key]->max('pivot.value');
            if ($max < 0) {
                return (float)$perks[$key]->min('pivot.value');
            }
            return $max;
        }
        return 0;
    }

    /**
     * @param string $key
     * @return float
     */
    public function getWonderPerkMultiplier(string $key): float
    {
        return ($this->getWonderPerkValue($key) / 100);
    }

    /**
     * Active round perks for this dominion. Transient dominions built by the
     * calculators have no round, so no round perks apply to them.
     *
     * @return \Illuminate\Support\Collection<int, RoundPerk>
     */
    protected function getRoundPerks(): \Illuminate\Support\Collection
    {
        if ($this->round === null) {
            return collect();
        }

        return $this->round->perks->filter(
            function (RoundPerk $perk) {
                return $perk->appliesTo($this);
            }
        );
    }

    /**
     * Round perks with the given key that switch a feature on or off for this
     * dominion (building toggles, treasure hunts). Unlike other round perks
     * these also apply before the round starts, so they govern protection
     * played early; alignment and day limits still apply.
     *
     * @param string $key
     * @return \Illuminate\Support\Collection<int, RoundPerk>
     */
    public function getRoundTogglePerks(string $key): \Illuminate\Support\Collection
    {
        if ($this->round === null) {
            return collect();
        }

        $day = $this->round->daysInRound();

        return $this->round->perks
            ->filter(function (RoundPerk $perk) use ($key, $day) {
                return $perk->key === $key
                    && $perk->matchesAlignment($this)
                    && $perk->isActiveOnDay($day);
            })
            ->values();
    }

    /**
     * Sum of all active round perks with the given key.
     *
     * @param string $key
     * @return float
     */
    public function getRoundPerkValue(string $key): float
    {
        return (float)$this->getRoundPerks()->where('key', $key)->sum(
            function (RoundPerk $perk) {
                return (float)$perk->value;
            }
        );
    }

    /**
     * @param string $key
     * @return float
     */
    public function getRoundPerkMultiplier(string $key): float
    {
        return ($this->getRoundPerkValue($key) / 100);
    }

    /**
     * Returns the comma-delimited parts of the first active round perk with a compound value.
     *
     * @param string $key
     * @return string[]|null
     */
    public function getRoundPerkValueParts(string $key): ?array
    {
        $perk = $this->getRoundPerks()->firstWhere('key', $key);

        return $perk?->getValueParts();
    }

    public function getSetting(string $key)
    {
        if (!Arr::has($this->settings, $key)) {
            return null;
        }

        return Arr::get($this->settings, $key);
    }

    public function inRealmAndSharesAdvisors(Dominion $target): bool
    {
        return $this->advisorAccessTo($target)->allowed();
    }

    public function advisorAccessTo(Dominion $target): Response
    {
        if ($this->id == $target->id) {
            return Response::allow();
        }

        if ($this->realm_id !== $target->realm_id) {
            return Response::deny('You are only allowed to look at dominions in your realm.');
        }

        if ($this->locked_at !== null) {
            return Response::deny('Locked dominions are not allowed to look at realm advisors.');
        }

        return $target->hasAdvisorSharingEnabledFor($this)
            ? Response::allow()
            : Response::deny('This user has opted not to share their advisors.');
    }

    /**
     * Resolve the owner's sharing preference for the government form and the access check.
     */
    public function hasAdvisorSharingEnabledFor(Dominion $viewer): bool
    {
        $override = $this->getSetting('realmadvisors.' . $viewer->id);
        if (is_bool($override)) {
            return $override;
        }

        if ($this->user === null) {
            return false;
        }

        if ($viewer->pack_id !== null && $viewer->pack_id == $this->pack_id && $this->user->getSetting('packadvisors') !== false) {
            return true;
        }

        return $this->realm->number > 0
            && $this->round->hasAssignedRealms()
            && $viewer->created_at <= $this->round->realmAssignmentDate()
            && $this->user->getSetting('realmadvisors') !== false;
    }

    public function sharesUsername(Dominion $target): bool
    {
        if ($target->user_id == null) {
            return false;
        }

        if ($this->id == $target->id) {
            return true;
        }

        // Always shared with packmates
        if ($target->pack_id !== null && $target->pack_id == $this->pack_id) {
            return true;
        }

        // Shared display name is enabled
        if ($target->user->getSetting('shareusername') !== false) {
            return true;
        }

        return false;
    }

    // Accessors

    /**
     * Get the count of unlocked techs.
     *
     * @return int
     */
    public function getTechCountAttribute(): int
    {
        return $this->techs->filter(function ($tech) {
            return $tech->pivot->source_id === null;
        })->count();
    }
}
