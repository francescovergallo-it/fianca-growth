<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lo sforamento accettato quando si è superato un blocco.
 *
 * Punti percentuali per le regole di quota, euro per le altre. Se dopo cresce,
 * il blocco torna.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grant_rule_overrides', function (Blueprint $table): void {
            $table->decimal('accepted_gap', 15, 4)->nullable()->after('rule_fingerprint');
        });
    }

    public function down(): void
    {
        Schema::table('grant_rule_overrides', fn (Blueprint $table) => $table->dropColumn('accepted_gap'));
    }
};
