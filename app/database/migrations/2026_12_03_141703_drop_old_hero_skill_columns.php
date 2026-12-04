<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Drops the hero columns of the old focus-class model (renamed to skill, skill_data and
 * last_skill_change_at before the classes rework). Their data was converted to heroes.class and
 * heroes.skills by 2026_12_03_041130_convert_hero_classes_to_skills, and nothing reads them now.
 *
 * Rolling back restores the columns empty: the old data, including each skill's exact
 * experience, is gone once this runs. Take a backup of heroes first.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('heroes', function (Blueprint $table) {
            $table->dropColumn(['skill', 'skill_data', 'last_skill_change_at']);
        });
    }

    public function down(): void
    {
        Schema::table('heroes', function (Blueprint $table) {
            $table->string('skill')->nullable()->after('class');
            $table->text('skill_data')->nullable()->after('experience');
            $table->timestamp('last_skill_change_at')->nullable()->after('skill_data');
        });
    }
};
