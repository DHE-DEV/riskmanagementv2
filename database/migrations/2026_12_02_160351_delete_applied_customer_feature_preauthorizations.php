<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Eingeloeste Feature-Vormerkungen sind erledigt und verschwinden kuenftig beim
 * Einloesen – die bisher nur markierten werden hier entfernt. Die damit
 * gesetzten Freischaltungen der Kunden bleiben unberuehrt.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('customer_feature_preauthorizations')->whereNotNull('applied_at')->delete();
    }

    public function down(): void
    {
        //
    }
};
