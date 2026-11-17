<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Notion in entrata: note di riunione e registro degli import.
 *
 * **`client_notes`** è il posto dove arrivano le note scritte in Notion. Non
 * si usa `clients.notes` — quello è un campo di testo libero, e appenderci
 * ogni verbale significherebbe che un salvataggio della scheda cancella
 * mezz'ora di riunione.
 *
 * `external_id` + `content_hash` rendono l'import **idempotente**: la stessa
 * pagina Notion importata due volte aggiorna la nota esistente invece di
 * crearne un'altra, e se non è cambiata non la riscrive nemmeno.
 *
 * **`notion_import_logs`** esiste per una ragione precisa. La regola decisa è
 * che l'import **crea i clienti che non esistono e non modifica mai quelli
 * esistenti**: dove i dati divergono, le differenze si *segnalano*. Un avviso
 * che vive solo in un log di sistema o in cache non è una segnalazione — fra
 * un mese nessuno sa che la partita IVA su Notion è diversa da quella in
 * FIANCA. Qui le differenze restano scritte, con la pagina da cui vengono.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_notes', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->default('default');

            $table->foreignId('client_id')->constrained()->cascadeOnDelete();

            $table->string('title');
            $table->text('body')->nullable();

            // 'manual' | 'notion'. Da dove viene: una nota importata non si
            // modifica a mano, perché il prossimo import la sovrascriverebbe.
            $table->string('source', 20)->default('manual');

            /*
             * L'id della pagina Notion.
             *
             * Nullable perché le note scritte in FIANCA non ne hanno una. In
             * SQLite come in MariaDB un indice unico ammette più NULL, quindi
             * il vincolo vale solo per le note importate — che è esattamente
             * ciò che serve.
             */
            $table->string('external_id', 64)->nullable();
            $table->string('external_url', 500)->nullable();

            $table->string('content_hash', 64)->nullable();

            $table->string('author_name')->nullable();
            $table->date('occurred_on')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();

            $table->unique(['source', 'external_id'], 'client_notes_external_unique');
            $table->index(['client_id', 'occurred_on']);
        });

        Schema::create('notion_import_logs', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->default('default');

            // 'meeting_notes' | 'crm'
            $table->string('target', 40);

            // 'created' | 'updated' | 'unchanged' | 'skipped' | 'differences'
            $table->string('outcome', 20);

            $table->string('notion_page_id', 64)->nullable();

            // Di cosa parla la riga: la ragione sociale, il titolo della nota.
            $table->string('subject', 300)->nullable();

            // Il motivo, in italiano e azionabile: «nessun cliente
            // corrispondente a "Rossi Srl"» dice cosa fare, «skipped» no.
            $table->text('detail')->nullable();

            $table->foreignId('client_id')->nullable()->constrained()->nullOnDelete();

            $table->timestamp('imported_at');
            $table->timestamps();

            $table->index(['target', 'imported_at']);
            $table->index(['outcome', 'imported_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notion_import_logs');
        Schema::dropIfExists('client_notes');
    }
};
