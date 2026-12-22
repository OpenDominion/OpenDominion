<?php

/*
 * Relics: items a dominion finds and owns right away, then keeps, sells, lists to a realmmate
 * or equips on its hero. The code always calls the system Relics; what players see comes from
 * the display names below, so a themed round can say "Plunder" without touching any logic.
 */
return [
    'name_singular' => 'Relic',
    'name_plural' => 'Relics',

    /*
     * Name-generator and equipment data file in app/data. Do not change it during a round:
     * equipped relics look up their stats by item key in this file.
     */
    'data_file' => 'relics.json',

    'sources' => [
        'info_ops' => true,
        'search' => true,
        'attacks' => false,
        /* Info-op and Search finds that hit the upgrade roll are a treasure map instead (see treasure_maps). */
        'treasure_maps' => true,
    ],

    /*
     * Market value climbs from min to max over appreciation_hours. Realm sales use the min.
     */
    'rarities' => [
        'common' => ['label' => 'Common', 'class' => 'text-muted', 'min' => 5000, 'max' => 10000],
        'uncommon' => ['label' => 'Uncommon', 'class' => 'text-body-emphasis', 'min' => 10000, 'max' => 20000],
        'rare' => ['label' => 'Rare', 'class' => 'text-light-blue', 'min' => 25000, 'max' => 50000],
        'epic' => ['label' => 'Epic', 'class' => 'text-purple', 'min' => 37500, 'max' => 75000],
        'legendary' => ['label' => 'Legendary', 'class' => 'text-orange', 'min' => 50000, 'max' => 100000],
    ],

    /* Relics a dominion can hold at once, equipped ones included. */
    'inventory_cap' => 8,

    /* Hours for a relic's market value to climb from its rarity's min to its max. */
    'appreciation_hours' => 48,

    /* Share of the rarity's min paid for salvaging a bound relic. */
    'salvage_ratio' => 0.25,

    /* No relic can be found, bought or stolen until this many hours into the round. */
    'round_lock_hours' => 72,

    /*
     * Chance for a find to rise one rarity tier. With treasure maps on, an info-op or Search
     * find that hits it is a treasure map of the unupgraded rarity instead.
     */
    'rarity_upgrade_chance' => 0.10,

    'info_ops' => [
        'base_chance' => 0.01,
        'chance_per_miss' => 0.0002,
    ],

    'search' => [
        /* Spy strength drained per hour at each intensity. */
        'intensities' => [1, 2],
        /*
         * Offensive spy ratio that Search runs at full speed with, about the average for the day:
         * (day in round + day_offset) / days_per_ratio, up to max. 0.2 on day 4, 1.0 from day 44.
         */
        'target_spy_ratio' => ['day_offset' => 6, 'days_per_ratio' => 50, 'max' => 1.0],
        /*
         * Meter progress per hour = intensity * rate * (spy ratio / target, up to 1). The
         * meter is stored to two decimals, so keep this a little above the exact rate for a
         * target number of hours.
         */
        'rate' => 4.2,
        'meter_max' => 100,
    ],

    /*
     * Treasure maps can't be sold. The owner follows the map in a short dig game: each dig
     * costs supplies, an empty site reveals a clue about the treasure, the trap reveals nothing.
     * Finding the treasure grants two relics: one a tier above the map's rarity, the other a tier
     * above only when found on the first dig.
     */
    'treasure_maps' => [
        /* Data file in app/data with locations, clues and trap messages. */
        'data_file' => 'treasure_maps.json',
        'supplies' => 3,
        'dig_cost' => 1,
        'trap_cost' => 1,
        /* Sites per map: the treasure, the trap and decoys. */
        'sites' => 5,
        /* The treasure site has at least this many tags (clues to give). */
        'min_treasure_tags' => 2,
        /* Each treasure tag also appears on at least this many decoys, so no clue alone points to one site. */
        'min_others_per_tag' => 1,
        /* The trap shares a tag with some decoy, so it isn't the obvious odd one out. */
        'trap_blends_in' => true,
        /* random: any unrevealed treasure tag. smart: the tag that rules out the most undug sites. */
        'hint_mode' => 'random',
    ],

    'plunder' => [
        'chance' => 0.10,
        'min_range' => 75,
    ],

    'steal' => [
        'spy_strength_cost' => 10,
        /* Hours a dominion is on high alert, immune to Steal Relic, after a successful theft. */
        'high_alert_hours' => 3,
    ],
];
