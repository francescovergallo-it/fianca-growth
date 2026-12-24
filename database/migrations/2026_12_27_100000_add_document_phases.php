<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Documenti per fase: aggiunge soltanto, non converte.
 *
 * La vecchia fase «Valutazione» e le pratiche già aperte si convertono dalla
 * pagina dedicata, dopo averne visto l'anteprima.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grant_programs', function (Blueprint $table): void {
            $table->boolean('has_interim_reports')->default(false);

            // Le fasi per cui qualcuno ha dichiarato che non serve nessun documento.
            $table->json('phases_without_documents')->nullable();
        });

        Schema::table('grant_document_requirements', function (Blueprint $table): void {
            // Solo per lo studio: non esce mai verso l'Area Cliente.
            $table->text('internal_notes')->nullable();
            $table->boolean('needs_review')->default(false);
        });

        Schema::table('grant_application_documents', function (Blueprint $table): void {
            // SAL 1, SAL 2...: le altre fasi restano a 1.
            $table->unsignedSmallInteger('phase_number')->default(1);
            $table->boolean('needs_review')->default(false);
        });

        Schema::create('grant_application_phases', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('grant_application_id')->constrained('grant_applications')->cascadeOnDelete();
            $table->string('phase', 30);
            $table->unsignedSmallInteger('number')->default(1);
            $table->foreignId('opened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('opened_at')->nullable();
            $table->timestamps();

            $table->unique(['grant_application_id', 'phase', 'number'], 'grant_app_phase_unique');
        });

        Schema::table('grant_applications', function (Blueprint $table): void {
            // Il provvedimento di concessione, nell'archivio del cliente.
            $table->foreignId('grant_document_id')->nullable()->constrained('client_documents')->nullOnDelete();
        });

        // `'*'` = tipo comune a tutti gli studi, come per le norme.
        Schema::table('document_types', function (Blueprint $table): void {
            $table->string('tenant_id', 64)->default('*');
            $table->index('tenant_id');
        });

        // Un bando che già chiede documenti di SAL prevede i SAL.
        DB::table('grant_programs')
            ->whereIn('id', DB::table('grant_document_requirements')->where('phase', 'interim_report')->select('grant_program_id'))
            ->update(['has_interim_reports' => true]);
    }

    public function down(): void
    {
        Schema::table('document_types', function (Blueprint $table): void {
            $table->dropIndex(['tenant_id']);
        });
        Schema::table('document_types', function (Blueprint $table): void {
            $table->dropColumn('tenant_id');
        });

        Schema::table('grant_applications', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('grant_document_id');
        });

        Schema::dropIfExists('grant_application_phases');

        Schema::table('grant_application_documents', function (Blueprint $table): void {
            $table->dropColumn(['phase_number', 'needs_review']);
        });
        Schema::table('grant_document_requirements', function (Blueprint $table): void {
            $table->dropColumn(['internal_notes', 'needs_review']);
        });
        Schema::table('grant_programs', function (Blueprint $table): void {
            $table->dropColumn(['has_interim_reports', 'phases_without_documents']);
        });
    }
};
