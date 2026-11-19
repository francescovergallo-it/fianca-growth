<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * L'istruttoria: il lavoro di una pratica, spacchettato.
 *
 * Oggi una pratica è una cosa sola, assegnata a una persona sola. Chi la
 * segue sa cosa deve fare, e nessun altro lo sa: se si blocca, il blocco è
 * visibile solo a chi lo subisce, e il carico di lavoro di uno studio è una
 * sensazione.
 *
 * Qui la pratica si rompe in **attività con un peso**. Il peso non è un
 * dettaglio contabile: è l'unica cosa che permette di dire «questa persona è
 * piena» invece di «questa persona ha otto pratiche» — e otto pratiche
 * possono essere due settimane o due mesi.
 *
 * Le tre colonne che sembrano opzionali e non lo sono
 * ---------------------------------------------------
 * - `blocked_reason`: dove il lavoro si è fermato. Senza, un'attività ferma e
 *   una lenta si somigliano, e il supervisore se ne accorge alla scadenza;
 * - `due_source`: se la scadenza è stata **calcolata** o **forzata a mano**.
 *   Ricalcolare una data che qualcuno ha scelto apposta è il modo per farsi
 *   ignorare le date;
 * - `verified_at`: la verifica è un atto separato dal «fatto». Chi esegue e
 *   chi controlla non possono essere la stessa firma.
 */
return new class extends Migration
{
    public function up(): void
    {
        /*
         * I modelli di attività: dati, non codice.
         *
         * Cosa va fatto per un bando cambia da bando a bando e lo sa chi lo
         * lavora, non chi scrive il programma. `grant_program_id` nullo = il
         * modello generico dello studio, usato quando il bando non ne ha uno:
         * senza, ogni bando nuovo partirebbe senza attività e la pratica
         * resterebbe un blocco unico.
         */
        Schema::create('work_item_templates', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 64)->index();
            $table->foreignId('grant_program_id')->nullable()
                ->constrained()->cascadeOnDelete();

            $table->string('title');
            $table->text('description')->nullable();
            $table->string('category', 32)->default('istruttoria');

            /*
             * Il peso, in punti.
             *
             * Punti e non ore: le ore si consuntivano e sono un'altra cosa
             * (`time_entries`). Qui serve una misura di quanto «occupa» un
             * lavoro quando lo si assegna, e dirla in ore la farebbe
             * confrontare con le ore vere, che non tornano mai.
             */
            $table->unsignedSmallInteger('weight')->default(1);

            /*
             * Quanti giorni PRIMA della data di riferimento scade.
             *
             * La cascata parte dalla scadenza vera - il protocollo, la
             * chiusura dello sportello - e va a ritroso: è l'unico verso in
             * cui le date di un'istruttoria hanno senso.
             */
            $table->unsignedSmallInteger('days_before_reference')->default(0);

            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['tenant_id', 'grant_program_id'], 'work_item_templates_tenant_program_index');
        });

        Schema::create('work_items', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 64)->index();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->foreignId('grant_application_id')->constrained()->cascadeOnDelete();
            $table->foreignId('work_item_template_id')->nullable()
                ->constrained()->nullOnDelete();

            $table->string('title');
            $table->text('description')->nullable();
            $table->string('category', 32)->default('istruttoria');
            $table->unsignedSmallInteger('weight')->default(1);

            $table->string('status', 16)->default('todo');
            $table->text('blocked_reason')->nullable();

            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('assigned_at')->nullable();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();

            $table->date('due_at')->nullable();

            // `derived` = calcolata dalla cascata, `manual` = scelta a mano.
            $table->string('due_source', 16)->default('derived');

            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();

            // La verifica del supervisore: chi esegue e chi controlla sono due.
            $table->timestamp('verified_at')->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('verification_note')->nullable();

            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->text('notes')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // Le tre query vere: il lavoro di una pratica, quello di una
            // persona, e quello che scade.
            $table->index(['grant_application_id', 'status'], 'work_items_application_status_index');
            $table->index(['assigned_to', 'status'], 'work_items_assignee_status_index');
            $table->index(['status', 'due_at'], 'work_items_status_due_index');
        });

        /*
         * I passaggi di consegna.
         *
         * Una tabella e non una colonna: il brief chiede di poter dividere una
         * pratica fra più operatori «con passaggi di consegna», e un passaggio
         * di consegna senza storico è solo un cambio di nome. Qui resta chi
         * aveva cosa, da quando a quando, e perché è passato.
         */
        Schema::create('work_item_handovers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('work_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('from_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('to_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('performed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reason')->nullable();
            $table->timestamps();

            $table->index('work_item_id', 'work_item_handovers_item_index');
        });

        Schema::table('users', function (Blueprint $table): void {
            /*
             * Quanto lavoro regge una persona in una settimana, in punti.
             *
             * Nullable: senza un valore il carico si mostra come numero
             * assoluto e non come percentuale. Inventare una capacità
             * predefinita produrrebbe percentuali precise e sbagliate - e una
             * percentuale sbagliata sul carico di una persona non è un dettaglio
             * tecnico, è una conversazione difficile.
             */
            $table->unsignedSmallInteger('weekly_capacity')->nullable()->after('role');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('weekly_capacity');
        });

        Schema::dropIfExists('work_item_handovers');
        Schema::dropIfExists('work_items');
        Schema::dropIfExists('work_item_templates');
    }
};
