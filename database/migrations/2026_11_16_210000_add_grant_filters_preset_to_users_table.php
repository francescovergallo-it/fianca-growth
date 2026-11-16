<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Preset dei filtri dell'elenco pratiche.
 *
 * Colonna propria e non riuso di `dashboard_filters_preset`: i filtri sono
 * diversi (bando, responsabile, scadenza contro fase, operatore, ordinamento)
 * e condividere la colonna significherebbe che salvare il preset di una
 * pagina cancella quello dell'altra. È lo stesso **meccanismo**, non lo
 * stesso dato.
 *
 * JSON e non colonne separate: un preset è un insieme di valori che cambia
 * quando si aggiunge un filtro, e una migrazione per ogni filtro nuovo
 * sarebbe lavoro senza ritorno. Il contenuto viene sempre normalizzato in
 * lettura, quindi un preset salvato prima di un filtro nuovo continua a
 * funzionare.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->json('grant_filters_preset')->nullable()->after('actions_board_filters_preset');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('grant_filters_preset');
        });
    }
};
