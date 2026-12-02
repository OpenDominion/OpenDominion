<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Units can cost boats to train (e.g. the Pirate Captain). Boats are a float
 * resource, so the cost is a float to allow fractional boat costs.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('units', function (Blueprint $table) {
            $table->float('cost_boats')->default(0)->after('cost_gems');
        });
    }

    public function down(): void
    {
        Schema::table('units', function (Blueprint $table) {
            $table->dropColumn('cost_boats');
        });
    }
};
