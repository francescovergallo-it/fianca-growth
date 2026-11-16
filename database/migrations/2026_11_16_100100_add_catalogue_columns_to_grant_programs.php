<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Il catalogo dei bandi: tutto ciò che serve per valutare l'ammissibilità e
 * per verificare le regole è un DATO qui dentro, non una costante nel codice.
 *
 * Le colonne preesistenti (name, funding_entity, description e i tre id Drive)
 * non vengono toccate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grant_programs', function (Blueprint $table): void {
            // Identità e riferimenti.
            $table->string('slug')->nullable()->after('name');
            $table->string('measure')->nullable()->after('funding_entity');
            $table->string('territory')->nullable()->after('measure');
            $table->string('official_url')->nullable()->after('description');

            // Regime e forma dell'agevolazione. `aid_forms` è una lista: un
            // bando può prevedere fondo perduto e finanziamento insieme.
            $table->string('aid_scheme', 30)->default('not_applicable')->after('official_url');
            $table->json('aid_forms')->nullable()->after('aid_scheme');

            // La cumulabilità è materia da leggere, non da calcolare: resta
            // testo libero che l'operatore consulta.
            $table->text('cumulation_notes')->nullable()->after('aid_forms');

            // Finestra dello sportello. `status` è impostabile a mano perché
            // gli sportelli chiudono anche per esaurimento fondi.
            $table->date('window_opens_at')->nullable()->after('cumulation_notes');
            $table->date('window_closes_at')->nullable()->after('window_opens_at');
            $table->string('status', 20)->default('open')->after('window_closes_at');

            // Destinatari: liste di valori su cui lavora il matcher.
            $table->json('eligible_company_sizes')->nullable()->after('status');
            $table->json('ateco_included')->nullable()->after('eligible_company_sizes');
            $table->json('ateco_excluded')->nullable()->after('ateco_included');
            $table->json('need_categories')->nullable()->after('ateco_excluded');

            // Tag trasversali (ESG, economia circolare, crisi d'impresa):
            // in questa fase solo dati, nessuna logica di calcolo.
            $table->json('tags')->nullable()->after('need_categories');

            $table->text('notes')->nullable()->after('tags');

            // Un bando inserito a mano non è un dato verificato finché
            // qualcuno non lo conferma.
            $table->string('validation_state', 20)->default('da_validare')->after('notes');
            $table->foreignId('validated_by')->nullable()->after('validation_state')
                ->constrained('users')->nullOnDelete();
            $table->timestamp('validated_at')->nullable()->after('validated_by');

            $table->foreignId('created_by')->nullable()->after('is_active')
                ->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->after('created_by')
                ->constrained('users')->nullOnDelete();

            $table->index('status');
            $table->index('aid_scheme');
        });

        // Slug per i bandi già presenti: serve agli URL leggibili e al
        // riconoscimento nei seeder. Calcolato in PHP e non in SQL perché la
        // normalizzazione deve essere la stessa che usa Str::slug a runtime.
        $this->backfillSlugs();

        Schema::table('grant_programs', function (Blueprint $table): void {
            $table->unique('slug');
        });
    }

    public function down(): void
    {
        Schema::table('grant_programs', function (Blueprint $table): void {
            $table->dropUnique(['slug']);
            $table->dropIndex(['status']);
            $table->dropIndex(['aid_scheme']);

            $table->dropConstrainedForeignId('validated_by');
            $table->dropConstrainedForeignId('created_by');
            $table->dropConstrainedForeignId('updated_by');

            $table->dropColumn([
                'slug',
                'measure',
                'territory',
                'official_url',
                'aid_scheme',
                'aid_forms',
                'cumulation_notes',
                'window_opens_at',
                'window_closes_at',
                'status',
                'eligible_company_sizes',
                'ateco_included',
                'ateco_excluded',
                'need_categories',
                'tags',
                'notes',
                'validation_state',
                'validated_at',
            ]);
        });
    }

    private function backfillSlugs(): void
    {
        $used = [];

        foreach (DB::table('grant_programs')->select('id', 'name')->orderBy('id')->get() as $program) {
            $base = Str::slug((string) $program->name) ?: 'bando';
            $slug = $base;
            $suffix = 2;

            while (in_array($slug, $used, true)) {
                $slug = $base.'-'.$suffix;
                $suffix++;
            }

            $used[] = $slug;

            DB::table('grant_programs')->where('id', $program->id)->update(['slug' => $slug]);
        }
    }
};
