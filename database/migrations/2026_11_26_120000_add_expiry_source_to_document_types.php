<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Da dove viene la scadenza di un documento.
 *
 * Perché i giorni di validità non bastavano
 * -----------------------------------------
 * Finora un tipo di documento aveva un solo modo di scadere: `N` giorni dalla
 * data del documento. Per la visura e il DURC funziona. Per quattro documenti
 * no, e la validazione del 26/11/2026 lo ha confermato:
 *
 * - il **titolo di disponibilità della sede** scade quando scade il contratto.
 *   Una locazione firmata quattro anni fa e in scadenza fra due mesi, con la
 *   regola dei giorni, non scade mai;
 * - il **documento d'identità** scade alla data che ha stampata sopra;
 * - la **dichiarazione di dimensione d'impresa** e la **dichiarazione de
 *   minimis** non scadono affatto: valgono per **una domanda**. Riusare quella
 *   dell'anno scorso non è usare un documento vecchio, è allegare una
 *   dichiarazione che dice il falso.
 *
 * Tutte e quattro oggi hanno `default_validity_days = null`, che il sistema
 * legge come «non scade mai»: il documento risulta valido, il requisito
 * soddisfatto, e la pratica parte con una carta scaduta. Nessun errore a
 * video.
 *
 * Cosa fa questa migrazione
 * -------------------------
 * Aggiunge `expiry_source`, cioè **da dove** si prende la scadenza, e la
 * imposta sui tipi esistenti riconoscendoli dal `code`. I giorni restano dove
 * servono: `expiry_source = fixed_days` è il comportamento di prima.
 *
 * Il dato esistente non si tocca oltre questo: le `expires_at` già scritte sui
 * documenti restano come sono. Correggerle a tappeto significherebbe inventare
 * date di contratto che non abbiamo — e la riga che serve, «questa data va
 * letta sul documento», ora la dà l'interfaccia.
 */
return new class extends Migration
{
    /**
     * I quattro corretti, più i tipi che la validazione ha confermato.
     *
     * @var array<string, string>
     */
    private const SOURCES = [
        // Letta sul documento.
        'titolo_disponibilita_sede' => 'on_document',
        'documento_identita_legale_rappresentante' => 'on_document',

        // Valide per la singola domanda.
        'dichiarazione_dimensione_impresa' => 'per_application',
        'dichiarazione_de_minimis' => 'per_application',

        // Confermati dalla validazione: i giorni restano.
        'visura_camerale' => 'fixed_days',
        'durc' => 'fixed_days',
    ];

    public function up(): void
    {
        Schema::table('document_types', function (Blueprint $table): void {
            /*
             * `fixed_days` come default, perché è il comportamento di prima.
             *
             * Una colonna nuova con un default che cambia la semantica delle
             * righe esistenti sarebbe una migrazione che modifica i dati di
             * nascosto: chi non guarda la migrazione non saprebbe perché i
             * documenti hanno smesso di scadere.
             */
            $table->string('expiry_source', 20)
                ->default('fixed_days')
                ->after('default_validity_days');
        });

        /*
         * Chi non ha giorni e non è nell'elenco: «non scade».
         *
         * Statuto, atto costitutivo, preventivi: niente giorni, nessuna
         * scadenza sul documento. `none` dice esplicitamente quello che prima
         * era implicito nel null.
         */
        DB::table('document_types')
            ->whereNull('default_validity_days')
            ->update(['expiry_source' => 'none']);

        foreach (self::SOURCES as $code => $source) {
            DB::table('document_types')
                ->where('code', $code)
                ->update(['expiry_source' => $source]);
        }
    }

    public function down(): void
    {
        Schema::table('document_types', function (Blueprint $table): void {
            $table->dropColumn('expiry_source');
        });
    }
};
