<?php

namespace OpenDominion\Console\Commands\Game;

use Cache;
use DB;
use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use OpenDominion\Console\Commands\CommandInterface;
use OpenDominion\Helpers\TechHelper;
use OpenDominion\Models\Achievement;
use OpenDominion\Models\HeroUpgrade;
use OpenDominion\Models\HeroUpgradePerk;
use OpenDominion\Models\Race;
use OpenDominion\Models\RacePerk;
use OpenDominion\Models\RacePerkType;
use OpenDominion\Models\Spell;
use OpenDominion\Models\SpellPerk;
use OpenDominion\Models\SpellPerkType;
use OpenDominion\Models\Tech;
use OpenDominion\Models\TechPerk;
use OpenDominion\Models\TechPerkType;
use OpenDominion\Models\Unit;
use OpenDominion\Models\UnitPerk;
use OpenDominion\Models\UnitPerkType;
use OpenDominion\Models\Wonder;
use OpenDominion\Models\WonderPerk;
use OpenDominion\Models\WonderPerkType;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Yaml\Yaml;

class DataSyncCommand extends Command implements CommandInterface
{
    /** @var string The name and signature of the console command. */
    protected $signature = 'game:data:sync';

    /** @var string The console command description. */
    protected $description = '';

    /** @var Filesystem */
    protected $filesystem;

    /**
     * DataSyncCommand constructor.
     *
     * @param Filesystem $filesystem
     */
    public function __construct(Filesystem $filesystem)
    {
        parent::__construct();

        $this->filesystem = $filesystem;
    }

    /**
     * {@inheritdoc}
     */
    public function handle(): void
    {
        DB::transaction(function () {
            $this->syncRaces();
            $this->syncSpells();
            $this->syncTechs();
            $this->syncWonders();
            $this->syncHeroes();
            $this->syncAchievements();
        });

        Race::pluck('id')->each(function (int $id) {
            Cache::forget("game:race:{$id}");
        });

        Cache::forget('game:spells');

        $this->info('Game data cache flushed.');
    }

