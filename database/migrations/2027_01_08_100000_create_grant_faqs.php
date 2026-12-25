<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Le domande frequenti di un bando: risposte che una persona ha controllato.
 * Restano anche se si elimina la domanda da cui vengono. Solo una tabella nuova.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('grant_faqs', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->default('default')->index();
            $table->foreignId('grant_program_id')->constrained()->cascadeOnDelete();
            $table->foreignId('grant_space_question_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->text('question');
            $table->longText('answer');
            $table->boolean('edited')->default(false);
            $table->json('citations');
            $table->json('official_document_ids');
            $table->foreignId('checked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('checked_by_name');
            $table->timestamp('checked_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('grant_faqs');
    }
};
