<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ships split in two: shipyards now ready warships (a new column) for invasions, while the
 * existing resource_ships column holds treasure ships readied by factories. A treasure hunt's
 * rolled relics and maps wait in relic_tracking until the ships return.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('dominions', function (Blueprint $table) {
            $table->decimal('resource_warships', 10, 4)->default(0)->after('resource_ships');
            $table->decimal('stat_total_warship_production', 10, 4)->default(0)->after('stat_total_ship_production');
        });

        Schema::table('dominion_tick', function (Blueprint $table) {
            $table->decimal('resource_warships', 10, 4)->default(0)->after('resource_ships');
            $table->decimal('resource_warship_production', 10, 4)->default(0)->after('resource_ship_production');
        });

        Schema::table('relic_tracking', function (Blueprint $table) {
            $table->json('treasure_hunt')->nullable()->after('progress');
        });
    }

    public function down(): void
    {
        Schema::table('dominions', function (Blueprint $table) {
            $table->dropColumn(['resource_warships', 'stat_total_warship_production']);
        });

        Schema::table('dominion_tick', function (Blueprint $table) {
            $table->dropColumn(['resource_warships', 'resource_warship_production']);
        });

        Schema::table('relic_tracking', function (Blueprint $table) {
            $table->dropColumn('treasure_hunt');
        });
    }
};
