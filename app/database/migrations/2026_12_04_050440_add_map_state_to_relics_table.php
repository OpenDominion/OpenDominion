<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Treasure maps are relics whose layout (sites, treasure, trap) and dig progress live in
 * map_state. The server keeps it so the page never learns where the treasure is.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('relics', function (Blueprint $table) {
            $table->json('map_state')->nullable()->after('is_listed');
        });
    }

    public function down(): void
    {
        Schema::table('relics', function (Blueprint $table) {
            $table->dropColumn('map_state');
        });
    }
};
