<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Le bozze dei documenti di progetto, con le versioni. Solo tabelle nuove. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('grant_drafts', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->default('default')->index();
            $table->foreignId('grant_program_id')->constrained()->cascadeOnDelete();
            // Con i dati di un'azienda la bozza segue l'azienda: se restasse
            // senza, la vedrebbe tutto lo studio.
            $table->foreignId('client_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('grant_application_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('kind', 30);
            $table->string('title', 200);
            $table->text('instructions')->nullable();
            $table->json('document_ids')->nullable();
            $table->json('sections');
            $table->unsignedInteger('revision')->default(1);
            $table->string('ai_task', 20)->nullable();
            $table->timestamp('ai_touched_at')->nullable();
            $table->text('ai_error')->nullable();
            $table->json('skipped')->nullable();
            $table->decimal('cost', 10, 4)->default(0);
            $table->timestamps();
        });

        Schema::create('grant_draft_versions', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->default('default')->index();
            $table->foreignId('grant_draft_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('number');
            $table->string('reason', 200);
            $table->json('sections');
            $table->timestamp('created_at')->nullable();

            $table->unique(['grant_draft_id', 'number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('grant_draft_versions');
        Schema::dropIfExists('grant_drafts');
    }
};
