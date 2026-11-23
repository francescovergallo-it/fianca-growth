<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * L'estratto conto settimanale, e le righe che ne vengono lette.
 *
 * A cosa serve
 * ------------
 * Ogni venerdì si carica il PDF dell'estratto conto. L'AI **trascrive** le
 * righe; l'abbinamento con le voci da incassare lo fa PHP, in modo
 * deterministico; la conferma la dà il supervisore. Tre passaggi distinti, e
 * la separazione è il punto: un modello che decidesse l'abbinamento
 * produrrebbe «incassato» plausibili e sbagliati, e un incasso attribuito alla
 * fattura di un altro cliente si scopre quando quel cliente sollecita.
 *
 * Perché si conservano le righe
 * -----------------------------
 * Si potrebbe leggere il PDF, abbinare e buttare. Conservandole invece: la
 * stessa riga non viene importata due volte, si vede cosa è rimasto senza
 * abbinamento (che è l'informazione utile: un bonifico che non sappiamo a chi
 * attribuire), e fra sei mesi si può rispondere a «da dove viene questo
 * incasso».
 *
 * Gli importi sono CON IVA
 * ------------------------
 * In banca arriva il lordo. Le voci da fatturare della piattaforma sono il
 * compenso, cioè il netto: l'abbinamento deve ricostruire il lordo, e
 * l'aliquota è una configurazione dichiarata, non un numero dentro il codice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_statements', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 64)->index();

            // Il file caricato: resta, perché una riga contestata si verifica
            // sul documento e non sulla trascrizione.
            $table->string('disk', 32)->default('local');
            $table->string('path');
            $table->string('original_filename');
            $table->string('file_hash', 64)->nullable();

            // Il periodo dell'estratto conto, come dichiarato da chi carica.
            $table->date('period_from')->nullable();
            $table->date('period_to')->nullable();

            // `pending` | `read` | `failed`
            $table->string('status', 24)->default('pending');
            $table->text('error')->nullable();

            $table->unsignedSmallInteger('lines_count')->default(0);

            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('read_at')->nullable();

            $table->timestamps();

            /*
             * Lo stesso file non si carica due volte.
             *
             * Caricare di nuovo l'estratto della settimana scorsa
             * produrrebbe una seconda serie di righe identiche, e due
             * suggerimenti per lo stesso bonifico: confermati entrambi,
             * l'incasso risulterebbe doppio.
             */
            $table->unique(['tenant_id', 'file_hash'], 'bank_statements_hash_unique');
        });

        Schema::create('bank_statement_lines', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 64)->index();
            $table->foreignId('bank_statement_id')->constrained()->cascadeOnDelete();

            $table->date('value_date')->nullable();

            // La descrizione della banca, come sta sull'estratto: dentro c'è
            // il nome di chi ha pagato, ed è il dato con cui si abbina.
            $table->text('description');

            // Positivo = entrata. Le uscite si leggono e non si abbinano:
            // servono a non far sembrare incompleta la trascrizione.
            $table->decimal('amount', 14, 2);

            // `incoming` | `outgoing`
            $table->string('direction', 16)->default('incoming');

            /*
             * Lo stato della riga.
             *
             * `unmatched` | `suggested` | `confirmed` | `ignored`
             *
             * `ignored` esiste perché molte righe non c'entrano niente -
             * commissioni, giroconti, stipendi - e senza un modo di metterle
             * da parte la pagina resta piena di cose da guardare, che è il
             * modo più sicuro di non guardarla più.
             */
            $table->string('status', 24)->default('unmatched');

            // Il suggerimento di PHP: quale voce, con quanta fiducia e perché.
            $table->foreignId('suggested_item_id')->nullable()
                ->constrained('billable_items')->nullOnDelete();
            $table->decimal('suggestion_confidence', 5, 2)->nullable();
            $table->text('suggestion_reason')->nullable();

            /*
             * Gli altri candidati.
             *
             * Quando due voci combaciano allo stesso modo NON si sceglie: si
             * dicono entrambe. Scegliere la prima darebbe un suggerimento
             * sicuro su una base che non lo è.
             */
            $table->json('other_candidates')->nullable();

            // L'incasso creato quando il supervisore conferma.
            $table->foreignId('billable_payment_id')->nullable()
                ->constrained('billable_payments')->nullOnDelete();

            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable();

            $table->timestamps();

            $table->index(['tenant_id', 'status']);
            $table->index(['bank_statement_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_statement_lines');
        Schema::dropIfExists('bank_statements');
    }
};
