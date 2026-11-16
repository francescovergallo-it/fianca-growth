<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Conversazioni con l'assistente «Chiedi a FIANCA Growth».
 *
 * **Una conversazione appartiene a una persona, non a un cliente.** È una
 * scelta: le domande che un operatore fa all'assistente sono il suo modo di
 * lavorare, spesso riguardano più aziende insieme («cosa è in ritardo?»), e
 * renderle visibili ai colleghi trasformerebbe uno strumento di lavoro in un
 * registro di cosa chiede chi. Non c'è nessuna rotta per leggere le
 * conversazioni di un altro utente, nemmeno per l'admin.
 *
 * `tools_used` conserva **quali strumenti sono stati chiamati e con quali
 * parametri**. Serve a una cosa sola, ed è la più importante di tutta la
 * fase: rendere la risposta verificabile. Una risposta dell'assistente senza
 * la traccia di come è stata ottenuta non si può controllare, e un numero che
 * non si può controllare non si usa per decidere.
 *
 * `ai_interaction_id` collega il messaggio alla riga di `ai_interactions`: il
 * feedback «utile / non utile» si scrive là, dove era già previsto, invece di
 * duplicare la colonna qui.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assistant_conversations', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->default('default');

            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();

            /*
             * Titolo, dalla prima domanda.
             *
             * Si salva invece di ricalcolarlo dal primo messaggio: la prima
             * domanda si può cancellare, e un elenco di conversazioni senza
             * titolo è inservibile.
             */
            $table->string('title');

            // Per ordinare l'elenco senza contare i messaggi.
            $table->timestamp('last_message_at')->nullable();

            $table->timestamps();

            $table->index(['user_id', 'last_message_at']);
        });

        Schema::create('assistant_messages', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->default('default');

            $table->foreignId('assistant_conversation_id')
                ->constrained('assistant_conversations')
                ->cascadeOnDelete();

            // user | assistant
            $table->string('role', 20);

            $table->text('content');

            /*
             * Gli strumenti chiamati, con i parametri e un riassunto del
             * risultato. NON il risultato intero: su una domanda ampia sono
             * centinaia di righe, e conservarle qui duplicherebbe dati che
             * stanno già nelle loro tabelle e che nel frattempo cambiano.
             * Quello che serve è sapere *cosa è stato letto e quando*.
             */
            $table->json('tools_used')->nullable();

            $table->foreignId('ai_interaction_id')->nullable()
                ->constrained('ai_interactions')->nullOnDelete();

            // Quando il modello non è riuscito a rispondere: il messaggio
            // resta, con il motivo. Una conversazione che perde i tentativi
            // falliti fa sembrare che la domanda non sia mai stata posta.
            $table->string('error')->nullable();

            $table->timestamps();

            $table->index(['assistant_conversation_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_messages');
        Schema::dropIfExists('assistant_conversations');
    }
};
