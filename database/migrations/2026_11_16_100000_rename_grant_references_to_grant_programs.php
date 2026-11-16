<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * `grant_references` descriveva già un bando: nome, ente erogatore,
 * descrizione, cartelle Drive. L'entità non cambia, cambia il nome.
 *
 * Perché rinominare invece di creare una tabella nuova e migrare: creando
 * `grant_programs` a parte resterebbero due cataloghi vivi insieme, e ogni
 * query esistente andrebbe decisa caso per caso. Qui invece non esiste un
 * istante in cui i due cataloghi coesistono, e i riferimenti alle cartelle
 * Drive restano dove sono.
 *
 * `projects.grant_reference_id` NON viene rinominata: la colonna resta fino
 * alla validazione della fase 3, poi si rimuove in una migrazione separata.
 * SQLite e MySQL aggiornano da soli il riferimento della chiave esterna alla
 * tabella rinominata.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Idempotente: se la tabella è già stata rinominata, non fare nulla.
        if (! Schema::hasTable('grant_references') || Schema::hasTable('grant_programs')) {
            return;
        }

        Schema::rename('grant_references', 'grant_programs');
    }

    public function down(): void
    {
        if (! Schema::hasTable('grant_programs') || Schema::hasTable('grant_references')) {
            return;
        }

        Schema::rename('grant_programs', 'grant_references');
    }
};