    /**
     * Syncs race, unit and perk data from .yml files to the database.
     */
    protected function syncRaces()
    {
        $files = $this->filesystem->files(base_path('app/data/races'));

        foreach ($files as $file) {
            $data = Yaml::parse($file->getContents(), Yaml::PARSE_OBJECT_FOR_MAP);

            // Race
            $race = Race::firstOrNew(['key' => $data->key])
                ->fill([
                    'name' => object_get($data, 'name'),
                    'alignment' => object_get($data, 'alignment'),
                    'description' => object_get($data, 'description'),
                    'attacker_difficulty' => object_get($data, 'attacker_difficulty', 0),
                    'explorer_difficulty' => object_get($data, 'explorer_difficulty', 0),
                    'converter_difficulty' => object_get($data, 'converter_difficulty', 0),
                    'overall_difficulty' => object_get($data, 'overall_difficulty', 0),
                    'home_land_type' => object_get($data, 'home_land_type'),
                    'playable' => object_get($data, 'playable', true),
                ]);

            if (!$race->exists) {
                $this->info("Adding race {$data->name}");
            } else {
                $this->info("Processing race {$data->name}");

                $newValues = $race->getDirty();

                foreach ($newValues as $key => $newValue) {
                    $originalValue = $race->getOriginal($key);

                    if ($originalValue != $newValue) {
                        $this->info("[Change] {$key}: {$originalValue} -> {$newValue}");
                    }
                }
            }

            $race->save();
            $race->refresh();

            // Race Perks
            $racePerksToSync = [];

            foreach (object_get($data, 'perks', []) as $perk => $value) {
                $value = (float)$value;

                $racePerkType = RacePerkType::firstOrCreate(['key' => $perk]);

                $racePerksToSync[$racePerkType->id] = ['value' => $value];

                $racePerk = RacePerk::query()
                    ->where('race_id', $race->id)
                    ->where('race_perk_type_id', $racePerkType->id)
                    ->first();

                if ($racePerk === null) {
                    $this->info("[Add Race Perk] {$perk}: {$value}");
                } elseif ($racePerk->value !== $value) {
                    $this->info("[Change Race Perk] {$perk}: {$racePerk->value} -> {$value}");
                }
            }

            $race->perks()->sync($racePerksToSync);

            // Units
            $defaultUnitTypes = [
                1 => 'offensive_specialist',
                2 => 'defensive_specialist',
                3 => 'defensive_elite',
                4 => 'offensive_elite'
            ];

            foreach (object_get($data, 'units', []) as $slot => $unitData) {
                $slot++; // Because array indices start at 0

                $unitName = object_get($unitData, 'name');
                $unitType = object_get($unitData, 'type');

                if ($unitType === null) {
                    $unitType = $defaultUnitTypes[$slot];
                }

                $this->info("Unit {$slot}: {$unitName}", OutputInterface::VERBOSITY_VERBOSE);

                $where = [
                    'race_id' => $race->id,
                    'slot' => $slot,
                ];

                $unit = Unit::where($where)->first();

                if ($unit === null) {
                    $unit = Unit::make($where);
                }

                $unit->fill([
                    'name' => $unitName,
                    'cost_platinum' => object_get($unitData, 'cost.platinum', 0),
                    'cost_ore' => object_get($unitData, 'cost.ore', 0),
                    'cost_mana' => object_get($unitData, 'cost.mana', 0),
                    'cost_lumber' => object_get($unitData, 'cost.lumber', 0),
                    'cost_gems' => object_get($unitData, 'cost.gems', 0),
                    'cost_boats' => object_get($unitData, 'cost.boats', 0),
                    'power_offense' => object_get($unitData, 'power.offense', 0),
                    'power_defense' => object_get($unitData, 'power.defense', 0),
                    'need_boat' => (int)object_get($unitData, 'need_boat', true),
                    'type' => $unitType,
                ]);

                if ($unit->exists) {
                    $newValues = $unit->getDirty();

                    foreach ($newValues as $key => $newValue) {
                        $originalValue = $unit->getOriginal($key);

                        $this->info("[Change] {$key}: {$originalValue} -> {$newValue}");
                    }
                }

                $unit->save();
                $unit->refresh();

                // Unit perks
                $unitPerksToSync = [];

                foreach (object_get($unitData, 'perks', []) as $perk => $value) {
                    $value = (string)$value; // Can have multiple values for a perk, comma separated. todo: Probably needs a refactor later to JSON

                    $unitPerkType = UnitPerkType::firstOrCreate(['key' => $perk]);

                    $unitPerksToSync[$unitPerkType->id] = ['value' => $value];

                    $unitPerk = UnitPerk::query()
                        ->where('unit_id', $unit->id)
                        ->where('unit_perk_type_id', $unitPerkType->id)
                        ->first();

                    if ($unitPerk === null) {
                        $this->info("[Add Unit Perk] {$perk}: {$value}");
                    } elseif ($unitPerk->value != $value) {
                        $this->info("[Change Unit Perk] {$perk}: {$unitPerk->value} -> {$value}");
                    }
                }

                $unit->perks()->sync($unitPerksToSync);
            }
        }
    }

    /**
     * Syncs spell and perk data from .yml file to the database.
     */
    protected function syncSpells()
    {
        $fileContents = $this->filesystem->get(base_path('app/data/spells.yml'));

        $data = Yaml::parse($fileContents, Yaml::PARSE_OBJECT_FOR_MAP);

        foreach ($data as $spellKey => $spellData) {
            // Spell
            $spell = Spell::firstOrNew(['key' => $spellKey])
                ->fill([
                    'name' => $spellData->name,
                    'category' => $spellData->category,
                    'school' => object_get($spellData, 'school'),
                    'cost_mana' => $spellData->cost_mana,
                    'cost_strength' => $spellData->cost_strength,
                    'duration' => object_get($spellData, 'duration', 0),
                    'cooldown' => object_get($spellData, 'cooldown', 0),
                    'races' => object_get($spellData, 'races', []),
                    'active' => object_get($spellData, 'active', true),
                ]);

            if (!$spell->exists) {
                $this->info("Adding spell {$spellData->name}");
            } else {
                $this->info("Processing spell {$spellData->name}");

                $newValues = $spell->getDirty();

                foreach ($newValues as $key => $newValue) {
                    $originalValue = $spell->getOriginal($key);
                    if (gettype($originalValue) == 'array') {
                        $originalValue = implode(', ', $originalValue);
                    }
                    if ($originalValue != $newValue) {
                        $this->info("[Change] {$key}: {$originalValue} -> {$newValue}");
                    }
                }
            }

            $spell->save();
            $spell->refresh();

            // Spell Perks
            $spellPerksToSync = [];

            foreach (object_get($spellData, 'perks', []) as $perk => $value) {
                $value = (float)$value;

                $spellPerkType = SpellPerkType::firstOrCreate(['key' => $perk]);

                $spellPerksToSync[$spellPerkType->id] = ['value' => $value];

                $spellPerk = SpellPerk::query()
                    ->where('spell_id', $spell->id)
                    ->where('spell_perk_type_id', $spellPerkType->id)
                    ->first();

                if ($spellPerk === null) {
                    $this->info("[Add Spell Perk] {$perk}: {$value}");
                } elseif ($spellPerk->value != $value) {
                    $this->info("[Change Spell Perk] {$perk}: {$spellPerk->value} -> {$value}");
                }
            }

            $spell->perks()->sync($spellPerksToSync);
        }
    }

