<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hero classes and skills: the hero's class (its playstyle), its skill ranks and the marker
 * for its one class change per round.
 *
 * Shrine Renown is kept on the dominion, not the hero, so the tick can add it in the same bulk
 * update as other meters (precalculated into dominion_tick). Renown from levels and Renown spent
 * on ranks are derived, never stored.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('heroes', function (Blueprint $table) {
            $table->string('class')->nullable()->after('name');
            $table->json('skills')->nullable()->after('skill_data');
            $table->timestamp('class_changed_at')->nullable()->after('last_skill_change_at');
        });

        Schema::table('dominions', function (Blueprint $table) {
            $table->decimal('hero_renown', 10, 4)->after('relic_search_meter')->default(0);
        });

        Schema::table('dominion_tick', function (Blueprint $table) {
            $table->decimal('hero_renown', 10, 4)->after('relic_search_meter')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('heroes', function (Blueprint $table) {
            $table->dropColumn(['class', 'skills', 'class_changed_at']);
        });

        Schema::table('dominions', function (Blueprint $table) {
            $table->dropColumn('hero_renown');
        });

        Schema::table('dominion_tick', function (Blueprint $table) {
            $table->dropColumn('hero_renown');
        });
    }
};
