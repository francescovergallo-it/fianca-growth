<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * I link per scegliere la password che manda lo studio (utente nuovo, o
 * password dimenticata segnalata all'amministratore).
 *
 * Tabella a parte da `password_reset_tokens`: questi link valgono 72 ore,
 * quelli chiesti da soli dalla pagina di accesso 60 minuti. Con una tabella
 * sola un link di un tipo varrebbe anche per l'altro, e la scadenza breve
 * della reimpostazione non servirebbe piu' a niente.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_setup_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_setup_tokens');
    }
};
