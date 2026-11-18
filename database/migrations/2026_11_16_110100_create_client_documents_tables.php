<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Archivio documentale unico per azienda.
 *
 * Il punto di questa tabella è una cosa sola: un cliente con cinque bandi
 * aperti deve caricare la visura UNA volta. Oggi la carica cinque volte
 * perché i documenti stanno attaccati alla singola pratica.
 *
 * I file vivono sul disco PRIVATO. Non esiste un percorso pubblico: il
 * download passa sempre da un controller che verifica la policy e registra
 * l'accesso in audit_logs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_documents', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->default('default');

            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();
            $table->foreignId('document_type_id')->constrained('document_types')->restrictOnDelete();

            $table->string('title');
            $table->unsignedSmallInteger('reference_year')->nullable();
            $table->date('document_date')->nullable();

            // Calcolata da document_date + document_types.default_validity_days
            // al salvataggio. NULL = non scade: è diverso da «scaduto», e
            // confonderli renderebbe tutto perennemente in scadenza.
            $table->date('expires_at')->nullable();

            // Le versioni precedenti si conservano: una visura sostituita
            // resta, perché potrebbe essere quella allegata a una domanda già
            // presentata.
            $table->unsignedSmallInteger('version')->default(1);
            $table->foreignId('supersedes_id')->nullable()
                ->constrained('client_documents')->nullOnDelete();
            $table->boolean('is_current')->default(true);

            // File.
            $table->string('disk', 50)->default('local');
            $table->string('path');
            $table->string('original_filename');
            $table->string('mime_type', 150)->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();

            // Hash del contenuto: riconosce il caricamento dello stesso file
            // due volte e permette di verificare che il file non sia cambiato
            // sotto i piedi.
            $table->string('file_hash', 64)->nullable();

            $table->string('source', 30)->default('staff_upload');
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();

            // Verifica da parte dello staff. `verification_note` è il motivo
            // del rifiuto, ed è l'unico campo di verifica che il cliente
            // legge: senza, un documento rifiutato è un vicolo cieco.
            $table->string('verification_status', 20)->default('da_verificare');
            $table->text('verification_note')->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();

            // Esito della scansione antivirus. Oggi l'implementazione è un
            // no-op che registra; la colonna esiste perché attivare ClamAV
            // non deve richiedere una migrazione.
            $table->string('scan_status', 20)->default('non_eseguita');
            $table->text('scan_result')->nullable();

            // Sincronizzazione Drive opzionale: il database resta la fonte di
            // verità su cosa esiste e dove.
            $table->string('google_drive_file_id')->nullable();
            $table->string('google_drive_file_url')->nullable();

            $table->text('notes')->nullable();

            $table->softDeletes();
            $table->timestamps();

            $table->index(['client_id', 'document_type_id', 'is_current']);
            $table->index(['client_id', 'expires_at']);
            $table->index(['client_id', 'verification_status']);
            $table->index('tenant_id');
        });

        /*
         * Raccordo fra i documenti richiesti dal bando e quelli effettivamente
         * presenti in archivio.
         *
         * Una riga per ogni documento che la pratica deve avere. Nasce
         * `missing` quando la pratica viene creata, e si collega a un
         * client_document quando il documento arriva — o quando si trova già
         * valido in archivio.
         */
        Schema::create('grant_application_documents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('grant_application_id')
                ->constrained('grant_applications')->cascadeOnDelete();

            // Nullable: un documento può essere allegato alla pratica anche
            // se il bando non lo chiedeva espressamente.
            /*
             * Vincolo con nome esplicito: quello generato
             * (`grant_application_documents_grant_document_requirement_id_foreign`)
             * e' di 65 caratteri, uno oltre il limite di MySQL e MariaDB.
             */
            $table->foreignId('grant_document_requirement_id')->nullable()
                ->constrained(
                    table: 'grant_document_requirements',
                    indexName: 'gad_requirement_foreign'
                )->nullOnDelete();

            $table->foreignId('client_document_id')->nullable()
                ->constrained('client_documents')->nullOnDelete();

            // Tipo del documento atteso. Ridondante quando c'è il requisito
            // di catalogo, ma necessario quando non c'è: un documento chiesto
            // fuori catalogo deve comunque sapere cos'è, altrimenti il riuso
            // dall'archivio non può funzionare.
            $table->foreignId('document_type_id')->nullable()
                ->constrained('document_types')->nullOnDelete();

            $table->string('phase', 30);
            $table->boolean('is_mandatory')->default(true);
            $table->string('status', 20)->default('missing');

            // Nome libero del documento. Serve quando il requisito non viene
            // dal catalogo (documento chiesto a voce dall'ente) e per
            // conservare il nome delle vecchie checklist di progetto.
            $table->string('title')->nullable();
            $table->date('due_date')->nullable();
            $table->date('delivered_at')->nullable();
            $table->text('note')->nullable();

            // Un documento della pratica può vivere solo su Drive, senza una
            // copia nell'archivio: è la situazione delle checklist
            // preesistenti, e cancellarne il riferimento perderebbe l'unico
            // puntatore al file.
            $table->string('google_drive_file_id')->nullable();
            $table->string('google_drive_file_url')->nullable();

            $table->foreignId('linked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('linked_at')->nullable();

            // Riga creata dalla migrazione delle vecchie
            // project_grant_checklists.
            $table->unsignedBigInteger('migrated_from_checklist_id')->nullable();

            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['grant_application_id', 'phase']);
            $table->index(['grant_application_id', 'status']);
            $table->index('migrated_from_checklist_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('grant_application_documents');
        Schema::dropIfExists('client_documents');
    }
};
