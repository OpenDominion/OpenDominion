<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Today's hero classes (Alchemist, Farmer, ...) become skills. The columns are renamed first,
 * with no change to their data, so that "class" is free for the new playstyle classes.
 */
return new class extends Migration {
    private const RENAMES = [
        'class' => 'skill',
        'class_data' => 'skill_data',
        'last_class_change_at' => 'last_skill_change_at',
    ];

    public function up(): void
    {
        Schema::table('heroes', function (Blueprint $table) {
            foreach (self::RENAMES as $from => $to) {
                $table->renameColumn($from, $to);
            }
        });
    }

    public function down(): void
    {
        Schema::table('heroes', function (Blueprint $table) {
            foreach (self::RENAMES as $from => $to) {
                $table->renameColumn($to, $from);
            }
        });
    }
};
