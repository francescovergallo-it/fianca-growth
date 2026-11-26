<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La liberatoria del fornitore.
 *
 * È la dichiarazione con cui il fornitore conferma di aver ricevuto il
 * pagamento. Buona prassi in ogni bando, obbligatoria in alcuni — e
 * l'obbligatorietà è un dato del bando, non una costante.
 *
 * Il link di caricamento monouso
 * ------------------------------
 * Il fornitore non è un utente della piattaforma e non deve diventarlo: dargli
 * un accesso significherebbe un'utenza in più da gestire, da disattivare, da
 * ricordare. Il link firmato con scadenza apre **una sola pagina** — quel
 * caricamento — e niente altro.
 *
 * Quello che il link NON deve fare
 * --------------------------------
 * Non deve mostrare la pratica, né l'importo del contributo, né gli altri
 * documenti: il fornitore ha diritto di sapere che gli si chiede una
 * liberatoria su una sua fattura, non quanto l'impresa prende di agevolazione.
 * Per questo il token sta su **questa** riga e non è una sessione.
 *
 * `used_at` lo chiude
 * -------------------
 * Un link che resta valido dopo l'uso è un link che gira nelle email del
 * fornitore per mesi. Si chiude al primo caricamento riuscito.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_releases', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->default('default');

            $table->foreignId('procurement_id')
                ->constrained('procurements')
                ->cascadeOnDelete();

            $table->foreignId('supplier_id')->nullable()
                ->constrained('suppliers')->nullOnDelete();

            // `richiesta` | `inviata` | `ricevuta` | `verificata` | `rifiutata`
            $table->string('status', 20)->default('richiesta');

            /*
             * Il facsimile precompilato e la liberatoria firmata: due
             * documenti diversi.
             *
             * Confonderli farebbe risultare «ricevuta» una liberatoria di cui
             * esiste solo il modello che abbiamo mandato noi.
             */
            $table->foreignId('facsimile_document_id')->nullable()
                ->constrained('client_documents')->nullOnDelete();

            $table->foreignId('signed_document_id')->nullable()
                ->constrained('client_documents')->nullOnDelete();

            $table->string('sent_to_email')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('received_at')->nullable();

            /*
             * Il token del link monouso.
             *
             * Unico e indicizzato: la pagina si trova dal token, e un token
             * duplicato aprirebbe il caricamento sbagliato.
             */
            $table->string('upload_token', 64)->nullable()->unique();
            $table->timestamp('upload_token_expires_at')->nullable();
            $table->timestamp('upload_token_used_at')->nullable();

            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();

            $table->index(['procurement_id', 'status'], 'supplier_release_status_idx');
        });

        /*
         * L'obbligatorietà della liberatoria, per bando.
         *
         * Nullable: nullo significa «nessuno l'ha letto nell'Avviso», e la
         * liberatoria resta consigliata senza bloccare. Un `true` predefinito
         * bloccherebbe il completamento di acquisti che il bando considera a
         * posto; un `false` predefinito affermerebbe che non serve, su una
         * regola che non è stata verificata.
         */
        Schema::table('grant_programs', function (Blueprint $table): void {
            $table->boolean('requires_supplier_release')->nullable()
                ->after('integration_response_days');

            // Il facsimile da usare per questo bando, se c'è un modello suo.
            $table->text('supplier_release_template')->nullable()
                ->after('requires_supplier_release');
        });
    }

    public function down(): void
    {
        Schema::table('grant_programs', function (Blueprint $table): void {
            $table->dropColumn(['requires_supplier_release', 'supplier_release_template']);
        });

        Schema::dropIfExists('supplier_releases');
    }
};
