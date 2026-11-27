<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La chiusura dell'import di una pratica già gestita (§11.4).
 *
 * Si salva solo l'atto finale — chi ha chiuso l'import e quando. I passi
 * intermedi (domanda, piano, documenti, verifica) si CALCOLANO dai dati: una
 * spunta salvata potrebbe dire «piano fatto» anche quando il piano non c'è, e
 * l'avanzamento mentirebbe proprio sulla pratica che nessuno ricontrolla.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grant_applications', function (Blueprint $table): void {
            $table->timestamp('import_completed_at')->nullable();
            $table->foreignId('import_completed_by')
                ->nullable()
                ->constrained('users', 'id', 'grant_applications_import_by_fk')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        // La foreign key prima della colonna: MariaDB lo pretende (errore 1553).
        Schema::table('grant_applications', function (Blueprint $table): void {
            $table->dropForeign('grant_applications_import_by_fk');
            $table->dropColumn(['import_completed_at', 'import_completed_by']);
        });
    }
};
