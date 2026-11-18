<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Il registro di cosa è stato chiesto al cliente.
 *
 * Obiettivo dichiarato dal committente: **nessun «non mi avete chiesto quel
 * documento»**. Oggi la richiesta vive in una telefonata, in una mail o in un
 * messaggio: quando l'ente chiude per carenza documentale, nessuno riesce più
 * a ricostruire che cosa era stato chiesto, quando, e quante volte.
 *
 * Non è una seconda lista di documenti
 * ------------------------------------
 * I documenti stanno in `client_documents` e i requisiti dei bandi in
 * `grant_document_requirements`. Qui c'è soltanto **l'atto della richiesta**:
 * chi l'ha fatta, quando, con quale scadenza, quanti solleciti, e come è
 * finita. Duplicare l'elenco dei documenti produrrebbe due verità, e quella
 * sbagliata verrebbe mostrata al cliente.
 *
 * Si chiude da sola
 * -----------------
 * Quando arriva un documento del tipo richiesto, la richiesta passa a
 * «ricevuta» senza che nessuno ci clicchi sopra. Una richiesta che si chiude a
 * mano resta aperta per sempre: nessuno torna indietro a chiuderla, e dopo un
 * mese il registro mostra arretrati che non esistono — che è il modo più
 * rapido per smettere di guardarlo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_requests', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 64)->index();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();

            /*
             * La pratica per cui serve, quando è per una pratica.
             *
             * Nullable: in profilazione si chiedono documenti prima che
             * esista una pratica, ed è proprio la fase in cui si rischia di
             * perdere traccia di cosa è stato chiesto.
             */
            $table->foreignId('grant_application_id')->nullable()
                ->constrained()->nullOnDelete();

            /*
             * Il tipo, quando è un tipo conosciuto.
             *
             * Nullable perché si chiedono anche cose che non sono un tipo in
             * catalogo («la planimetria del capannone»): obbligarlo
             * costringerebbe a inventare tipi, e il catalogo diventerebbe
             * illeggibile.
             */
            $table->foreignId('document_type_id')->nullable()
                ->constrained()->nullOnDelete();

            // Sempre valorizzato: è il testo che il cliente legge.
            $table->string('title');
            $table->text('instructions')->nullable();

            $table->string('status', 16)->default('pending');
            $table->date('due_at')->nullable();

            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('requested_at')->nullable();

            /*
             * I solleciti si contano.
             *
             * È la differenza fra «ve l'avevamo chiesto» e «ve l'abbiamo
             * chiesto il 3 marzo, risollecitato il 18 e il 29»: la seconda
             * frase chiude la discussione, la prima la apre.
             */
            $table->unsignedSmallInteger('reminder_count')->default(0);
            $table->timestamp('last_reminder_at')->nullable();

            $table->foreignId('fulfilled_document_id')->nullable()
                ->constrained('client_documents')->nullOnDelete();
            $table->timestamp('fulfilled_at')->nullable();

            // Perché una richiesta è stata annullata o non serve più.
            $table->text('resolution_note')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();

            // Le due query che si fanno davvero: «cosa è aperto per questo
            // cliente» e «cosa è scaduto».
            $table->index(['client_id', 'status'], 'document_requests_client_status_index');
            $table->index(['status', 'due_at'], 'document_requests_status_due_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_requests');
    }
};
