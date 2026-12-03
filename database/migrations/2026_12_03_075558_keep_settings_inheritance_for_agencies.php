<?php

use App\Models\CustomerFeatureOverride;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Die drei Einstellungsbereiche wurden bisher immer an Unteraccounts vererbt;
 * jetzt laesst sich das je Zentrale abwaehlen. Zentralen mit bereits
 * gespeicherter Auswahl bekommen sie dazu, damit sich nichts aendert. Ohne
 * Auswahl (null) gilt ohnehin die Vorgabe mit den drei Bereichen.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('customers')->whereNotNull('inherited_features')->orderBy('id')->each(function (object $customer): void {
            $current = (array) json_decode((string) $customer->inherited_features, true);
            $merged = array_values(array_unique([...$current, ...CustomerFeatureOverride::DEFAULT_INHERITED_BY_SUB_ACCOUNTS]));

            if ($merged !== $current) {
                DB::table('customers')->where('id', $customer->id)->update(['inherited_features' => json_encode($merged)]);
            }
        });
    }

    public function down(): void
    {
        //
    }
};
