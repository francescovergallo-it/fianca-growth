<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bisogni dell'azienda, opportunità e partner tecnologici.
 *
 * Il flusso delle opportunità ha un passaggio di approvazione umana
 * obbligatorio:
 *
 *   proposta_sistema → approvata_staff | scartata → inviata_cliente
 *                    → accettata | rifiutata
 *
 * Il cliente vede solo da `inviata_cliente` in poi. **Nessun invio
 * automatico**: un bando proposto male al cliente costa credibilità, e il
 * matcher lavora su punteggi, non su certezze.
 */
return new class extends Migration
{
    public function up(): void
    {
        /*
         * Bisogni dell'azienda.
         *
         * `origin` + riferimento polimorfico: un bisogno che viene da un gap
         * dell'Ascolto deve poter risalire alla domanda che l'ha fatto
         * emergere, altrimenti in sede di incontro con il cliente non si sa
         * più perché era stato scritto.
         *
         * L'import da Ascolto, Interventi e Censimento è un'azione ESPLICITA,
         * non automatica: un bisogno comparso da sé nessuno lo riconosce come
         * proprio.
         */
        Schema::create('client_needs', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->default('default');
            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();

            $table->string('category', 60);
            $table->string('title');
            $table->text('description')->nullable();

            $table->string('origin', 30)->default('manual');

            // Riferimento all'origine: survey_response, intervention,
            // tech_census. Polimorfico perché le tre tabelle non hanno nulla
            // in comune oltre al fatto di aver fatto emergere un bisogno.
            $table->string('origin_type')->nullable();
            $table->unsignedBigInteger('origin_id')->nullable();

            $table->string('priority', 20)->default('media');
            $table->string('status', 20)->default('aperto');

            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['client_id', 'status']);
            $table->index(['client_id', 'category']);
            // Riconosce un bisogno già importato: l'import si può rieseguire
            // senza creare doppioni.
            $table->unique(['client_id', 'origin_type', 'origin_id'], 'client_needs_origin_unique');
        });

        /*
         * Opportunità: l'abbinamento fra un'azienda e un bando.
         */
        Schema::create('grant_opportunities', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->default('default');

            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();
            $table->foreignId('grant_program_id')->constrained('grant_programs')->cascadeOnDelete();

            // Punteggio e MOTIVAZIONE LEGGIBILE. Il punteggio da solo non
            // convince nessuno: all'operatore serve sapere perché, per poterlo
            // spiegare al cliente.
            $table->decimal('score', 6, 2)->default(0);
            $table->json('reasons')->nullable();

            $table->string('status', 30)->default('proposta_sistema');

            // Chi ha approvato, chi ha inviato, cosa ha risposto il cliente.
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('client_decision_at')->nullable();
            $table->text('client_decision_note')->nullable();

            $table->text('discard_reason')->nullable();

            // Il messaggio che il cliente legge: scritto dall'operatore, non
            // generato. Il punteggio del matcher non è un testo da mostrare.
            $table->text('client_message')->nullable();

            // Pratica nata dall'accettazione.
            $table->foreignId('grant_application_id')->nullable()
                ->constrained('grant_applications')->nullOnDelete();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['client_id', 'status']);
            $table->index(['grant_program_id', 'status']);
            // Una sola opportunità per coppia azienda/bando: riproporre lo
            // stesso bando due volte allo stesso cliente è un errore che si
            // nota solo quando lo nota il cliente.
            $table->unique(['client_id', 'grant_program_id'], 'grant_opportunities_client_program_unique');
        });

        /*
         * Bisogni che hanno motivato un'opportunità.
         */
        Schema::create('grant_opportunity_needs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('grant_opportunity_id')
                ->constrained('grant_opportunities')->cascadeOnDelete();
            $table->foreignId('client_need_id')->constrained('client_needs')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['grant_opportunity_id', 'client_need_id'], 'grant_opportunity_needs_unique');
        });

        /*
         * Partner tecnologici: soluzioni o fornitori proponibili per un
         * bisogno (es. recupero degli scarti produttivi).
         *
         * SOLO DATI in questa fase, nessuna logica: serve in futuro al dossier
         * TecnoNidi e ai temi ESG / economia circolare.
         */
        Schema::create('technology_partners', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->default('default');

            $table->string('name');
            $table->string('website')->nullable();
            $table->text('description')->nullable();

            // Categorie di bisogno servite e tag trasversali: le stesse
            // chiavi usate sui bandi, così il confronto è possibile.
            $table->json('need_categories')->nullable();
            $table->json('tags')->nullable();

            $table->string('contact_name')->nullable();
            $table->string('contact_email')->nullable();
            $table->text('notes')->nullable();

            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('is_active');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('technology_partners');
        Schema::dropIfExists('grant_opportunity_needs');
        Schema::dropIfExists('grant_opportunities');
        Schema::dropIfExists('client_needs');
    }
};
