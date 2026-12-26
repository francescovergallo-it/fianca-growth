<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Di che cosa si occupa davvero l'azienda, in poche righe.
 *
 * Non è l'oggetto sociale, che elenca tutto quello che potrebbe fare.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $table): void {
            $table->text('activity_summary')->nullable()->after('ateco_description');
        });
    }

    public function down(): void
    {
        Schema::table('clients', function (Blueprint $table): void {
            $table->dropColumn('activity_summary');
        });
    }
};
