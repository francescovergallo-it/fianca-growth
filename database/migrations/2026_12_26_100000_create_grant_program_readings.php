<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La lettura dei documenti ufficiali di un bando.
 *
 * Solo aggiunte: colonne nullable sul bando e tre tabelle nuove. Vuoto vuol
 * dire «nessuno l'ha letto», come per le regole di rendicontazione.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grant_programs', function (Blueprint $table): void {
            $table->string('territory_level', 20)->nullable();
            $table->string('selection_mode', 20)->nullable();
            $table->text('beneficiaries')->nullable();
            $table->decimal('total_budget', 16, 2)->nullable();
            $table->decimal('min_investment_amount', 14, 2)->nullable();
            $table->decimal('max_investment_amount', 14, 2)->nullable();
            $table->text('excluded_expenses')->nullable();
            $table->text('reporting_rules')->nullable();
            $table->boolean('requires_cig')->nullable();
        });

        Schema::create('grant_program_documents', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 64)->index();
            $table->foreignId('grant_program_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20);
            $table->string('title', 300);

            // Da dove arriva: l'indirizzo, oppure chi l'ha caricato.
            $table->text('source_url')->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('etag', 255)->nullable();
            $table->string('last_modified', 100)->nullable();

            $table->char('sha256', 64);
            $table->unsignedInteger('version')->default(1);
            $table->boolean('is_current')->default(true);
            $table->timestamp('acquired_at');
            $table->date('issued_on')->nullable();

            $table->string('disk', 30);
            $table->string('path', 500);
            $table->string('original_filename', 255);
            $table->string('mime_type', 120);
            $table->unsignedBigInteger('size');
            $table->string('text_status', 20)->nullable();
            $table->unsignedInteger('pages')->nullable();
            $table->string('scan_status', 20)->nullable();
            $table->timestamps();

            $table->unique(['grant_program_id', 'sha256'], 'grant_program_documents_file_unique');
        });

        Schema::create('grant_program_readings', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 64)->index();
            $table->foreignId('grant_program_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('status', 20);
            $table->text('error')->nullable();
            $table->json('problems')->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::create('grant_program_fields', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 64)->index();
            $table->foreignId('grant_program_id')->constrained()->cascadeOnDelete();
            $table->string('field', 60);
            $table->string('status', 20);
            $table->json('candidates')->nullable();
            $table->string('issue', 500)->nullable();

            // Quello che una lettura successiva trova di diverso da un campo
            // già deciso: aspetta una risposta, non lo sovrascrive.
            $table->json('new_candidates')->nullable();

            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->unique(['grant_program_id', 'field'], 'grant_program_fields_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('grant_program_fields');
        Schema::dropIfExists('grant_program_readings');
        Schema::dropIfExists('grant_program_documents');

        Schema::table('grant_programs', function (Blueprint $table): void {
            $table->dropColumn([
                'territory_level', 'selection_mode', 'beneficiaries', 'total_budget',
                'min_investment_amount', 'max_investment_amount', 'excluded_expenses', 'reporting_rules', 'requires_cig',
            ]);
        });
    }
};
