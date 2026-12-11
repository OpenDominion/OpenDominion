<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hero classes and skills: the hero's class (its playstyle), its skill ranks, the Renown it has
 * earned and the marker for its one class change per round.
 *
 * Renown (shown to players as skill points) is everything the hero has earned from levels,
 * shrine bonus included, less what class changes took. Renown spent on ranks is derived.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('heroes', function (Blueprint $table) {
            $table->string('class')->nullable()->after('name');
            $table->json('skills')->nullable()->after('skill_data');
            $table->unsignedInteger('renown')->default(0)->after('skills');
            $table->timestamp('class_changed_at')->nullable()->after('last_skill_change_at');
        });
    }

    public function down(): void
    {
        Schema::table('heroes', function (Blueprint $table) {
            $table->dropColumn(['class', 'skills', 'renown', 'class_changed_at']);
        });
    }
};
