<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Riferimento al bando sulla commessa.
 *
 * **Rinominata** da `2026_04_14_145534` a `..._145600`: aveva lo stesso
 * timestamp di `create_grant_references_table`, e a parità di timestamp
 * Laravel ordina per nome — quindi `add_…` girava **prima** di `create_…` e la
 * chiave esterna puntava a una tabella che non esisteva ancora. SQLite non se
 * ne accorge (accetta un riferimento a una tabella assente); MariaDB rifiuta
 * con «errno 150, Foreign key constraint is incorrectly formed».
 *
 * `up()` è **idempotente** perché il rinomino la fa risultare nuova sui
 * database in cui era già stata eseguita con il vecchio nome.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('projects', 'grant_reference_id')) {
            return;
        }

        Schema::table('projects', function (Blueprint $table) {
            $table->foreignId('grant_reference_id')
                ->nullable()
                ->after('parent_project_id')
                ->constrained('grant_references')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('projects', 'grant_reference_id')) {
            return;
        }

        Schema::table('projects', function (Blueprint $table) {
            $table->dropConstrainedForeignId('grant_reference_id');
        });
    }
};
