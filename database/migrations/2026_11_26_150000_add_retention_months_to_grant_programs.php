<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per quanto tempo il bando vincola i beni dopo la fine dell'investimento.
 *
 * Serve a un confronto che oggi nessuno fa: la **sede** deve restare
 * disponibile per tutta la durata del vincolo. Se la locazione scade prima, il
 * titolo di disponibilità è formalmente valido al momento della domanda e
 * **insufficiente** per la misura — e la differenza salta fuori in istruttoria,
 * quando cambiare contratto non è più possibile.
 *
 * Per MiniPIA il vincolo è di **tre anni** dalla fine dell'investimento
 * (Avviso, art. 16), ma non si scrive come costante: è esattamente il genere
 * di numero che cambia da bando a bando e che, inchiodato nel codice,
 * resterebbe sbagliato in silenzio su tutti gli altri.
 *
 * Nullable: un bando di cui non conosciamo il vincolo non deve far comparire
 * un avviso calcolato su un numero inventato. Senza il dato, il confronto non
 * si fa e la pagina lo dice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grant_programs', function (Blueprint $table): void {
            $table->unsignedSmallInteger('retention_months')->nullable()->after('cumulation_notes');
        });
    }

    public function down(): void
    {
        Schema::table('grant_programs', function (Blueprint $table): void {
            $table->dropColumn('retention_months');
        });
    }
};
