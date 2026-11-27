<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Quali documenti si sostituiscono a vicenda, e quali si accumulano.
 *
 * Fino a oggi OGNI documento nuovo rendeva «non corrente» il precedente dello
 * stesso tipo e della stessa azienda. Per la visura, il DURC o lo statuto è
 * giusto: descrivono lo stato dell'impresa, e quello nuovo prende il posto
 * del vecchio. Per fatture, DDT e contabili no: sono uno per acquisto.
 *
 * L'effetto si vedeva poco finché le fatture passavano dalle spese, ma con il
 * dossier di rendicontazione e l'import da cartella è diventato pesante:
 *
 * - l'archivio dell'Area Cliente mostra solo i documenti correnti, quindi
 *   un'impresa che carica dieci fatture ne vede UNA;
 * - un import di venti DDT ne lascia corrente uno solo;
 * - due domande presentate per due bandi diversi: la seconda «sostituisce» la
 *   prima, che è ancora la domanda di una pratica in corso.
 *
 * La scelta diventa un DATO sul tipo (`is_versioned`), modificabile, e non una
 * costante nel codice. L'elenco qui sotto è il valore di partenza ed è
 * congelato nella migrazione: se domani cambia nel catalogo, questa migrazione
 * deve continuare a fare quello che faceva il giorno in cui è stata scritta.
 */
return new class extends Migration
{
    /**
     * I tipi che si ACCUMULANO.
     *
     * Uno per acquisto, uno per pratica, uno per soggetto, oppure «altro», che
     * per definizione non ha un solo esemplare.
     *
     * @var array<int, string>
     */
    private const ACCUMULANO = [
        // Uno per acquisto.
        'preventivo', 'accettazione_preventivo', 'conferma_ordine', 'fattura',
        'fattura_accompagnatoria', 'quietanza', 'ddt', 'contabile_bonifico',
        'estratto_conto', 'liberatoria_fornitore', 'contratto_leasing', 'piano_rate',

        // Uno per pratica o per domanda.
        'domanda_presentata', 'provvedimento_concessione', 'relazione_tecnico_estimativa',
        'computo_metrico', 'delibera_finanziamento', 'dichiarazione_dimensione_impresa',
        'dichiarazione_de_minimis', 'dichiarazione_requisiti', 'dichiarazione_dnsh',
        'matrice_ambientale', 'verifica_climatica',

        // Uno per soggetto.
        'perizia_giurata_collegate', 'bilancio_collegata', 'cv_consulente',

        'altro',
    ];

    public function up(): void
    {
        Schema::table('document_types', function (Blueprint $table): void {
            /*
             * Il default è `true`: un tipo creato domani si comporta come
             * finora finché qualcuno non decide altrimenti. Il verso prudente è
             * questo, perché un documento sostituito resta in archivio, mentre
             * due «correnti» dello stesso tipo dove ne serve uno solo farebbero
             * dubitare quale vale.
             */
            $table->boolean('is_versioned')->default(true)->after('requires_year');
        });

        DB::table('document_types')
            ->whereIn('code', self::ACCUMULANO)
            ->update(['is_versioned' => false]);

        /*
         * I documenti già sostituiti per errore tornano correnti.
         *
         * Solo quelli dei tipi che si accumulano e non eliminati. Il legame con
         * il successivo (`supersedes_id` sulla riga nuova) resta: è quello che
         * permette a down() di rimettere le cose esattamente com'erano.
         */
        $tipi = DB::table('document_types')
            ->where('is_versioned', false)
            ->pluck('id');

        DB::table('client_documents')
            ->whereIn('document_type_id', $tipi)
            ->whereNull('deleted_at')
            ->where('is_current', false)
            ->update(['is_current' => true]);
    }

    public function down(): void
    {
        $tipi = DB::table('document_types')
            ->where('is_versioned', false)
            ->pluck('id');

        /*
         * Si rimette «non corrente» ogni documento che ha un successore: è
         * esattamente quello che il vecchio comportamento aveva fatto.
         */
        $sostituiti = DB::table('client_documents')
            ->whereIn('document_type_id', $tipi)
            ->whereNotNull('supersedes_id')
            ->whereNull('deleted_at')
            ->pluck('supersedes_id');

        DB::table('client_documents')
            ->whereIn('id', $sostituiti)
            ->update(['is_current' => false]);

        Schema::table('document_types', function (Blueprint $table): void {
            $table->dropColumn('is_versioned');
        });
    }
};
