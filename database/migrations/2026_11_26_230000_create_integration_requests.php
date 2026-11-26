<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Le richieste d'integrazione dalla Regione.
 *
 * Come arrivano
 * -------------
 * La Regione invia una **PEC al cliente** — non allo studio — che segnala una
 * richiesta d'integrazione sulla pratica, da evadere nel portale regionale.
 * Questo è il punto debole del flusso reale: la comunicazione arriva a chi non
 * la sa leggere, e il termine decorre da quel momento.
 *
 * Per questo l'Area Cliente ha un pulsante «ho ricevuto una PEC dalla Regione»
 * che la carica subito e notifica il personale: il tempo che passa fra l'arrivo
 * e la lettura è tempo tolto alla risposta.
 *
 * Il termine si scrive a mano
 * ---------------------------
 * `due_date` è nullable e si inserisce leggendo la PEC. Se il bando dichiara un
 * termine standard si **propone**, ma non si calcola: un termine calcolato
 * sbagliato è peggio di un termine assente, perché fa organizzare il lavoro su
 * una data che l'ente non riconosce.
 *
 * Gli elementi richiesti sono righe, non un testo
 * -----------------------------------------------
 * Una richiesta d'integrazione chiede tre, cinque, dieci cose diverse, e alcune
 * le deve fornire l'impresa, altre lo studio, altre un terzo (il tecnico, la
 * banca). Tenerle in un campo di testo significa non poter dire che cosa manca
 * e a chi: e quello che manca, in Area Cliente, è esattamente ciò che il
 * cliente deve vedere.
 *
 * La risposta sul portale resta manuale
 * -------------------------------------
 * La piattaforma raccoglie, verifica e prepara i file. Il caricamento sul
 * portale regionale lo fa una persona: automatizzarlo richiederebbe credenziali
 * del portale dentro la piattaforma, e non è una cosa da fare di propria
 * iniziativa.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('integration_requests', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->default('default');

            $table->foreignId('grant_application_id')
                ->constrained('grant_applications')
                ->cascadeOnDelete();

            /*
             * La data di RICEZIONE della PEC, non quella di registrazione.
             *
             * Il termine decorre da quando l'ente ha scritto, non da quando
             * noi l'abbiamo saputo: usare la data di registrazione
             * accorcerebbe il termine reale senza dirlo.
             */
            $table->date('received_at');

            $table->foreignId('pec_document_id')->nullable()
                ->constrained('client_documents')->nullOnDelete();

            $table->string('portal_reference')->nullable();

            // Scritto a mano leggendo la PEC: si propone, non si calcola.
            $table->date('due_date')->nullable();

            $table->text('subject')->nullable();

            /*
             * `ricevuta` → `in_lavorazione` → `in_attesa_cliente` → `pronta`
             * → `inviata` → `chiusa`
             */
            $table->string('status', 30)->default('ricevuta');

            $table->date('answered_at')->nullable();
            $table->foreignId('answer_document_id')->nullable()
                ->constrained('client_documents')->nullOnDelete();
            $table->foreignId('receipt_document_id')->nullable()
                ->constrained('client_documents')->nullOnDelete();

            /*
             * Chi l'ha registrata: lo studio o il cliente.
             *
             * Serve a misurare il ritardo di ingresso: se le richieste
             * arrivano quasi sempre dal cliente a giorni di distanza, il
             * problema non e' la piattaforma, e' il canale.
             */
            $table->string('origin', 20)->default('studio');

            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['grant_application_id', 'status'], 'integration_app_status_idx');
            $table->index(['tenant_id', 'due_date'], 'integration_tenant_due_idx');
        });

        Schema::create('integration_request_items', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('integration_request_id')
                ->constrained('integration_requests')
                ->cascadeOnDelete();

            $table->text('description');

            /*
             * Chi deve fornirlo: `impresa` | `studio` | `terzi`.
             *
             * E' il dato che fa funzionare l'Area Cliente: gli elementi
             * dell'impresa diventano «cosa serve da te», gli altri no.
             * Senza, il cliente vedrebbe anche quello che non puo' fare -
             * e chiederebbe conto di righe che non lo riguardano.
             */
            $table->string('responsible', 20)->default('impresa');

            // `richiesto` | `fornito` | `non_applicabile`
            $table->string('status', 20)->default('richiesto');

            $table->foreignId('document_id')->nullable()
                ->constrained('client_documents')->nullOnDelete();

            $table->text('notes')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['integration_request_id', 'status'], 'integration_item_status_idx');
        });

        /*
         * Il termine standard del bando, se dichiarato.
         *
         * Nullable: si PROPONE quando c'e', e non si calcola. Un termine
         * calcolato sbagliato fa organizzare il lavoro su una data che l'ente
         * non riconosce.
         */
        Schema::table('grant_programs', function (Blueprint $table): void {
            $table->unsignedSmallInteger('integration_response_days')->nullable()
                ->after('requires_invoice_in_payment_reason');
        });
    }

    public function down(): void
    {
        Schema::table('grant_programs', function (Blueprint $table): void {
            $table->dropColumn('integration_response_days');
        });

        Schema::dropIfExists('integration_request_items');
        Schema::dropIfExists('integration_requests');
    }
};