    /**
     * Syncs tech and perk data from .yml file to the database.
     */
    protected function syncTechs()
    {
        $files = $this->filesystem->files(base_path('app/data/techs'));

        foreach ($files as $file) {
            $data = Yaml::parse($file->getContents(), Yaml::PARSE_OBJECT_FOR_MAP);
            $version = $data->version;

            foreach ($data->techs as $techKey => $techData) {
                // Tech
                $tech = Tech::firstOrNew(['key' => $techKey])
                    ->fill([
                        'name' => $techData->name,
                        'prerequisites' => object_get($techData, 'requires', []),
                        'version' => $version,
                        'x' => object_get($techData, 'x', 0),
                        'y' => object_get($techData, 'y', 0),
                        'active' => object_get($techData, 'active', $version == TechHelper::CURRENT_VERSION),
                    ]);

                if (!$tech->exists) {
                    $this->info("Adding tech {$techData->name}");
                } else {
                    $this->info("Processing tech {$techData->name}");

                    $newValues = $tech->getDirty();

                    foreach ($newValues as $key => $newValue) {
                        $originalValue = $tech->getOriginal($key);
                        if (gettype($originalValue) == 'array') {
                            $originalValue = implode(', ', $originalValue);
                        }
                        if ($originalValue != $newValue) {
                            $this->info("[Change] {$key}: {$originalValue} -> {$newValue}");
                        }
                    }
                }

                $tech->save();
                $tech->refresh();

                // Tech Perks
                $techPerksToSync = [];

                foreach (object_get($techData, 'perks', []) as $perk => $value) {
                    $value = (float)$value;

                    $techPerkType = TechPerkType::firstOrCreate(['key' => $perk]);

                    $techPerksToSync[$techPerkType->id] = ['value' => $value];

                    $techPerk = TechPerk::query()
                        ->where('tech_id', $tech->id)
                        ->where('tech_perk_type_id', $techPerkType->id)
                        ->first();

                    if ($techPerk === null) {
                        $this->info("[Add Tech Perk] {$perk}: {$value}");
                    } elseif ($techPerk->value != $value) {
                        $this->info("[Change Tech Perk] {$perk}: {$techPerk->value} -> {$value}");
                    }
                }

                $tech->perks()->sync($techPerksToSync);
            }
        }
    }

    /**
     * Syncs wonder and perk data from .yml file to the database.
     */
    protected function syncWonders()
    {
        $fileContents = $this->filesystem->get(base_path('app/data/wonders.yml'));

        $data = Yaml::parse($fileContents, Yaml::PARSE_OBJECT_FOR_MAP);

        foreach ($data as $wonderKey => $wonderData) {
            // Wonder
            $wonder = Wonder::firstOrNew(['key' => $wonderKey])
                ->fill([
                    'name' => $wonderData->name,
                    'power' => object_get($wonderData, 'power', 250000),
                    'active' => object_get($wonderData, 'active', true),
                ]);

            if (!$wonder->exists) {
                $this->info("Adding wonder {$wonderData->name}");
            } else {
                $this->info("Processing wonder {$wonderData->name}");

                $newValues = $wonder->getDirty();

                foreach ($newValues as $key => $newValue) {
                    $originalValue = $wonder->getOriginal($key);

                    if ($originalValue != $newValue) {
                        $this->info("[Change] {$key}: {$originalValue} -> {$newValue}");
                    }
                }
            }

            $wonder->save();
            $wonder->refresh();

            // Wonder Perks
            $wonderPerksToSync = [];

            foreach (object_get($wonderData, 'perks', []) as $perk => $value) {
                $value = (float)$value;

                $wonderPerkType = WonderPerkType::firstOrCreate(['key' => $perk]);

                $wonderPerksToSync[$wonderPerkType->id] = ['value' => $value];

                $wonderPerk = WonderPerk::query()
                    ->where('wonder_id', $wonder->id)
                    ->where('wonder_perk_type_id', $wonderPerkType->id)
                    ->first();

                if ($wonderPerk === null) {
                    $this->info("[Add Wonder Perk] {$perk}: {$value}");
                } elseif ($wonderPerk->value != $value) {
                    $this->info("[Change Wonder Perk] {$perk}: {$wonderPerk->value} -> {$value}");
                }
            }

            $wonder->perks()->sync($wonderPerksToSync);
        }
    }

