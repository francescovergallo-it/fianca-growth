<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cosa c'è da fatturare, e perché.
 *
 * La piattaforma **non emette fatture**: l'emissione sta nell'hub FIANCA. Qui
 * si registra l'evento che le dà origine — un mandato firmato, un'agevolazione
 * concessa — con l'importo calcolato dalle condizioni di quel mandato.
 *
 * Perché non si aspetta l'hub
 * ---------------------------
 * Senza questa tabella il mandato resterebbe un documento con dei numeri che
 * nessuno usa: la success fee si ricalcolerebbe a mano mesi dopo, su un
 * listino nel frattempo cambiato, e la differenza non la noterebbe nessuno.
 * Registrarla nel momento in cui l'evento accade la congela con le condizioni
 * giuste.
 *
 * Quando l'hub ci sarà, leggerà questa tabella e marcherà le righe come
 * emesse. Fino ad allora è l'elenco di quello che va fatturato a mano — che è
 * comunque meglio di ricostruirlo a memoria.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billable_items', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 64)->index();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();

            $table->foreignId('mandate_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('grant_application_id')->nullable()->constrained()->nullOnDelete();

            // istruttoria | success_fee | rendicontazione
            $table->string('kind', 24);

            $table->string('description');
            $table->decimal('amount', 12, 2);

            /*
             * Come si è arrivati all'importo.
             *
             * «Agevolazione 300.000 € × 3% = 9.000 €, sopra il minimo di
             * 2.000 €»: senza questa riga, fra sei mesi nessuno sa più da dove
             * viene il numero, e la verifica si rifà a mano.
             */
            $table->text('explanation')->nullable();

            // pending | invoiced | cancelled
            $table->string('status', 16)->default('pending');

            $table->date('due_at')->nullable();
            $table->timestamp('invoiced_at')->nullable();
            $table->string('invoice_reference')->nullable();
            $table->text('notes')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            /*
             * Una voce per evento, non due.
             *
             * Rifirmare un mandato o ripassare una pratica per «ammessa» non
             * deve creare una seconda riga: due fatture per lo stesso servizio
             * se ne accorge il cliente.
             *
             * ATTENZIONE a cosa copre davvero questo indice: un indice unico
             * ammette più NULL, quindi protegge le voci legate a una pratica
             * (compenso di successo) ma **non** quelle con
             * `grant_application_id` nullo, cioè l'istruttoria. Per quelle la
             * difesa è `firstOrCreate` in `BillingLedger`, e sta scritto qui
             * perché un indice che sembra coprire tutto è peggio di nessun
             * indice.
             */
            $table->unique(['mandate_id', 'grant_application_id', 'kind'], 'billable_items_event_unique');

            $table->index(['client_id', 'status'], 'billable_items_client_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billable_items');
    }
};
