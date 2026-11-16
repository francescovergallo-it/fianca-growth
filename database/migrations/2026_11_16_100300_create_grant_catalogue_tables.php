<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Le quattro tabelle che rendono il bando un dato invece che del codice:
 * capitoli di spesa, intensità di aiuto, regole verificabili e documenti
 * richiesti.
 */
return new class extends Migration
{
    public function up(): void
    {
        /*
         * Capitoli di spesa del bando.
         *
         * `threshold_group` è la colonna che fa funzionare le regole di quota
         * minima su più capitoli insieme: è così che «innovazione + marketing
         * ≥ 10% del totale» diventa un dato e non un `if` nel codice.
         */
        Schema::create('grant_expense_categories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('grant_program_id')->constrained('grant_programs')->cascadeOnDelete();
            $table->string('code', 50);
            $table->string('name');
            $table->text('description')->nullable();

            // Quote percentuali sul totale dell'investimento ammesso.
            $table->decimal('min_share_percent', 6, 3)->nullable();
            $table->decimal('max_share_percent', 6, 3)->nullable();

            // Massimale assoluto sul capitolo.
            $table->decimal('max_amount', 15, 2)->nullable();

            $table->boolean('counts_toward_threshold')->default(false);
            $table->string('threshold_group')->nullable();

            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);

            $table->string('validation_state', 20)->default('da_validare');
            $table->foreignId('validated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('validated_at')->nullable();

            $table->timestamps();

            $table->unique(['grant_program_id', 'code']);
            $table->index(['grant_program_id', 'threshold_group']);
        });

        /*
         * Intensità di aiuto: quanto copre il bando.
         *
         * Tabella separata e non colonne sul bando perché l'intensità varia
         * per dimensione d'impresa E per capitolo di spesa. Le due colonne
         * nullable significano "vale per tutte/tutti".
         */
        Schema::create('grant_aid_intensities', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('grant_program_id')->constrained('grant_programs')->cascadeOnDelete();
            $table->foreignId('grant_expense_category_id')->nullable()
                ->constrained('grant_expense_categories')->cascadeOnDelete();

            // NULL = l'intensità vale per qualunque dimensione d'impresa.
            $table->string('company_size', 20)->nullable();

            $table->decimal('percentage', 6, 3)->nullable();
            $table->decimal('max_amount', 15, 2)->nullable();
            $table->text('notes')->nullable();

            $table->string('validation_state', 20)->default('da_validare');
            $table->foreignId('validated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('validated_at')->nullable();

            $table->timestamps();

            $table->index(['grant_program_id', 'company_size']);
        });

        /*
         * Regole parametriche verificabili.
         *
         * `params` contiene i numeri (percent, amount, months, days, event),
         * `scope` dice su cosa si applica. Il codice sa verificare un tipo di
         * regola; quale regola valga per un bando è questa riga.
         */
        Schema::create('grant_rules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('grant_program_id')->constrained('grant_programs')->cascadeOnDelete();
            $table->string('type', 30);

            // Es. {"category_codes": ["INN","MKT"]} oppure
            // {"threshold_group": "innovazione_marketing"}.
            $table->json('scope')->nullable();

            // Es. {"percent": 10} oppure {"months": 18, "event": "granted_at"}.
            $table->json('params')->nullable();

            // Il testo che operatore e cliente leggono quando la regola non è
            // rispettata. Sta nel dato perché ogni bando la racconta a modo suo.
            $table->text('message');

            $table->string('severity', 20)->default('warning');
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);

            $table->string('validation_state', 20)->default('da_validare');
            $table->foreignId('validated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('validated_at')->nullable();

            $table->timestamps();

            $table->index(['grant_program_id', 'is_active']);
            $table->index('type');
        });

        /*
         * Documenti richiesti dal bando, per fase.
         *
         * `scope` distingue i documenti dell'azienda (riusabili dall'archivio:
         * visura, bilancio) da quelli della singola pratica. È la colonna che
         * permette a un cliente con cinque bandi di caricare la visura una
         * volta sola.
         */
        Schema::create('grant_document_requirements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('grant_program_id')->constrained('grant_programs')->cascadeOnDelete();
            $table->foreignId('document_type_id')->constrained('document_types')->cascadeOnDelete();

            $table->string('phase', 30);
            $table->boolean('is_mandatory')->default(true);
            $table->string('scope', 20)->default('specific');

            // Istruzioni in linguaggio semplice, mostrate nell'Area Cliente.
            // Il cliente non deve dedurre cosa serve dal nome del documento.
            $table->text('client_instructions')->nullable();

            // Modello scaricabile, se il bando ne fornisce uno.
            $table->string('template_path')->nullable();
            $table->string('template_url')->nullable();

            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(
                ['grant_program_id', 'document_type_id', 'phase'],
                'grant_doc_req_program_type_phase_unique'
            );
            $table->index(['grant_program_id', 'phase']);
        });
    }

    public function down(): void
    {
        // Ordine inverso: i vincoli di chiave esterna lo richiedono.
        Schema::dropIfExists('grant_document_requirements');
        Schema::dropIfExists('grant_rules');
        Schema::dropIfExists('grant_aid_intensities');
        Schema::dropIfExists('grant_expense_categories');
    }
};
