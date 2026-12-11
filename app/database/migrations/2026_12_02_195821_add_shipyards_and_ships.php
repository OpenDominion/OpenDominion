<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Shipyards ready ships, a fractional resource like boats. The tick table
 * mirrors the dominion columns it adds hourly deltas for.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('dominions', function (Blueprint $table) {
            $table->decimal('resource_ships', 10, 4)->default(0)->after('resource_boats');
            $table->unsignedInteger('building_shipyard')->default(0)->after('building_dock');
            $table->decimal('stat_total_ship_production', 10, 4)->default(0)->after('stat_total_boat_production');
        });

        Schema::table('dominion_tick', function (Blueprint $table) {
            $table->decimal('resource_ships', 10, 4)->default(0)->after('resource_boats');
            $table->decimal('resource_ship_production', 10, 4)->default(0)->after('resource_boat_production');
            $table->integer('building_shipyard')->default(0)->after('building_dock');
        });
    }

    public function down(): void
    {
        Schema::table('dominions', function (Blueprint $table) {
            $table->dropColumn(['resource_ships', 'building_shipyard', 'stat_total_ship_production']);
        });

        Schema::table('dominion_tick', function (Blueprint $table) {
            $table->dropColumn(['resource_ships', 'resource_ship_production', 'building_shipyard']);
        });
    }
};