    /**
     * Syncs hero perk data from .yml file to the database.
     */
    protected function syncHeroes()
    {
        $fileContents = $this->filesystem->get(base_path('app/data/heroes.yml'));

        $data = Yaml::parse($fileContents, Yaml::PARSE_OBJECT_FOR_MAP);

        foreach ($data as $heroUpgradeKey => $heroUpgradeData) {
            // Hero
            $heroUpgrade = HeroUpgrade::firstOrNew(['key' => $heroUpgradeKey])
                ->fill([
                    'name' => $heroUpgradeData->name,
                    'level' => object_get($heroUpgradeData, 'level', 0),
                    'type' => $heroUpgradeData->type,
                    'icon' => $heroUpgradeData->icon,
                    'classes' => object_get($heroUpgradeData, 'classes', []),
                    'active' => object_get($heroUpgradeData, 'active', true),
                ]);

            if (!$heroUpgrade->exists) {
                $this->info("Adding hero upgrade {$heroUpgradeData->name}");
            } else {
                $this->info("Processing hero upgrade {$heroUpgradeData->name}");

                $newValues = $heroUpgrade->getDirty();

                foreach ($newValues as $key => $newValue) {
                    $originalValue = $heroUpgrade->getOriginal($key);

                    if ($originalValue != $newValue) {
                        $this->info("[Change] {$key}: {$originalValue} -> {$newValue}");
                    }
                }
            }

            $heroUpgrade->save();
            $heroUpgrade->refresh();

            // Hero Perks
            $heroUpgradePerksToSync = [];
            $heroUpgradePerks = object_get($heroUpgradeData, 'perks', []);

            foreach ($heroUpgradePerks as $perk => $value) {
                $value = (float)$value;

                $heroUpgradePerksToSync[$perk] = [
                    'hero_upgrade_id' => $heroUpgrade->id,
                    'key' => $perk,
                    'value' => $value
                ];

                $heroUpgradePerk = HeroUpgradePerk::query()
                    ->where('hero_upgrade_id', $heroUpgrade->id)
                    ->where('key', $perk)
                    ->first();

                if ($heroUpgradePerk === null) {
                    $this->info("[Add Hero Perk] {$perk}: {$value}");
                } elseif ($heroUpgradePerk->value != $value) {
                    $this->info("[Change Hero Perk] {$perk}: {$heroUpgradePerk->value} -> {$value}");
                }
            }

            $heroUpgrade->perks()->upsert(
                $heroUpgradePerksToSync,
                ['hero_upgrade_id', 'key'],
                ['value']
            );

            $heroUpgradePerkTypes = array_keys((array) $heroUpgradePerks);
            $heroUpgrade->perks()->whereNotIn('key', $heroUpgradePerkTypes)->delete();
        }
    }

    /**
     * Syncs achievement data from .yml file to the database.
     */
    protected function syncAchievements()
    {
        $fileContents = $this->filesystem->get(base_path('app/data/achievements.yml'));

        $data = Yaml::parse($fileContents, Yaml::PARSE_OBJECT_FOR_MAP);

        // Backfill keys for existing achievements that were created before keys were added.
        // This section can be removed once all environments have been migrated.
        foreach ($data as $achievementKey => $achievementData) {
            Achievement::where('name', $achievementData->name)->update(['key' => $achievementKey]);
        }

        foreach ($data as $achievementKey => $achievementData) {
            $achievement = Achievement::firstOrNew(['key' => $achievementKey])
                ->fill([
                    'name' => $achievementData->name,
                    'description' => object_get($achievementData, 'description', ''),
                    'icon' => object_get($achievementData, 'icon', ''),
                    'category' => object_get($achievementData, 'category', 'general'),
                ]);

            if (!$achievement->exists) {
                $this->info("Adding achievement {$achievementData->name}");
            } else {
                $this->info("Processing achievement {$achievementData->name}");

                $newValues = $achievement->getDirty();

                foreach ($newValues as $key => $newValue) {
                    $originalValue = $achievement->getOriginal($key);

                    if ($originalValue != $newValue) {
                        $this->info("[Change] {$key}: {$originalValue} -> {$newValue}");
                    }
                }
            }

            $achievement->save();
        }
    }
}
