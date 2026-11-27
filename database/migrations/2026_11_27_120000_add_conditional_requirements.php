<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Due requisiti che dipendono da un fatto della pratica.
 *
 * 1. **La soglia d'investimento su un requisito documentale.** La
 *    dichiarazione DNSH, per esempio, va presentata sopra una certa soglia di
 *    investimento. Fino a oggi la soglia era scritta nella *descrizione* del
 *    tipo di documento: si leggeva, ma non si applicava, quindi la
 *    dichiarazione si chiedeva a tutti o a nessuno. Ora è un dato sul
 *    requisito del bando, nullo = sempre richiesto come prima.
 *
 *    La soglia è un dato dell'Avviso e va VALIDATA: nessun valore di
 *    partenza, la scrive chi ha letto il bando.
 *
 * 2. **La perizia giurata per le forniture da collegate.** Il catalogo dice
 *    che senza perizia la spesa da una collegata non è ammissibile. Il dato sul
 *    bando permette di dire «per questo bando no»: nullo = si pretende, perché
 *    il verso prudente è chiedere un documento che forse non serve, non
 *    mandare all'ente una spesa inammissibile.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grant_document_requirements', function (Blueprint $table): void {
            $table->decimal('min_investment_amount', 14, 2)->nullable()->after('is_mandatory');
        });

        Schema::table('grant_programs', function (Blueprint $table): void {
            $table->boolean('requires_sworn_appraisal_related')->nullable()->after('requires_supplier_release');
        });
    }

    public function down(): void
    {
        Schema::table('grant_programs', function (Blueprint $table): void {
            $table->dropColumn('requires_sworn_appraisal_related');
        });

        Schema::table('grant_document_requirements', function (Blueprint $table): void {
            $table->dropColumn('min_investment_amount');
        });
    }
};
