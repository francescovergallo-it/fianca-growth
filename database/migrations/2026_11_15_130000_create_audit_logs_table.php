<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Registro delle azioni rilevanti: accessi, download e upload di documenti
 * cliente, cambi di ruolo, export, modifiche alla configurazione.
 *
 * Nessun contenuto sensibile finisce in `meta`: solo riferimenti (nomi file,
 * id, ruoli) utili a ricostruire chi ha fatto cosa e quando.
 *
 * La tabella non ha `updated_at`: una riga di audit non si modifica.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->string('action', 60)->index();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // L'email resta anche se l'utente viene eliminato, e serve per i
            // tentativi di accesso falliti dove nessun utente è autenticato.
            $table->string('actor_email')->nullable()->index();
            $table->string('subject_type')->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->foreignId('client_id')->nullable()->constrained()->nullOnDelete();
            $table->string('ip', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('created_at')->nullable()->index();

            $table->index(['subject_type', 'subject_id']);
            $table->index(['action', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
    }
};
