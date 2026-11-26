<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Variazioni ammesse, richieste formali e tolleranze.
 *
 * Tre cose che hanno in comune una proprietà: **non si possono indovinare**.
 *
 * Il vincolo di spesa
 * -------------------
 * Alcuni bandi legano la spesa al bene dettagliato nel preventivo presentato
 * con la domanda (Nidi, TecnoNidi, Resto al Sud secondo la riunione): ogni
 * cambio di bene richiede una richiesta formale. Altri ammettono variazioni
 * dentro la stessa categoria (MiniPIA). La differenza decide se un acquisto
 * diverso dal previsto è una variazione da chiedere o un fatto normale — e
 * sbagliarla nel verso permissivo fa perdere la spesa in rendicontazione.
 *
 * Il default è il più **restrittivo** (`vincolo_dettaglio_preventivo`): se il
 * dato non è stato inserito, la piattaforma chiede una variazione che forse
 * non serviva, invece di tacere su una che serviva.
 *
 * Le tolleranze
 * -------------
 * «Entro 100 euro è irrilevante» è l'esempio della riunione, non una norma.
 * Le righe stanno in tabella con la possibilità di un override per bando, e
 * dove non ci sono ogni scostamento è rilevante: una soglia inventata farebbe
 * passare in silenzio differenze che nessuno ha accettato.
 *
 * Le richieste di variazione
 * --------------------------
 * **Prima dell'approvazione non modificano nulla.** Una richiesta che
 * cambiasse il piano in attesa di risposta darebbe un piano che non è né
 * quello presentato né quello approvato: in istruttoria non si saprebbe più
 * quale si sta rendicontando.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grant_programs', function (Blueprint $table): void {
            $table->string('spending_constraint', 40)
                ->default('vincolo_dettaglio_preventivo')
                ->after('partial_payment_reporting');

            // Il testo libero per i casi che non stanno nelle due categorie:
            // una regola di variazione descritta a parole vale piu' di una
            // costante che la approssima.
            $table->text('spending_constraint_note')->nullable()->after('spending_constraint');
        });

        Schema::create('tolerance_rules', function (Blueprint $table): void {
            $table->id();

            /*
             * Per categoria o per sottocategoria della tassonomia.
             *
             * La riga sulla sottocategoria vince su quella della categoria,
             * come per l'ammissibilità: serve il caso «in generale 100 euro,
             * ma sulle opere murarie no».
             */
            $table->foreignId('expense_taxonomy_category_id')
                ->nullable()
                ->constrained('expense_taxonomy_categories')
                ->cascadeOnDelete();

            $table->foreignId('expense_taxonomy_subcategory_id')
                ->nullable()
                ->constrained('expense_taxonomy_subcategories')
                ->cascadeOnDelete();

            /*
             * L'override per bando.
             *
             * Nullo = vale per tutti i bandi. Una riga con il bando vince su
             * quella senza: il bando è più specifico della regola generale
             * dello studio.
             */
            $table->foreignId('grant_program_id')
                ->nullable()
                ->constrained('grant_programs')
                ->cascadeOnDelete();

            // `importo_assoluto` | `percentuale` | `entrambi`
            $table->string('comparison', 20)->default('entrambi');

            $table->decimal('amount_threshold', 12, 2)->nullable();
            $table->decimal('percent_threshold', 6, 2)->nullable();

            /*
             * La severità dell'avviso oltre soglia.
             *
             * Non è un dettaglio estetico: un avviso informativo su uno
             * scostamento che il bando non ammette si scorre senza leggerlo.
             */
            $table->string('severity', 20)->default('warning');

            $table->text('note')->nullable();
            $table->boolean('is_active')->default(true);

            $table->string('validation_state', 20)->default('da_validare');
            $table->foreignId('validated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('validated_at')->nullable();

            $table->timestamps();

            $table->index(['grant_program_id', 'is_active'], 'tolerance_program_active_idx');
            $table->index('expense_taxonomy_subcategory_id', 'tolerance_subcategory_idx');
        });

        Schema::create('variation_requests', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->default('default');

            $table->foreignId('grant_application_id')
                ->constrained('grant_applications')
                ->cascadeOnDelete();

            // `cambio_bene` | `cambio_categoria` | `cambio_fornitore` |
            // `cronoprogramma` | `altro`
            $table->string('type', 30);

            $table->text('description');
            $table->text('reason')->nullable();

            /*
             * Da dove e verso dove.
             *
             * Nullable perché una variazione di cronoprogramma non sposta
             * importi, e pretenderli costringerebbe a scrivere zeri che
             * sembrerebbero dati.
             */
            $table->foreignId('from_investment_plan_item_id')
                ->nullable()
                ->constrained('investment_plan_items')
                ->nullOnDelete();

            $table->foreignId('to_grant_expense_category_id')
                ->nullable()
                ->constrained('grant_expense_categories')
                ->nullOnDelete();

            $table->foreignId('to_expense_taxonomy_subcategory_id')
                ->nullable()
                ->constrained('expense_taxonomy_subcategories')
                ->nullOnDelete();

            $table->decimal('amount', 15, 2)->nullable();

            // `bozza` → `in_valutazione_interna` → `inviata` → `approvata` | `respinta`
            $table->string('status', 30)->default('bozza');

            $table->date('submitted_at')->nullable();
            $table->date('answered_at')->nullable();
            $table->text('answer_note')->nullable();

            // La PEC inviata e la risposta: documenti dell'azienda, allegati.
            $table->foreignId('request_document_id')
                ->nullable()
                ->constrained('client_documents')
                ->nullOnDelete();

            $table->foreignId('answer_document_id')
                ->nullable()
                ->constrained('client_documents')
                ->nullOnDelete();

            /*
             * La versione di piano generata dall'approvazione.
             *
             * Si scrive solo quando la variazione è approvata: è la traccia
             * che lega la modifica del piano all'atto che l'ha autorizzata.
             * Senza, fra un anno nessuno sa perché il piano è cambiato.
             */
            $table->foreignId('resulting_plan_version_id')
                ->nullable()
                ->constrained('investment_plan_versions')
                ->nullOnDelete();

            /*
             * Chi l'ha proposta: lo studio o l'azienda.
             *
             * Le proposte che arrivano dal cliente («posso usare il risparmio
             * per…?») nascono dall'Area Cliente e diventano un avviso da
             * verificare: distinguere l'origine evita che una domanda del
             * cliente risulti una decisione dello studio.
             */
            $table->string('origin', 20)->default('studio');

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['grant_application_id', 'status']);
            $table->index(['tenant_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('variation_requests');
        Schema::dropIfExists('tolerance_rules');

        Schema::table('grant_programs', function (Blueprint $table): void {
            $table->dropColumn(['spending_constraint', 'spending_constraint_note']);
        });
    }
};
