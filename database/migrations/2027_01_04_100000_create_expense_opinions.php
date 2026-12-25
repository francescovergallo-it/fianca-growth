<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Questa spesa è ammissibile?»: la domanda del cliente su una fattura.
 *
 * Sta fuori dalla conversazione perché lì il cliente legge tutto: la bozza e
 * le fonti sono solo dello studio.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expense_opinions', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 64)->default('default')->index();
            $table->foreignId('message_thread_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('grant_application_id')->constrained()->cascadeOnDelete();
            $table->foreignId('grant_program_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('expense_id')->nullable()->constrained()->nullOnDelete();

            $table->text('draft')->nullable();
            $table->json('sources')->nullable();
            $table->string('drafted_with', 60)->nullable();
            $table->timestamp('drafted_at')->nullable();

            $table->foreignId('answered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('answered_at')->nullable();

            // La nota per tutti da aggiungere al bando, senza dati del cliente.
            $table->text('program_note')->nullable();
            $table->string('program_note_status', 20)->nullable()->index();
            $table->foreignId('program_note_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expense_opinions');
    }
};
