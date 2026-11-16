<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Avvisi.
 *
 * Due colonne reggono il senso di questa tabella.
 *
 * `client_message` è **nullable, e di proposito**: se è vuoto, il cliente non
 * vede l'avviso. La maggior parte degli avvisi è lavoro interno dello studio —
 * «pratica ferma da 50 giorni» — e girarli al cliente produrrebbe ansia senza
 * dargli nulla da fare. Un avviso arriva al cliente solo se qualcuno ha
 * scritto un testo pensato per lui.
 *
 * `dedupe_key` impedisce che lo stesso avviso nasca ogni giorno. Senza, un
 * comando schedulato riempirebbe la pagina di duplicati in una settimana e
 * nessuno la guarderebbe più.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('alerts', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->default('default');

            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();
            $table->foreignId('grant_application_id')->nullable()
                ->constrained('grant_applications')->cascadeOnDelete();

            $table->string('type', 50);
            $table->string('severity', 20)->default('warning');

            $table->text('staff_message');

            // NULL = il cliente non vede nulla.
            $table->text('client_message')->nullable();

            $table->date('due_date')->nullable();

            $table->string('status', 20)->default('aperto');
            $table->text('resolution_note')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();

            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();

            /*
             * Chiave di deduplica.
             *
             * Unica SOLO fra gli avvisi aperti: un avviso risolto e poi
             * ripresentatosi deve poter rinascere, altrimenti un documento
             * scaduto di nuovo non verrebbe segnalato.
             * Il vincolo non è a livello di indice unico perché SQLite e MySQL
             * non supportano allo stesso modo gli indici unici parziali: lo
             * garantisce AlertEngine, con un indice che rende la ricerca
             * istantanea.
             */
            $table->string('dedupe_key');

            // Dati di contesto per il messaggio: importi, nomi, giorni.
            $table->json('context')->nullable();

            $table->timestamps();

            $table->index(['dedupe_key', 'status']);
            $table->index(['client_id', 'status']);
            $table->index(['grant_application_id', 'status']);
            $table->index(['status', 'due_date']);
            $table->index(['assigned_to', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('alerts');
    }
};
