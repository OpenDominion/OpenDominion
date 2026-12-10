<?php

namespace OpenDominion\Helpers;

use Illuminate\Support\Str;
use LogicException;
use OpenDominion\Calculators\Dominion\HeroCalculator;
use OpenDominion\Models\Dominion;
use OpenDominion\Models\Realm;
use OpenDominion\Models\RoundWonder;
use OpenDominion\Models\Spell;
use OpenDominion\Models\Wonder;

class NotificationHelper
{
    /** @var SpellHelper */
    protected $spellHelper;

    /** @var array|null cached notification category map */
    protected $notificationCategories = null;

    public function __construct()
    {
        $this->spellHelper = app(SpellHelper::class);
    }

    /**
     * Assembles the notification category map, memoized for the lifetime of
     * this instance.
     *
     * Building the map evaluates twelve route() lookups, and
     * partials/notification-nav.blade.php calls this twice for every unread
     * notification while rendering the header dropdown. Without the cache a
     * dominion holding twenty unread notifications costs 480 route() lookups
     * per page render; with it, twelve per request.
     *
     * The helper is resolved fresh per render rather than bound as a
     * singleton, so the cache cannot outlive the request that built it.
     */
    public function getNotificationCategories(): array
    {
        if ($this->notificationCategories !== null) {
            return $this->notificationCategories;
        }

        return $this->notificationCategories = [
            'general' => $this->getGeneralTypes(),
            'hourly_dominion' => $this->getHourlyDominionTypes(),
            'irregular_dominion' => $this->getIrregularDominionTypes(),
            'irregular_realm' => $this->getIrregularRealmTypes(),
        ];
    }

    public function getNotificationTypeLabel(string $key): string
    {
        return [
            'general' => 'General Notifications',
            'hourly_dominion' => 'Hourly Dominion Notifications',
            'irregular_dominion' => 'Irregular Dominion Notifications',
            'irregular_realm' => 'Irregular Realm Notifications',
        ][$key];
    }

    public function getGeneralTypes(): array
    {
        return [
            // updates
            // anouncements
            'generic' => [
                'label' => 'Generic emails manually sent by the administrators',
                'onlyemail' => true,
                'defaults' => ['email' => true],
            ]
        ];
    }

    public function getHourlyDominionTypes(): array
    {
        return [
            'exploration_completed' => [
                'label' => 'Land exploration completed',
                'defaults' => ['email' => false, 'ingame' => true],
                'route' => route('dominion.explore'),
                'iconClass' => 'fa fa-search text-green',
            ],
            'construction_completed' => [
                'label' => 'Building construction completed',
                'defaults' => ['email' => false, 'ingame' => true],
                'route' => route('dominion.construct'),
                'iconClass' => 'fa fa-home text-green',
            ],
            'training_completed' => [
                'label' => 'Military training completed',
                'defaults' => ['email' => false, 'ingame' => true],
                'route' => route('dominion.military'),
                'iconClass' => 'ra ra-muscle-up text-green',
            ],
            'expedition_completed' => [
                'label' => 'Treasure hunt returned',
                'defaults' => ['email' => false, 'ingame' => true],
                'route' => route('dominion.relics'),
                'iconClass' => 'fa-solid fa-sailboat text-green',
            ],
            'returning_completed' => [
                'label' => 'Units returned from battle',
                'defaults' => ['email' => false, 'ingame' => true],
                'route' => route('dominion.military'),
                'iconClass' => 'ra ra-player-dodge text-green',
            ],
            'beneficial_magic_dissipated' => [
                'label' => 'Beneficial magic effect dissipated',
                'defaults' => ['email' => false, 'ingame' => true],
                'route' => route('dominion.magic'),
                'iconClass' => 'ra ra-fairy-wand text-orange',
            ],
            'harmful_magic_dissipated' => [
                'label' => 'Harmful magic effect dissipated',
                'defaults' => ['email' => false, 'ingame' => true],
                'iconClass' => 'ra ra-fairy-wand text-green',
            ],
            'starvation_occurred' => [
                'label' => 'Starvation occurred',
                'defaults' => ['email' => false, 'ingame' => true],
                'route' => route('dominion.advisors.production'),
                'iconClass' => 'ra ra-tombstone text-red',
            ],
            'relic_found' => [
                'label' => sprintf('Search found a %s', strtolower(config('relics.name_singular'))),
                'defaults' => ['email' => false, 'ingame' => true],
                'route' => route('dominion.relics'),
                'iconClass' => 'ra ra-gem text-green',
            ],
            'relic_max_value' => [
                'label' => sprintf('A %s reached its maximum value', strtolower(config('relics.name_singular'))),
                'defaults' => ['email' => false, 'ingame' => true],
                'route' => route('dominion.relics'),
                'iconClass' => 'ra ra-gold-bar text-green',
            ],
        ];
    }

