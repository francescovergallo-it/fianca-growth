<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Colonne contrattuali sulle azioni del piano.
 *
 * **Rinominata** da `2026_04_14_161440` a `..._161500`: aveva lo stesso
 * timestamp di `create_project_contract_uploads_table`, e a parità di
 * timestamp Laravel ordina per nome — quindi `add_…` girava **prima** di
 * `create_…` e la chiave esterna puntava a una tabella che non esisteva
 * ancora. SQLite non se ne accorge (accetta un riferimento a una tabella
 * assente); MariaDB rifiuta con «errno 150, Foreign key constraint is
 * incorrectly formed». L'errore si sarebbe visto solo al primo `migrate` in
 * produzione.
 *
 * `up()` è **idempotente** perché il rinomino la fa risultare nuova sui
 * database in cui era già stata eseguita con il vecchio nome: senza la
 * verifica, lì fallirebbe con «colonna già esistente».
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('action_plans', 'parent_action_plan_id')) {
            return;
        }

        Schema::table('action_plans', function (Blueprint $table) {
            $table->foreignId('parent_action_plan_id')
                ->nullable()
                ->after('project_id')
                ->constrained('action_plans')
                ->nullOnDelete();
            $table->foreignId('source_contract_upload_id')
                ->nullable()
                ->after('parent_action_plan_id')
                ->constrained('project_contract_uploads')
                ->nullOnDelete();
            $table->text('expected_output')->nullable()->after('description');
            $table->decimal('planned_days', 6, 2)->nullable()->after('expected_output');
            $table->text('contractual_scope')->nullable()->after('planned_days');
            $table->string('contractual_quote_item')->nullable()->after('contractual_scope');
            $table->boolean('is_generated_from_contract')->default(false)->after('contractual_quote_item');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('action_plans', 'parent_action_plan_id')) {
            return;
        }

        Schema::table('action_plans', function (Blueprint $table) {
            $table->dropConstrainedForeignId('parent_action_plan_id');
            $table->dropConstrainedForeignId('source_contract_upload_id');
            $table->dropColumn([
                'expected_output',
                'planned_days',
                'contractual_scope',
                'contractual_quote_item',
                'is_generated_from_contract',
            ]);
        });
    }
};
