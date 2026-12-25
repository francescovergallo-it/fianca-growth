<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lo Spazio AI del bando: documenti aggiunti dallo studio, testo dei PDF
 * pagina per pagina, domande e risposte. Solo tabelle nuove.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('grant_space_files', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->default('default')->index();
            $table->foreignId('grant_program_id')->constrained()->cascadeOnDelete();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title', 300);
            $table->string('original_filename');
            $table->string('disk', 40);
            $table->string('path', 500);
            $table->unsignedBigInteger('size');
            $table->char('sha256', 64);
            $table->string('text_status', 20)->nullable();
            $table->unsignedInteger('pages')->nullable();
            $table->string('scan_status', 30)->nullable();
            $table->timestamps();

            $table->unique(['grant_program_id', 'sha256']);
        });

        // Una riga appartiene a un documento ufficiale o a uno dello studio.
        Schema::create('grant_text_pages', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->default('default')->index();
            $table->foreignId('grant_program_document_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('grant_space_file_id')->nullable()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('page');
            $table->longText('text');

            $table->unique(['grant_program_document_id', 'page']);
            $table->unique(['grant_space_file_id', 'page']);
        });

        Schema::create('grant_space_questions', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->default('default')->index();
            $table->foreignId('grant_program_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('follows_id')->nullable()->constrained('grant_space_questions')->nullOnDelete();
            $table->foreignId('ai_interaction_id')->nullable()->constrained()->nullOnDelete();
            $table->string('scope', 20);
            $table->text('question');
            $table->string('status', 20);
            $table->longText('answer')->nullable();
            $table->boolean('found')->nullable();
            $table->json('citations')->nullable();
            $table->json('consulted')->nullable();
            $table->decimal('estimated_cost', 8, 2);
            $table->decimal('cost', 10, 4)->nullable();
            $table->text('error')->nullable();
            $table->timestamp('answered_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('grant_space_questions');
        Schema::dropIfExists('grant_text_pages');
        Schema::dropIfExists('grant_space_files');
    }
};
