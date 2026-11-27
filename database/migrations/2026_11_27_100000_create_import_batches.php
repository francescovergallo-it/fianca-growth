<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Il registro degli import di documenti.
 *
 * Il brief (§11.4) chiede due cose sull'import delle pratiche già gestite:
 * registrare **chi ha importato e quando**, e poter **annullare** l'import di
 * una pratica prima della conferma finale.
 *
 * Fino a oggi l'origine stava in una nota sul documento («Importato da
 * cartella: …»). Una nota si legge, ma non si interroga: per annullare un
 * import bisognerebbe cercare le note per testo, e un documento la cui nota
 * è stata modificata a mano resterebbe fuori. Un annullamento che lascia
 * indietro qualcosa è peggio di nessun annullamento, perché si usa credendo
 * che pulisca tutto.
 *
 * Da qui ogni documento importato porta l'id del suo import.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_batches', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->default('default');

            $table->foreignId('grant_application_id')
                ->constrained('grant_applications')
                ->cascadeOnDelete();

            // 'cartella' o 'drive': la provenienza, per dire da dove rifare.
            $table->string('source', 20);
            $table->string('source_label', 500);

            /*
             * Tre stati, e la transizione è una sola per verso.
             *
             * `da_confermare` → `confermato` (definitivo) oppure → `annullato`.
             * Dopo la conferma non si annulla più: i documenti a quel punto
             * sono lavoro di qualcuno, e l'eliminazione passa dall'archivio,
             * uno per uno, con il suo audit.
             */
            $table->string('status', 20)->default('da_confermare');

            $table->unsignedInteger('files_imported')->default(0);
            $table->unsignedInteger('files_skipped')->default(0);

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->text('cancel_note')->nullable();

            $table->timestamps();

            $table->index(['grant_application_id', 'status'], 'import_batches_app_status_idx');
        });

        Schema::table('client_documents', function (Blueprint $table): void {
            $table->foreignId('import_batch_id')
                ->nullable()
                ->after('source')
                ->constrained('import_batches', 'id', 'client_documents_import_batch_fk')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        /*
         * La foreign key prima della colonna: MariaDB rifiuta di togliere una
         * colonna che ha ancora il vincolo (errore 1553).
         */
        Schema::table('client_documents', function (Blueprint $table): void {
            $table->dropForeign('client_documents_import_batch_fk');
            $table->dropColumn('import_batch_id');
        });

        Schema::dropIfExists('import_batches');
    }
};