    public function getIrregularDominionTypes(): array
    {
        return [
            'realm_role_added' => [
                'label' => 'Promoted in realm',
                'defaults' => ['email' => false, 'ingame' => true],
                'route' => route('dominion.realm'),
                'iconClass' => 'ra ra-circle-of-circles text-green',
            ],
            'realm_role_removed' => [
                'label' => 'Demoted in realm',
                'defaults' => ['email' => false, 'ingame' => true],
                'route' => route('dominion.realm'),
                'iconClass' => 'ra ra-circle-of-circles text-red',
            ],
            'hero_level' => [
                'label' => 'Your hero gained a level',
                'defaults' => ['email' => false, 'ingame' => true],
                'route' => route('dominion.heroes'),
                'iconClass' => 'ra ra-knight-helmet text-green',
            ],
            'hero_battle' => [
                'label' => 'A hero battle started or ended',
                'defaults' => ['email' => false, 'ingame' => true],
                'route' => route('dominion.heroes.battles'),
                'iconClass' => 'ra ra-axe text-green',
            ],
            'realm_assignment' => [
                'label' => 'Your dominion was assigned a realm',
                'defaults' => ['email' => true, 'ingame' => true],
                'route' => function (array $routeParams) {
                    return route('dominion.realm', $routeParams);
                },
                'iconClass' => 'ra ra-circle-of-circles text-green',
            ],
            'wonder_invasion' => [
                'label' => 'You dominion was ravaged',
                'defaults' => ['email' => true, 'ingame' => true],
                'iconClass' => 'ra ra-crossed-swords text-red',
            ],
            'received_invasion' => [
                'label' => 'Your dominion was invaded',
                'defaults' => ['email' => true, 'ingame' => true],
                'route' => function (array $routeParams) {
                    return route('dominion.event', $routeParams);
                },
                'iconClass' => 'ra ra-crossed-swords text-red',
            ],
            'repelled_invasion' => [
                'label' => 'Your dominion repelled an invasion',
                'defaults' => ['email' => false, 'ingame' => true],
                'route' => function (array $routeParams) {
                    return route('dominion.event', $routeParams);
                },
                'iconClass' => 'ra ra-crossed-swords text-orange',
            ],
            'received_spy_op' => [
                'label' => 'Hostile spy operation received',
                'defaults' => ['email' => false, 'ingame' => true],
                'iconClass' => 'fa fa-user-secret text-orange',
            ],
            'repelled_spy_op' => [
                'label' => 'Hostile spy operation repelled',
                'defaults' => ['email' => false, 'ingame' => true],
                'iconClass' => 'fa fa-user-secret text-orange',
            ],
            'resource_theft' => [
                'label' => 'Resource stolen',
                'defaults' => ['email' => false, 'ingame' => true],
                'iconClass' => 'fa fa-user-secret text-orange',
            ],
            'repelled_resource_theft' => [
                'label' => 'Resource theft repelled',
                'defaults' => ['email' => false, 'ingame' => true],
                'iconClass' => 'fa fa-user-secret text-orange',
            ],
            'received_hostile_spell' => [
                'label' => 'Hostile spell received',
                'defaults' => ['email' => false, 'ingame' => true],
                'iconClass' => 'ra ra-fairy-wand text-orange',
            ],
            'repelled_hostile_spell' => [
                'label' => 'Hostile spell repelled',
                'defaults' => ['email' => false, 'ingame' => true],
                'iconClass' => 'ra ra-fairy-wand text-orange',
            ],
            'reflected_hostile_spell' => [
                'label' => 'Hostile spell reflected',
                'defaults' => ['email' => false, 'ingame' => true],
                'iconClass' => 'ra ra-fairy-wand text-green',
            ],
            'received_friendly_spell' => [
                'label' => 'Friendly spell received',
                'defaults' => ['email' => false, 'ingame' => true],
                'iconClass' => 'ra ra-fairy-wand text-green',
            ],
            'raid_rewards' => [
                'label' => 'Raid rewards received',
                'defaults' => ['email' => false, 'ingame' => true],
                'route' => route('dominion.raids'),
                'iconClass' => 'ra ra-castle-flag text-green',
            ],
            'relic_purchased' => [
                'label' => sprintf('A realmie purchased one of your listed %s', strtolower(config('relics.name_plural'))),
                'defaults' => ['email' => false, 'ingame' => true],
                'route' => route('dominion.relics'),
                'iconClass' => 'ra ra-gold-bar text-green',
            ],
            'relic_stolen' => [
                'label' => sprintf('%s stolen', config('relics.name_singular')),
                'defaults' => ['email' => false, 'ingame' => true],
                'route' => route('dominion.relics'),
                'iconClass' => 'fa fa-user-secret text-orange',
            ],
            'repelled_relic_theft' => [
                'label' => sprintf('%s theft repelled', config('relics.name_singular')),
                'defaults' => ['email' => false, 'ingame' => true],
                'iconClass' => 'fa fa-user-secret text-orange',
            ],
            'relic_break_in' => [
                'label' => sprintf('Thieves broke in but found no %s', strtolower(config('relics.name_plural'))),
                'defaults' => ['email' => false, 'ingame' => true],
                'iconClass' => 'fa fa-user-secret text-orange',
            ],
//            'scripted' => [
//                'label' => 'Land you conquered got removed due to anti-cheating mechanics (scripted)',
//                'defaults' => ['email' => false, 'ingame' => true],
//            ],
        ];
    }

