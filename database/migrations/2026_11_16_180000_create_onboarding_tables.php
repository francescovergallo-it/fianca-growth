<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Onboarding di un nuovo cliente.
 *
 * Flusso: richiesta → appuntamento → analisi iniziale (documenti base) →
 * scheda azienda → valutazione → opportunità → pratica.
 *
 * Ogni passaggio ha uno stato visibile allo staff E al cliente, con due testi
 * distinti: «analisi_iniziale» non dice niente a un imprenditore, e un cliente
 * che non sa in che punto si trova telefona allo studio.
 *
 * L'appuntamento ha DUE date: `appointment_proposed_at`, che propone il
 * cliente, e `appointment_at`, che conferma lo studio. Con un solo campo, una
 * proposta del cliente sembrerebbe un appuntamento preso.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_onboardings', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->default('default');
            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();

            $table->string('status', 40)->default('richiesta');

            $table->date('requested_at')->nullable();

            // Proposta dal cliente dall'Area Cliente.
            $table->timestamp('appointment_proposed_at')->nullable();
            $table->text('appointment_proposal_note')->nullable();

            // Confermata dallo studio: è questa la data vera.
            $table->timestamp('appointment_at')->nullable();
            $table->foreignId('appointment_confirmed_by')->nullable()
                ->constrained('users')->nullOnDelete();

            // Predisposizione per Google Calendar: l'integrazione Workspace
            // esiste già sulla piattaforma, ma la creazione dell'evento è una
            // decisione del committente [CHIEDERE]. La colonna c'è perché
            // attivarla non debba richiedere una migrazione.
            $table->string('google_calendar_event_id')->nullable();

            $table->foreignId('owner_user_id')->nullable()->constrained('users')->nullOnDelete();

            // Note interne e note del cliente, separate: le prime non si
            // mostrano mai nell'Area Cliente.
            $table->text('notes')->nullable();
            $table->text('client_notes')->nullable();

            $table->timestamp('completed_at')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['client_id', 'status']);
            $table->index('status');
            // Un solo onboarding per azienda: due renderebbero ambiguo lo
            // stato mostrato al cliente.
            $table->unique('client_id');
        });

        /*
         * Checklist dei documenti base da raccogliere all'avvio.
         *
         * Separata da `grant_application_documents` perché l'onboarding
         * precede qualunque pratica: i documenti si chiedono prima di sapere
         * su quale bando si lavorerà.
         */
        Schema::create('client_onboarding_documents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('client_onboarding_id')
                ->constrained('client_onboardings')->cascadeOnDelete();
            $table->foreignId('document_type_id')->constrained('document_types')->cascadeOnDelete();

            $table->boolean('is_mandatory')->default(true);
            $table->string('status', 20)->default('missing');

            // Si collega al documento quando arriva in archivio.
            $table->foreignId('client_document_id')->nullable()
                ->constrained('client_documents')->nullOnDelete();

            // Istruzioni in linguaggio semplice, mostrate al cliente.
            $table->text('client_instructions')->nullable();

            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(
                ['client_onboarding_id', 'document_type_id'],
                'onboarding_documents_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_onboarding_documents');
        Schema::dropIfExists('client_onboardings');
    }
};
