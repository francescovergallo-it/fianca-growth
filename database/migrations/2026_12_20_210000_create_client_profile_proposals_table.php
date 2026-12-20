<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * I dati aziendali proposti dal cliente, in attesa dello studio.
 *
 * Non si scrivono subito su `clients`: un ATECO o una partita IVA sbagliati
 * finirebbero nella domanda di un bando senza che nessuno li abbia guardati.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_profile_proposals', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 64)->default('default')->index();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->json('proposed_changes');

            // Cresce a ogni modifica: chi approva deve aver visto l'ultima.
            $table->unsignedInteger('revision')->default(1);
            $table->string('status', 20)->default('pending');
            $table->json('accepted_fields')->nullable();
            $table->text('review_note')->nullable();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->index(['client_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_profile_proposals');
    }
};
