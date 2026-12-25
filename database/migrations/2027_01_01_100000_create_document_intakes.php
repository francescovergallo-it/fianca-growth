<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * L'area di attesa: file caricati insieme o presi da una cartella Drive, con
 * la proposta di dove vanno. Entrano in archivio solo quando una persona conferma.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_intakes', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->default('default')->index();
            $table->string('source', 20);
            $table->string('label', 500);
            $table->string('drive_folder_id')->nullable()->index();
            $table->foreignId('client_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('grant_application_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 20);
            $table->string('run_token', 40)->nullable();
            $table->timestamp('listed_at')->nullable();
            $table->text('error')->nullable();
            $table->json('problems')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('document_intake_files', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->default('default')->index();
            $table->foreignId('document_intake_id')->constrained()->cascadeOnDelete();
            $table->string('filename', 500);
            $table->string('folder_path', 1000)->nullable();

            // Lo stesso file di Drive non entra due volte nello stesso lotto; se
            // cambia contenuto cambia `drive_stamp`, ed è un file nuovo.
            $table->string('drive_file_id', 120)->nullable();
            $table->string('drive_stamp', 64)->nullable();

            $table->string('disk', 40)->nullable();
            $table->string('path', 500)->nullable();
            $table->string('mime_type', 150)->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->string('file_hash', 64)->nullable()->index();

            $table->string('status', 20)->index();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->text('error')->nullable();

            $table->foreignId('client_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('document_type_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('grant_application_document_id')->nullable()->constrained()->nullOnDelete();
            $table->date('document_date')->nullable();
            $table->date('expires_at')->nullable();
            $table->boolean('has_no_expiry')->default(false);
            $table->unsignedSmallInteger('reference_year')->nullable();
            $table->json('flags')->nullable();
            $table->json('reasons')->nullable();

            $table->string('ai_status', 20)->nullable();
            $table->string('ai_service', 60)->nullable();
            // Qualcuno l'ha aperto e ha chiesto di mandarlo intero.
            $table->boolean('ai_whole')->default(false);

            $table->foreignId('client_document_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('handled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('handled_at')->nullable();
            $table->timestamps();

            $table->unique(['document_intake_id', 'drive_file_id', 'drive_stamp'], 'intake_drive_file_unique');
        });

        // La pratica di un import nato da un lotto: la conferma c'è già stata, file per file.
        Schema::table('import_batches', function (Blueprint $table): void {
            $table->foreignId('document_intake_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('import_batches', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('document_intake_id');
        });
        Schema::dropIfExists('document_intake_files');
        Schema::dropIfExists('document_intakes');
    }
};
