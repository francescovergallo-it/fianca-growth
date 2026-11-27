<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Titoli abilitativi e certificazioni: la rendicontazione tecnica.
 *
 * Non sono tutti richiesti per ogni progetto
 * ------------------------------------------
 * SCIA, permesso di costruire, agibilità, certificato di prevenzione incendi:
 * dipendono dall'intervento. Un catalogo che li aprisse tutti su ogni pratica
 * produrrebbe una checklist piena di voci «non necessario», e una checklist
 * così si chiude senza leggerla.
 *
 * I requisiti nascono in due modi, e nessuno dei due decide
 * ---------------------------------------------------------
 * 1. **dichiarati in domanda**: alla creazione della pratica si indica quali
 *    titoli l'investimento prevede;
 * 2. **suggeriti dalla tassonomia**: una tettoia o delle vetrate divisorie
 *    *possono* richiedere una SCIA, e la sottocategoria lo dice.
 *
 * I suggerimenti diventano requisiti **solo se il personale li conferma**: per
 * l'edilizia libera non si apre niente, e un requisito aperto da sé
 * produrrebbe pratiche edilizie su interventi che non le richiedono.
 *
 * Lo stato «presentato/protocollato»
 * ----------------------------------
 * Esiste per i titoli lunghi — l'agibilità, il caso di Ostuni citato nella
 * riunione: permette di caricare la protocollazione e **proseguire con gli
 * altri documenti in attesa**. Senza quello stato intermedio il dossier
 * resterebbe fermo su un titolo che dipende da un ufficio esterno, e il lavoro
 * che si può fare non si farebbe.
 *
 * L'avvio in deroga NON è automatizzato
 * -------------------------------------
 * La riunione non ha definito una regola comune sull'avvio dell'attività senza
 * agibilità. Qui c'è solo un campo che registra la decisione presa, con chi
 * l'ha presa e quando. Nessuna logica: una regola inventata su una materia che
 * va valutata caso per caso autorizzerebbe un avvio che nessuno ha autorizzato.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('technical_requirement_types', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name');
            $table->text('description')->nullable();

            /*
             * Il testo in linguaggio semplice per l'Area Cliente.
             *
             * «SCIA» non vuol dire niente a chi non fa questo lavoro, e un
             * elenco di sigle in Area Cliente si traduce in una telefonata
             * per ogni riga.
             */
            $table->text('client_explanation')->nullable();

            /*
             * Quanto ci vuole, in genere, a ottenerlo.
             *
             * Nullable: e' un'informazione utile per pianificare, non una
             * promessa. Un numero inventato farebbe programmare un
             * investimento su un tempo che non e' quello.
             */
            $table->unsignedSmallInteger('typical_days')->nullable();

            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('grant_application_technical_requirements', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->default('default');

            $table->foreignId('grant_application_id')
                ->constrained('grant_applications', 'id', 'app_tech_req_app_fk')
                ->cascadeOnDelete();

            $table->foreignId('technical_requirement_type_id')
                ->constrained('technical_requirement_types', 'id', 'app_tech_req_type_fk')
                ->cascadeOnDelete();

            /*
             * `suggerito` → `non_avviato` → `in_preparazione` →
             * `presentato` → `ottenuto` | `non_necessario`
             *
             * `suggerito` è lo stato di chi nasce dalla tassonomia e aspetta
             * una conferma: tenerlo distinto da `non_avviato` è il modo di
             * non trasformare un suggerimento in un obbligo.
             */
            $table->string('status', 30)->default('suggerito');

            /*
             * Da dove viene: `domanda` | `tassonomia` | `manuale`.
             *
             * Serve a sapere se qualcuno l'ha deciso o se l'ha proposto il
             * sistema: un requisito suggerito e mai confermato non e' un
             * requisito, e l'origine lo ricorda.
             */
            $table->string('origin', 20)->default('manuale');

            $table->date('expected_date')->nullable();
            $table->date('actual_date')->nullable();

            /*
             * Il protocollo di presentazione.
             *
             * E' il documento che permette di proseguire in attesa: senza di
             * esso «presentato» sarebbe un'affermazione senza prova.
             */
            $table->string('protocol_reference')->nullable();
            $table->foreignId('protocol_document_id')->nullable()
                ->constrained('client_documents', 'id', 'app_tech_req_protocol_fk')->nullOnDelete();

            $table->foreignId('obtained_document_id')->nullable()
                ->constrained('client_documents', 'id', 'app_tech_req_obtained_fk')->nullOnDelete();

            // Obbligatoria quando lo stato e' `non_necessario`: «non serve»
            // senza motivo, fra un anno, non si distingue da una
            // dimenticanza.
            $table->text('not_needed_reason')->nullable();

            /*
             * La decisione sull'avvio in attesa del titolo.
             *
             * `attendere` | `procedere_in_deroga` | `da_decidere`
             *
             * Nessuna logica dietro: la riunione non ha definito una regola
             * comune, e inventarla autorizzerebbe un avvio che nessuno ha
             * autorizzato. Qui si registra chi ha deciso e quando.
             */
            $table->string('start_decision', 24)->default('da_decidere');
            $table->text('start_decision_note')->nullable();
            $table->foreignId('start_decided_by')->nullable()
                ->constrained('users', 'id', 'app_tech_req_decided_by_fk')->nullOnDelete();
            $table->timestamp('start_decided_at')->nullable();

            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['grant_application_id', 'status'], 'app_tech_req_status_idx');
            $table->unique(
                ['grant_application_id', 'technical_requirement_type_id'],
                'app_tech_req_unique'
            );
        });

        /*
         * Le voci di piano a cui il titolo si riferisce.
         *
         * Molti a molti: una SCIA puo' coprire piu' voci (le vetrate e la
         * tettoia), e una voce puo' richiedere piu' titoli. Appiattirlo su una
         * colonna costringerebbe a duplicare il requisito per ogni voce, e il
         * conteggio dei titoli da ottenere direbbe il doppio del vero.
         */
        Schema::create('technical_requirement_items', function (Blueprint $table): void {
            $table->id();

            /*
             * Il nome della chiave esterna accorciato a mano.
             *
             * Con il nome generato da Laravel
             * (technical_requirement_items_grant_application_technical_...)
             * si supera il limite di 64 caratteri di MariaDB, e la migrazione
             * passerebbe su SQLite per fermarsi in produzione.
             */
            $table->unsignedBigInteger('grant_application_technical_requirement_id');

            $table->foreign('grant_application_technical_requirement_id', 'tech_req_item_req_fk')
                ->references('id')
                ->on('grant_application_technical_requirements')
                ->cascadeOnDelete();

            $table->foreignId('investment_plan_item_id')
                ->constrained('investment_plan_items')
                ->cascadeOnDelete();

            $table->timestamps();

            $table->unique(
                ['grant_application_technical_requirement_id', 'investment_plan_item_id'],
                'tech_req_item_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('technical_requirement_items');
        Schema::dropIfExists('grant_application_technical_requirements');
        Schema::dropIfExists('technical_requirement_types');
    }
};