    public function getIrregularRealmTypes(): array
    {
        return [
            /*
            'realmie_performed_info_ops' => [
                'label' => 'A realmie performed info ops',
                'defaults' => ['email' => false, 'ingame' => true],
            ],
            'realmie_performed_black_ops' => [
                'label' => 'A realmie performed black ops',
                'defaults' => ['email' => false, 'ingame' => true],
            ],
            'realmie_invaded_enemy_success' => [
                'label' => 'A realmie successfuly invaded an enemy',
                'defaults' => ['email' => false, 'ingame' => true],
            ],
            'realmie_invaded_enemy_fail' => [
                'label' => 'A realmie failed to invade an enemy',
                'defaults' => ['email' => false, 'ingame' => true],
            ],
            'enemy_invaded_realmie' => [
                'label' => 'An enemy invaded a realmie',
                'defaults' => ['email' => false, 'ingame' => true],
            ],
            */
            'enemy_realm_declared_war' => [
                'label' => 'An enemy realm declared war upon our realm',
                'defaults' => ['email' => false, 'ingame' => true],
                'iconClass' => 'ra ra-crossed-axes text-red',
            ],
            'declared_war_upon_enemy_realm' => [
                'label' => 'Our realm declared war upon an enemy realm',
                'defaults' => ['email' => false, 'ingame' => true],
                'iconClass' => 'ra ra-crossed-axes text-red',
            ],
            'wonder_attacked' => [
                'label' => 'A wonder our realm controls was attacked',
                'defaults' => ['email' => false, 'ingame' => true],
                'iconClass' => 'ra ra-sword text-orange',
            ],
            'wonder_destroyed' => [
                'label' => 'A wonder our realm controls was destroyed',
                'defaults' => ['email' => false, 'ingame' => true],
                'iconClass' => 'ra ra-sword text-red',
            ],
            'wonder_rebuilt' => [
                'label' => 'Our realm has destroyed a wonder',
                'defaults' => ['email' => false, 'ingame' => true],
                'iconClass' => 'ra ra-sword text-green',
            ]
            /*
            'realmie_death' => [
                'label' => 'A realmie has died',
                'defaults' => ['email' => false, 'ingame' => true],
            ],
            */
        ];
    }

    public function getDefaultUserNotificationSettings(): array
    {
        return collect($this->getNotificationCategories())->map(function ($notifications) {
            $return = [];

            foreach ($notifications as $key => $notification) {
                $return[$key] = $notification['defaults'] ?? 'nyi';
            }

            return $return;
        })->toArray();
    }

