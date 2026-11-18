<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La pratica: l'entità che mancava.
 *
 * Prima il bando era attaccato alla commessa 4A (`projects.grant_reference_id`)
 * e questo imponeva un bando per commessa. Ma un cliente può avere più
 * pratiche aperte insieme — MiniPIA, ZES, Nuova Sabatini — e tenerle su
 * commesse separate costringerebbe a duplicare l'anagrafica del progetto di
 * consulenza.
 *
 * `project_id` resta nullable: la pratica può esistere senza una commessa 4A,
 * e una commessa può non avere pratiche.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('grant_applications', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->default('default');

            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();
            $table->foreignId('grant_program_id')->constrained('grant_programs')->restrictOnDelete();

            // Collegamento alla commessa 4A, se c'è.
            $table->foreignId('project_id')->nullable()->constrained('projects')->nullOnDelete();

            // Riferimenti esterni. Il CUP e il numero di protocollo sono il
            // modo in cui l'ente identifica la pratica: senza questi, cercare
            // una comunicazione nella posta è impossibile.
            $table->string('code')->nullable();
            $table->string('cup', 50)->nullable();
            $table->string('cig', 50)->nullable();
            $table->string('protocol_number')->nullable();

            $table->foreignId('owner_user_id')->nullable()->constrained('users')->nullOnDelete();

            // Date del ciclo di vita.
            $table->date('requested_at')->nullable();
            $table->date('submitted_at')->nullable();
            $table->date('granted_at')->nullable();
            $table->date('investment_start_date')->nullable();
            $table->date('investment_end_date')->nullable();
            $table->date('interim_report_due_date')->nullable();
            $table->date('final_reporting_due_date')->nullable();

            // Importi. Sono cinque e non uno perché nel corso della pratica
            // divergono: si chiede X, viene ammesso Y, concesso Z, erogato W.
            // Tenerne uno solo rende impossibile spiegare al cliente perché
            // ha incassato meno di quanto si aspettava.
            $table->decimal('planned_investment_amount', 15, 2)->nullable();
            $table->decimal('admitted_investment_amount', 15, 2)->nullable();
            $table->decimal('requested_aid_amount', 15, 2)->nullable();
            $table->decimal('granted_aid_amount', 15, 2)->nullable();
            $table->decimal('disbursed_aid_amount', 15, 2)->nullable();

            $table->string('status', 40)->default('richiesta');

            // Note interne: MAI esposte al cliente. Nessuna API Resource
            // dell'Area Cliente include questa colonna.
            $table->text('internal_notes')->nullable();

            // Riga creata dalla migrazione dei dati: serve a riconoscerla in
            // caso di rollback, senza cancellare le pratiche inserite a mano.
            $table->unsignedBigInteger('migrated_from_project_id')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->softDeletes();
            $table->timestamps();

            $table->index(['client_id', 'status']);
            $table->index(['grant_program_id', 'status']);
            $table->index('tenant_id');
            $table->index('migrated_from_project_id');
        });

        /*
         * Storico dei passaggi di stato.
         *
         * Non è un log tecnico: è la risposta alla domanda «da quanto tempo
         * questa pratica è ferma e chi l'ha mossa l'ultima volta», che è ciò
         * che serve per accorgersi di una pratica dimenticata.
         */
        Schema::create('grant_application_status_history', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('grant_application_id')
                ->constrained('grant_applications')->cascadeOnDelete();

            $table->string('from_status', 40)->nullable();
            $table->string('to_status', 40);

            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('note')->nullable();
            $table->timestamp('changed_at');
            $table->timestamps();

            /*
             * Nome esplicito: quello generato da Laravel sarebbe
             * `grant_application_status_history_grant_application_id_changed_at_index`,
             * 70 caratteri. MySQL e MariaDB si fermano a 64 e rifiutano la
             * migrazione; SQLite non ha il limite, quindi l'errore si vedrebbe
             * solo al primo rilascio in produzione.
             */
            $table->index(['grant_application_id', 'changed_at'], 'gash_application_changed_index');
        });

        /*
         * Altri aiuti che insistono sugli stessi costi.
         *
         * Il sistema somma e avvisa; la valutazione finale resta
         * all'operatore. Il cumulo non è calcolabile in automatico senza
         * leggere i due provvedimenti.
         */
        Schema::create('grant_application_cumulations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('grant_application_id')
                ->constrained('grant_applications')->cascadeOnDelete();

            $table->string('description');
            $table->string('authority')->nullable();
            $table->string('aid_scheme', 30)->default('other');
            $table->decimal('amount', 15, 2)->nullable();
            $table->text('overlapping_costs_note')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('grant_application_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('grant_application_cumulations');
        Schema::dropIfExists('grant_application_status_history');
        Schema::dropIfExists('grant_applications');
    }
};
