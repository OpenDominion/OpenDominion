<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hero classes and skills: the hero's class (its playstyle), its skill ranks, the shrine Renown
 * it has earned and the marker for its one class change per round.
 *
 * Shrine Renown is the shrine bonus on the Renown of each level gained, fixed when the level is
 * gained. Renown from levels and Renown spent on ranks are derived, never stored.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('heroes', function (Blueprint $table) {
            $table->string('class')->nullable()->after('name');
            $table->json('skills')->nullable()->after('skill_data');
            $table->unsignedInteger('shrine_renown')->default(0)->after('skills');
            $table->timestamp('class_changed_at')->nullable()->after('last_skill_change_at');
        });
    }

    public function down(): void
    {
        Schema::table('heroes', function (Blueprint $table) {
            $table->dropColumn(['class', 'skills', 'shrine_renown', 'class_changed_at']);
        });
    }
};