    public function getNotificationMessage(string $category, string $type, array $data): string
    {
        switch ("{$category}.{$type}") {

            case 'hourly_dominion.exploration_completed':
                $acres = array_sum($data);

                return sprintf(
                    'Exploration for %s %s of land completed.',
                    number_format($acres),
                    Str::plural('acre', $acres)
                );

            case 'hourly_dominion.construction_completed':
                $buildings = array_sum($data);

                return sprintf(
                    'Construction of %s %s completed.',
                    number_format($buildings),
                    Str::plural('building', $buildings)
                );

            case 'hourly_dominion.training_completed':
                $units = array_sum($data);

                return sprintf(
                    'Training of %s %s completed.',
                    number_format($units),
                    Str::plural('unit', $units)
                );

            case 'hourly_dominion.expedition_completed':
                $finds = [];
                if (!empty($data['maps'])) {
                    $finds[] = sprintf('%s %s', number_format($data['maps']), Str::plural('treasure map', $data['maps']));
                }
                if (!empty($data['relics'])) {
                    $finds[] = sprintf(
                        '%s %s',
                        number_format($data['relics']),
                        strtolower(config($data['relics'] === 1 ? 'relics.name_singular' : 'relics.name_plural'))
                    );
                }
                foreach ($data['resources'] ?? [] as $resource => $amount) {
                    if ($amount > 0) {
                        $finds[] = sprintf('%s %s', number_format($amount), str_replace('resource_', '', $resource));
                    }
                }

                return sprintf(
                    'Your treasure hunt returned%s.%s%s',
                    empty($finds) ? ' empty-handed' : ' with ' . Str::replaceLast(', ', ' and ', implode(', ', $finds)),
                    !empty($data['overflow']) ? ' Treasure that did not fit your inventory was traded for resources.' : '',
                    !empty($data['searchStopped']) ? ' Your inventory is now full, so Search has been turned off.' : ''
                );

            case 'hourly_dominion.returning_completed':
                $units = collect($data)->filter(
                    function ($value, $key) {
                        // Disregard prestige and research points
                        if(strpos($key, 'military_') === 0) {
                            return $value;
                        }
                    }
                )->sum();

                if ($units > 0) {
                    return sprintf(
                        '%s %s returned from battle.',
                        number_format($units),
                        Str::plural('unit', $units)
                    );
                }

                return 'Resources acquired in battle have arrived';

            case 'hourly_dominion.beneficial_magic_dissipated':
                $effects = count($data);

                return sprintf(
                    '%s beneficial magic %s dissipated.',
                    number_format($effects),
                    Str::plural('effect', $effects)
                );

            case 'hourly_dominion.harmful_magic_dissipated':
                $effects = count($data);

                return sprintf(
                    '%s harmful magic %s dissipated.',
                    number_format($effects),
                    Str::plural('effect', $effects)
                );

            case 'hourly_dominion.relic_found':
                return sprintf(
                    'Your spies have found %s: %s.%s',
                    app(RelicHelper::class)->discoveryPhrase($data['rarity'], $data['category']),
                    $data['relicName'],
                    !empty($data['searchStopped']) ? ' Search has been turned off.' : ''
                );

            case 'hourly_dominion.relic_max_value':
                $count = count($data['relicNames']);

                return sprintf(
                    '%s reached %s maximum value: %s.',
                    $count === 1 ? 'One of your ' . strtolower(config('relics.name_plural')) : number_format($count) . ' of your ' . strtolower(config('relics.name_plural')),
                    $count === 1 ? 'its' : 'their',
                    implode(', ', $data['relicNames'])
                );

            case 'hourly_dominion.starvation_occurred':
                $units = array_sum($data);

                return sprintf(
                    '%s %s died due to starvation.',
                    number_format($units),
                    Str::plural('unit', $units)
                );

            case 'irregular_dominion.realm_role_added':
                return sprintf(
                    'You were promoted to %s.',
                    $data['role']
                );

            case 'irregular_dominion.realm_role_removed':
                return sprintf(
                    'You were demoted from %s.',
                    $data['role']
                );

            case 'irregular_dominion.hero_level':
                $message = sprintf('Your hero reached level %s', $data['level']);
                if (isset($data['renown'])) {
                    $skillPoints = app(HeroCalculator::class)->renownToSkillPoints($data['renown']);
                    $message .= sprintf(
                        ' and gained %s %s.',
                        app(HeroHelper::class)->formatSkillPoints($skillPoints),
                        Str::plural('skill point', $skillPoints == 1 ? 1 : 2)
                    );
                } else {
                    $message .= '.';
                }

                if (!empty($data['unlocks'])) {
                    $message .= sprintf(
                        ' New %s available for your combat loadout.',
                        app(HeroHelper::class)->getLoadoutSlotPhrase($data['unlocks'])
                    );
                }

                return $message;

            case 'irregular_dominion.hero_battle':
                return sprintf(
                    'A hero battle has %s.',
                    $data['status']
                );

            case 'irregular_dominion.realm_assignment':
                return sprintf(
                    'You have been assigned to Realm #%s.',
                    $data['realmNumber']
                );

            case 'irregular_dominion.wonder_invasion':
                $wonder = RoundWonder::findOrFail($data['sourceWonderId']);

                return sprintf(
                    '%s ravaged your lands, conquering %s acres!',
                    $wonder->wonder->name,
                    number_format($data['landLost'])
                );

            case 'irregular_dominion.received_invasion':
                $attackerDominion = Dominion::with('realm')->findOrFail($data['attackerDominionId']);

                return sprintf(
                    'An army from %s (#%s) invaded our lands, conquering %s acres! We lost %s units during the battle.',
                    $attackerDominion->name,
                    $attackerDominion->realm->number,
                    number_format($data['landLost']),
                    number_format($data['unitsLost'])
                );

            case 'irregular_dominion.repelled_invasion':
                $attackerDominion = Dominion::with('realm')->findOrFail($data['attackerDominionId']);

                return sprintf(
                    'Forces from %s (#%s) invaded our lands, but our army drove them back! We lost %s units during the battle.',
                    $attackerDominion->name,
                    $attackerDominion->realm->number,
                    number_format($data['unitsLost'])
                );

            case 'irregular_dominion.received_spy_op':
                $sourceDominion = Dominion::with('realm')->find($data['sourceDominionId']);

                switch ($data['operationKey']) {
                    case 'barracks_spy':
                        $resultString = 'A hostile presence was detected within our barracks.';
                        break;

                    case 'castle_spy':
                        $resultString = 'A hostile presence was detected within our castle.';
                        break;

                    case 'survey_dominion':
                        $resultString = 'A hostile presence was detected amongst our buildings.';
                        break;

                    case 'land_spy':
                        $resultString = 'A hostile presence was detected amongst our lands.';
                        break;

                    case 'assassinate_draftees':
                        $resultString = "{$data['damageString']} were killed while they slept in our barracks.";
                        break;

                    case 'assassinate_wizards':
                        $resultString = "{$data['damageString']} were killed while they slept in our towers.";
                        break;

                    case 'magic_snare':
                        $resultString = "Our wizards have sensed their power diminish. You lost {$data['damageString']}.";
                        break;

                    case 'sabotage_boats':
                        $resultString = "{$data['damageString']} have sunk mysteriously while docked.";
                        break;

                    case 'incite_chaos':
                        $resultString = 'Enemy spies are causing chaos in our ranks.';
                        break;

                    default:
                        throw new LogicException("Received spy op notification for operation key {$data['operationKey']} not yet implemented.");
                }

                if ($sourceDominion) {
                    return sprintf(
                        "{$resultString} Our wizards have determined that spies from %s (#%s) were responsible!",
                        $sourceDominion->name,
                        $sourceDominion->realm->number
                    );
                }

                return $resultString;

            case 'irregular_dominion.repelled_spy_op':
                $sourceDominion = Dominion::with('realm')->find($data['sourceDominionId']);

                switch ($data['operationKey']) {
                    case 'barracks_spy':
                        $where = 'within our barracks';
                        break;

                    case 'castle_spy':
                        $where = 'within our castle';
                        break;

                    case 'survey_dominion':
                        $where = 'amongst our buildings';
                        break;

                    case 'land_spy':
                        $where = 'amongst our lands';
                        break;

                    case 'assassinate_draftees':
                        $where = 'attempting to assassinate our draftees';
                        break;

                    case 'assassinate_wizards':
                        $where = 'attempting to assassinate our wizards';
                        break;

                    case 'magic_snare':
                        $where = 'attempting to sabotage our towers';
                        break;

                    case 'sabotage_boats':
                        $where = 'attempting to sabotage our boats';
                        break;

                    case 'incite_chaos':
                        $where = 'attempting to incite chaos';
                        break;

                    default:
                        throw new LogicException("Repelled spy op notification for operation key {$data['operationKey']} not yet implemented");
                }

                if (!$sourceDominion) {
                    return sprintf(
                        'Spies were discovered %s!',
                        $where
                    );
                }

                $lastPart = '';
                if ($data['unitsKilled']) {
                    $lastPart = "We executed {$data['unitsKilled']}.";
                }

                return sprintf(
                    'Spies from %s (#%s) were discovered %s! %s',
                    $sourceDominion->name,
                    $sourceDominion->realm->number,
                    $where,
                    $lastPart
                );

            case 'irregular_dominion.resource_theft':
                $sourceDominion = Dominion::with('realm')->find($data['sourceDominionId']);

                switch ($data['operationKey']) {
                    case 'steal_platinum':
                        $where = 'from our vaults';
                        break;

                    case 'steal_food':
                        $where = 'from our granaries';
                        break;

                    case 'steal_lumber':
                        $where = 'from our lumberyards';
                        break;

                    case 'steal_mana':
                        $where = 'from our towers';
                        break;

                    case 'steal_ore':
                    case 'steal_gems':
                        $where = 'from our mines';
                        break;

                    default:
                        throw new LogicException("Resource theft op notification for operation key {$data['operationKey']} not yet implemented");
                }

                if ($sourceDominion) {
                    return sprintf(
                        'Our wizards have determined that spies from %s (#%s) stole %s %s %s!',
                        $sourceDominion->name,
                        $sourceDominion->realm->number,
                        number_format($data['amount']),
                        $data['resource'],
                        $where
                    );
                }

                return sprintf(
                    'Our spies discovered %s %s missing %s!',
                    number_format($data['amount']),
                    $data['resource'],
                    $where
                );

            case 'irregular_dominion.repelled_resource_theft':
                $sourceDominion = Dominion::with('realm')->find($data['sourceDominionId']);

                switch ($data['operationKey']) {
                    case 'steal_platinum':
                        $where = 'within our vaults';
                        break;

                    case 'steal_food':
                        $where = 'within our granaries';
                        break;

                    case 'steal_lumber':
                        $where = 'within our lumberyards';
                        break;

                    case 'steal_mana':
                        $where = 'within our towers';
                        break;

                    case 'steal_ore':
                        $where = 'within our ore mines';
                        break;

                    case 'steal_gems':
                        $where = 'within our diamond mines';
                        break;

                    default:
                        throw new LogicException("Repelled resource theft op notification for operation key {$data['operationKey']} not yet implemented");
                }

                if (!$sourceDominion) {
                    return sprintf(
                        'Spies were discovered %s!',
                        $where
                    );
                }

                $lastPart = '';
                if ($data['unitsKilled']) {
                    $lastPart = "We executed {$data['unitsKilled']}.";
                }

                return sprintf(
                    'Spies from %s (#%s) were discovered %s! %s',
                    $sourceDominion->name,
                    $sourceDominion->realm->number,
                    $where,
                    $lastPart
                );

            case 'irregular_dominion.received_hostile_spell':
                $sourceDominion = Dominion::with('realm')->find($data['sourceDominionId']);

                switch ($data['spellKey']) {
                    case 'clear_sight':
                        $resultString = 'A magical presence was detected within our advisor\'s quarters.';
                        break;

                    case 'vision':
                        $resultString = 'A magical presence was detected within our schools.';
                        break;

                    case 'revelation':
                        $resultString = 'A magical presence was detected within our towers.';
                        break;

                    case 'disclosure':
                        $resultString = 'A magical presence was detected within our hero\'s quarters.';
                        break;

                    case 'plague':
                        $resultString = 'A plague has befallen our people, slowing population growth.';
                        break;

                    case 'insect_swarm':
                        $resultString = 'A swarm of insects are eating our crops, slowing food production.';
                        break;

                    case 'great_flood':
                        $resultString = 'A great flood has damaged our docks, slowing boat production.';
                        break;

                    case 'earthquake':
                        $resultString = 'An earthquake has damaged our mines, slowing production.';
                        break;

                    case 'miasma':
                        $resultString = 'A miasma of despair has come over our lands, weakening our wizards and increasing mana drain.';
                        break;

                    case 'disband_spies':
                        $resultString = "{$data['damageString']} have mysteriously deserted their posts.";
                        break;

                    case 'fireball':
                        $resultString = "A great fireball has crashed into our keep, burning {$data['damageString']}.";
                        if ($data['statusEffect'] == 'Burning') {
                            $resultString .= ' The flames begin to spread.';
                        }
                        break;

                    case 'lightning_bolt':
                        $resultString = "A great lightning bolt crashed into our castle, destroying {$data['damageString']}.";
                        if ($data['statusEffect'] == 'Lightning Storm') {
                            $resultString .= ' A massive thundercloud is forming overhead.';
                        }
                        break;

                    case 'necromantic_ritual':
                        $resultString = "{$data['damageString']} died in their sleep, but arose from the dead and departed our lands.";
                        break;

                    default:
                        throw new LogicException("Received hostile spell notification for operation key {$data['spellKey']} not yet implemented.");
                }

                if ($sourceDominion) {
                    return sprintf(
                        "{$resultString} Our wizards have determined that %s (#%s) was responsible!",
                        $sourceDominion->name,
                        $sourceDominion->realm->number
                    );
                }

                return $resultString;

            case 'irregular_dominion.repelled_hostile_spell':
                $sourceDominion = Dominion::with('realm')->find($data['sourceDominionId']);

                if (!$sourceDominion) {
                    return sprintf(
                        'Our wizards have repelled a %s spell attempt!',
                        $data['spellName']
                    );
                }

                $lastPart = '!';
                if ($data['unitsKilled']) {
                    $lastPart = ", killing {$data['unitsKilled']}!";
                }

                return sprintf(
                    'Our wizards have repelled a %s spell attempt by %s (#%s)%s',
                    $data['spellName'],
                    $sourceDominion->name,
                    $sourceDominion->realm->number,
                    $lastPart
                );

            case 'irregular_dominion.reflected_hostile_spell':
                $sourceDominion = Dominion::with('realm')->findOrFail($data['sourceDominionId']);
                $protectedDominion = Dominion::with('realm')->findOrFail($data['protectedDominionId']);

                return sprintf(
                    'The spell protecting %s (%s) has reflected a %s spell back at %s (#%s).',
                    $protectedDominion->name,
                    $protectedDominion->realm->number,
                    $data['spellName'],
                    $sourceDominion->name,
                    $sourceDominion->realm->number
                );

            case 'irregular_dominion.received_friendly_spell':
                $sourceDominion = Dominion::with('realm')->findOrFail($data['sourceDominionId']);

                return sprintf(
                    '%s (%s) has cast %s on our dominion.',
                    $sourceDominion->name,
                    $sourceDominion->realm->number,
                    $data['spellName']
                );

            case 'irregular_dominion.relic_purchased':
                $buyer = Dominion::with('realm')->find($data['buyerDominionId']);
                $buyerName = $buyer ? sprintf('%s (#%s)', $buyer->name, $buyer->realm->number) : 'A realmie';
                return sprintf(
                    '%s purchased your listing of %s for %s platinum.',
                    $buyerName,
                    $data['relicName'],
                    number_format($data['price'])
                );

            case 'irregular_dominion.relic_stolen':
                $sourceDominion = Dominion::with('realm')->find($data['sourceDominionId']);

                if ($sourceDominion) {
                    return sprintf(
                        'Our wizards have determined that spies from %s (#%s) stole %s!',
                        $sourceDominion->name,
                        $sourceDominion->realm->number,
                        $data['relicName']
                    );
                }

                return sprintf('Our spies discovered %s missing from our vaults!', $data['relicName']);

            case 'irregular_dominion.repelled_relic_theft':
                $sourceDominion = Dominion::with('realm')->find($data['sourceDominionId']);
                $where = sprintf('searching our vaults for %s', strtolower(config('relics.name_plural')));

                if (!$sourceDominion) {
                    return sprintf(
                        'Spies were discovered %s! We managed to capture %s.',
                        $where,
                        $data['unitsKilled'] ?: 'none of them'
                    );
                }

                return sprintf(
                    'Spies from %s (#%s) were discovered %s! We managed to capture %s.',
                    $sourceDominion->name,
                    $sourceDominion->realm->number,
                    $where,
                    $data['unitsKilled'] ?: 'none of them'
                );

            case 'irregular_dominion.relic_break_in':
                $sourceDominion = Dominion::with('realm')->find($data['sourceDominionId']);
                $nothing = sprintf('but found no %s to take', strtolower(config('relics.name_plural')));

                if ($sourceDominion) {
                    return sprintf(
                        'Our wizards have determined that spies from %s (#%s) broke into our vaults, %s.',
                        $sourceDominion->name,
                        $sourceDominion->realm->number,
                        $nothing
                    );
                }

                return sprintf('Thieves broke into our vaults, %s.', $nothing);

            case 'irregular_dominion.raid_rewards':
                $participationAmount = number_format($data['participation_amount']);
                $completionAmount = number_format($data['completion_amount']);
                $participationResource = dominion_attr_display($data['participation_resource'], $data['participation_amount']);
                $completionResource = dominion_attr_display($data['completion_resource'], $data['completion_amount']);
                $raidName = $data['raid_name'] ?? 'a raid';

                $participationString = "You earned {$participationAmount} {$participationResource}";
                $completionString = '.';
                if ($completionAmount > 0) {
                    $completionString = " and {$completionAmount} {$completionResource}.";
                }

                return sprintf(
                    'Our realm has completed %s. %s%s',
                    $raidName,
                    $participationString,
                    $completionString,
                );

            case 'irregular_realm.enemy_realm_declared_war':
                $sourceRealm = Realm::findOrFail($data['sourceRealmId']);

                return sprintf(
                    '%s (#%s) declared war upon our realm!',
                    $sourceRealm->name,
                    $sourceRealm->number
                );

            case 'irregular_realm.declared_war_upon_enemy_realm':
                $targetRealm = Realm::findOrFail($data['targetRealmId']);

                return sprintf(
                    'Our realm declared war upon %s (#%s)!',
                    $targetRealm->name,
                    $targetRealm->number
                );

            case 'irregular_realm.wonder_attacked':
                $attackerDominion = Dominion::with('realm')->findOrFail($data['attackerDominionId']);
                $wonder = Wonder::findOrFail($data['wonderId']);

                return sprintf(
                    '%s (#%s) has attacked the %s!',
                    $attackerDominion->name,
                    $attackerDominion->realm->number,
                    $wonder->name
                );

            case 'irregular_realm.wonder_destroyed':
                $attackerRealm = Realm::findOrFail($data['attackerRealmId']);
                $wonder = Wonder::findOrFail($data['wonderId']);

                return sprintf(
                    'The %s has been destroyed by %s (#%s)!',
                    $wonder->name,
                    $attackerRealm->name,
                    $attackerRealm->number
                );

            case 'irregular_realm.wonder_rebuilt':
                $wonder = Wonder::findOrFail($data['wonderId']);

                $resultString = '';
                if ($data['wonderRealmId'] !== null) {
                    $resultString = ' and rebuilt';
                }

                return sprintf(
                    'Our realm has destroyed%s the %s! You earned %s prestige and %s wizard mastery.',
                    $resultString,
                    $wonder->name,
                    isset($data['prestige']) ? $data['prestige'] : 0,
                    isset($data['mastery']) ? $data['mastery'] : 0
                );

            // todo: other irregular etc

            default:
                throw new LogicException("Unknown WebNotification message for {$category}.{$type}");
        }

        // exploration/construction/training/returning = sum
        // spell = spell name
        // invasion/spyop/spell = other dom name
        // scripted = sum/amount of acres
        // realmie invasion = instigator, target
        // war = other realm name
        // wonder = wondername, attacker
        // realmie death = realmie dom name
    }

