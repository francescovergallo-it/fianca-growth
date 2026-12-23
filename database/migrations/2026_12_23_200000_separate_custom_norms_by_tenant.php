<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Una norma aggiunta a mano resta allo studio che l'ha scritta.
 *
 * Prima finiva nell'elenco di tutti gli studi. `'*'` indica le norme comuni,
 * come in `app_settings`. Aggiunge anche a chi si applica la norma.
 */
return new class extends Migration
{
    /** La descrizione che la pagina scrive sulle norme aggiunte a mano. */
    private const MANUAL = 'Norma inserita manualmente da compliance operativa.';

    public function up(): void
    {
        Schema::table('normative_references', function (Blueprint $table): void {
            $table->string('tenant_id', 64)->default('*')->after('id');
            $table->string('applies_to')->nullable()->after('description');
        });

        foreach (DB::table('normative_references')->where('description', self::MANUAL)->pluck('id') as $id) {
            $tenants = DB::table('compliance_status')
                ->join('projects', 'projects.id', '=', 'compliance_status.project_id')
                ->where('compliance_status.normative_id', $id)
                ->distinct()->pluck('projects.tenant_id');

            // Usata da più studi: resta comune, non si toglie a nessuno.
            if ($tenants->count() === 1) {
                DB::table('normative_references')->where('id', $id)->update(['tenant_id' => $tenants->first()]);
            }
        }

        Schema::table('normative_references', function (Blueprint $table): void {
            $table->dropUnique(['code']);
            $table->unique(['tenant_id', 'code']);
        });
    }

    public function down(): void
    {
        $doppi = DB::table('normative_references')->groupBy('code')->havingRaw('COUNT(*) > 1')->pluck('code');

        if ($doppi->isNotEmpty()) {
            throw new RuntimeException(
                'Stesso codice in più studi: '.$doppi->implode(', ').'. Va deciso quale tenere. Nessuna modifica fatta.'
            );
        }

        Schema::table('normative_references', function (Blueprint $table): void {
            $table->dropUnique(['tenant_id', 'code']);
            $table->unique('code');
        });

        Schema::table('normative_references', function (Blueprint $table): void {
            $table->dropColumn(['tenant_id', 'applies_to']);
        });
    }
};
