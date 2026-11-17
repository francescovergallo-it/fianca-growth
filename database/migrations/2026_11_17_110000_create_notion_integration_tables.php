<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Integrazione Notion: collegamenti e flag per cliente.
 *
 * `notion_sync_links` è la tabella che rende la sincronizzazione
 * **idempotente**. Senza, ogni esecuzione creerebbe pagine nuove: dopo una
 * settimana di riallineamenti notturni il database Notion conterrebbe sette
 * copie di ogni pratica, e nessuno saprebbe quale guardare.
 *
 * `content_hash` evita le scritture inutili. Notion accetta circa 3 richieste
 * al secondo: riscrivere ogni notte cento pratiche che non sono cambiate
 * consumerebbe il limite senza cambiare niente, e lascerebbe le pratiche
 * davvero modificate in coda.
 *
 * `last_error` sta qui e non solo nei log perché l'errore va **mostrato** nella
 * pagina Integrazioni: una sincronizzazione che fallisce in silenzio è peggio
 * di una che non esiste — si continua a guardare un Notion fermo credendolo
 * aggiornato.
 *
 * `clients.notion_sync_enabled` è per cliente e **spento per default**: i dati
 * di un'azienda non escono verso un servizio esterno perché qualcuno ha
 * attivato un'integrazione, ma perché per quell'azienda si è deciso di farlo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notion_sync_links', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->default('default');

            /*
             * Il modello locale, in forma polimorfica.
             *
             * `syncable_type` + `syncable_id` invece di una colonna per tipo:
             * i tipi sincronizzati crescono (pratiche, azioni, scadenze,
             * clienti) e una colonna per ciascuno vorrebbe dire una
             * migrazione per ogni tipo nuovo.
             */
            $table->string('syncable_type');
            $table->unsignedBigInteger('syncable_id');

            // A quale database Notion appartiene: applications, deadlines…
            $table->string('target', 40);

            $table->string('notion_page_id', 64)->nullable();

            /*
             * Hash del contenuto inviato.
             *
             * Se non cambia, non si riscrive. Niente di crittografico: serve
             * solo a distinguere «uguale» da «diverso».
             */
            $table->string('content_hash', 64)->nullable();

            $table->timestamp('last_synced_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->unsignedSmallInteger('failures')->default(0);

            $table->timestamps();

            /*
             * Un solo collegamento per modello e destinazione.
             *
             * È il vincolo che garantisce l'idempotenza a livello di
             * database, non solo nel codice: due job in parallelo sulla
             * stessa pratica non possono creare due pagine.
             */
            $table->unique(['syncable_type', 'syncable_id', 'target'], 'notion_links_unique');
            $table->index(['target', 'last_synced_at']);
        });

        Schema::table('clients', function (Blueprint $table): void {
            $table->boolean('notion_sync_enabled')->default(false)->after('tenant_id');
        });
    }

    public function down(): void
    {
        Schema::table('clients', function (Blueprint $table): void {
            $table->dropColumn('notion_sync_enabled');
        });

        Schema::dropIfExists('notion_sync_links');
    }
};
