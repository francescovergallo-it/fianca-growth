<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * L'evento da cui decorre l'effetto incentivazione, per bando.
 *
 * Fino a oggi era sempre la presentazione della domanda: è il caso di tutti i
 * bandi citati nella riunione, ma il brief lo vuole configurabile, perché
 * alcuni Avvisi fanno decorrere il divieto di impegni da un altro momento.
 *
 * Nullo = presentazione della domanda, cioè il comportamento di prima: nessuna
 * pratica cambia esito per effetto di questa migrazione. Il valore lo scrive
 * chi ha letto l'Avviso, ed è DA VALIDARE come ogni dato normativo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grant_programs', function (Blueprint $table): void {
            // 'presentazione_domanda' | 'concessione' | 'data_fissa'
            $table->string('incentive_reference_event', 30)->nullable()->after('requires_sworn_appraisal_related');

            // Solo per 'data_fissa': per esempio la pubblicazione dell'Avviso.
            $table->date('incentive_reference_date')->nullable()->after('incentive_reference_event');
        });
    }

    public function down(): void
    {
        Schema::table('grant_programs', function (Blueprint $table): void {
            $table->dropColumn(['incentive_reference_event', 'incentive_reference_date']);
        });
    }
};
