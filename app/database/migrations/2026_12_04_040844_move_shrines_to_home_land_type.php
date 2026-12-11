<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Shrines moved from hill to each race's home land type, like homes. Moves the acres under
 * constructed shrines from hill to the home land type of every dominion whose race has a home
 * land type other than hill.
 *
 * Runs while no round is active, so construction queues and stored AI configs are left alone.
 */
return new class extends Migration {
    private const LAND_TYPES = ['plain', 'mountain', 'swamp', 'cavern', 'forest', 'water'];

    public function up(): void
    {
        $this->moveShrineLand('hill', 'home');
    }

    public function down(): void
    {
        $this->moveShrineLand('home', 'hill');
    }

    /**
     * Moves shrine acres between hill and each race's home land type, one update per home land type.
     */
    private function moveShrineLand(string $from, string $to): void
    {
        $homeLandTypes = DB::table('races')
            ->distinct()
            ->pluck('home_land_type')
            ->intersect(self::LAND_TYPES);

        DB::transaction(function () use ($homeLandTypes, $from, $to) {
            foreach ($homeLandTypes as $homeLandType) {
                $fromColumn = 'land_' . ($from === 'hill' ? 'hill' : $homeLandType);
                $toColumn = 'land_' . ($to === 'hill' ? 'hill' : $homeLandType);

                DB::table('dominions')
                    ->join('races', 'races.id', '=', 'dominions.race_id')
                    ->where('races.home_land_type', $homeLandType)
                    ->where('dominions.building_shrine', '>', 0)
                    ->update([
                        "dominions.{$fromColumn}" => DB::raw("dominions.{$fromColumn} - dominions.building_shrine"),
                        "dominions.{$toColumn}" => DB::raw("dominions.{$toColumn} + dominions.building_shrine"),
                    ]);
            }
        });
    }
};
