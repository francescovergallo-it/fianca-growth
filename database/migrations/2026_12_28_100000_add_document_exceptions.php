<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Eredità ed eccezioni dei documenti: aggiunge soltanto.
 *
 * Nessuna pratica cambia elenco con questa migrazione: chi è rimasto indietro
 * si aggiorna al primo salvataggio del bando, dopo averne visto l'anteprima.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grant_application_documents', function (Blueprint $table): void {
            // 'program' = dal bando, 'application' = aggiunto su questa pratica.
            $table->string('origin', 20)->default('program');

            // Le istruzioni per chi non ha (più) un requisito del bando da cui leggerle.
            $table->text('client_instructions')->nullable();

            // Non richiesto: per scelta su questa pratica, o perché il bando non lo chiede più.
            $table->timestamp('not_required_at')->nullable();
            $table->string('not_required_cause', 20)->nullable();
            $table->string('not_required_reason', 500)->nullable();
            $table->foreignId('not_required_by')->nullable()->constrained('users')->nullOnDelete();
        });

        // Le righe delle vecchie checklist non vengono da nessun bando.
        DB::table('grant_application_documents')
            ->whereNotNull('migrated_from_checklist_id')
            ->whereNull('grant_document_requirement_id')
            ->update(['origin' => 'application']);

        Schema::create('grant_document_changes', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 64)->default('default')->index();

            // Una modifica del bando è un gruppo solo, su quante pratiche tocca.
            $table->uuid('batch')->index();
            $table->foreignId('grant_application_id')->constrained('grant_applications')->cascadeOnDelete();
            $table->foreignId('grant_application_document_id')->nullable()
                ->constrained('grant_application_documents', 'id', 'grant_doc_change_document_fk')->nullOnDelete();
            $table->string('scope', 20);
            $table->string('action', 20);
            $table->string('title');
            $table->string('phase', 30);
            $table->unsignedSmallInteger('phase_number')->default(1);
            $table->string('reason', 500)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('grant_document_changes');

        Schema::table('grant_application_documents', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('not_required_by');
        });
        Schema::table('grant_application_documents', function (Blueprint $table): void {
            $table->dropColumn(['origin', 'client_instructions', 'not_required_at', 'not_required_cause', 'not_required_reason']);
        });
    }
};