    // todo: remove
    public function getIrregularTypes(): array
    {
        return [ // todo
            'Your dominion was invaded',
            // An army from Penrhyndeudraeth (# 14) invaded our lands, conquering 681 acres of land! We lost 237 draftees, 0 Slingers, 2647 Defenders, 643 Staff Masters and 3262 Master Thieves during the battle.
            'Your dominion repelled an invasion',
            // Forces from Night (# 42) invaded our lands, but our army drove them back! We lost 44 draftees, 0 Soldiers, 251 Miners, 199 Clerics and 0 Warriors during the battle.
            'Hostile spy op received',
            // 1 boats have sunk mysteriously while docked. | 145 draftees were killed while they slept in the barracks
            'Hostile spy op repelled',
            // Spies from Need more COWBELLT! (# 5) were discovered within the (draftee barracks | castle | vaults | docks/harbor?)! We executed 40 spies.
            'Hostile spell received',
            // ???
            'Hostile spell deflected',
            // Our wizards have repelled a Clear Sight spell attempt by And Thee Lord Taketh Away (# 21)!

            // Page: OP Center
            'Realmie performed info gathering spy op/spell',

            // Page: Town Crier
            'Realmie invaded another dominion',
            // Victorious on the battlefield, Priapus (# 16) conquered 64 land from Black Whirling (# 26).
            'Dominion failed to invade realmie',
            // Fellow dominion Jupiter (# 11) fended of an attack from Miss Piggy (# 31).
            'Realmie failed to invade another dominion',
            // Sadly, the forces of Starscream (# 31) were beaten back by Myself Yourself (# 44).
            'A dominion invaded realmie',
            // Battle Rain (# 29) invaded slow.internet.guy (# 16) and captured 440 land.
            'Our realm delared war upon another realm',
            // We have declared WAR on Rise of the Dragons (# 9)!
            'A realm has declared war upon us',
            // Golden Dragons (# 9) has declared WAR on us!
            'our wonder attacked',
            // Dirge (# 31) has attacked the Temple of the Damned!
            'our wonder destroyed',
            // The Temple of the Blessed has been destroyed and rebuilt by Realm #16!
            'death',
            // Cruzer (# 2) has been abandoned by its ruler.
        ];

        // after successful invasion:
        // Your army fights valiantly, and defeats the forces of Darth Vader, conquering 403 new acres of land! During the invasion, your troops also discovered 201 acres of land.

        // after failed invasion:
        // ???

        // after successful invasion, some racial effects:
        // In addition, your army converts some of the enemy casualties into 0 Skeletons, 0 Ghouls and 995 Progeny!
        // In addition, your Garous convert some of the enemy into 2781 werewolves to fight for our army!

        // Being scripted:
        // The game has automatically removed 43 acres of land because of apparent land farming of Elysia (# 9).

    }
}
