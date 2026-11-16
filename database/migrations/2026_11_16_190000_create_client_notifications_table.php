<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Notifiche per gli utenti cliente.
 *
 * Tabella propria e non la `notifications` di Laravel, per una ragione
 * precisa: quella tabella conserva un blob JSON serializzato, e un blob
 * serializzato da un modello è esattamente il modo in cui un campo interno
 * finisce sotto gli occhi del cliente. Qui le colonne sono esplicite e il
 * testo è **già scritto per il cliente** quando viene salvato: non c'è un
 * momento successivo in cui qualcuno possa sbagliare a renderizzarlo.
 *
 * `client_id` c'è anche se è deducibile da `user_id`: tutte le query
 * dell'Area Cliente filtrano su `client_id`, e averlo qui permette di usare
 * lo stesso indice e lo stesso vincolo di tutte le altre.
 *
 * **Una riga per destinatario**, non una riga per evento con molti lettori:
 * `read_at` è un fatto di quella persona. Due utenti della stessa azienda che
 * condividono una riga non possono averla letta uno sì e uno no.
 *
 * `dedupe_key` fa quello che fa negli avvisi: il comando schedulato gira ogni
 * giorno, e senza la chiave la campanella mostrerebbe trenta volte «manca la
 * visura» dopo un mese.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_notifications', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->default('default');

            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();

            // Origine, quando c'è: serve a chiudere la notifica insieme
            // all'avviso che l'ha generata.
            $table->foreignId('alert_id')->nullable()
                ->constrained('alerts')->nullOnDelete();
            $table->foreignId('grant_application_id')->nullable()
                ->constrained('grant_applications')->cascadeOnDelete();

            $table->string('type', 50);

            // Testo già pensato per il cliente. Non si genera a video da un
            // modello: si scrive qui, una volta.
            $table->string('title');
            $table->text('body');

            /*
             * Dove porta la notifica.
             *
             * Si salva il NOME della rotta e il parametro, non un URL
             * assoluto: un URL salvato oggi sopravvive a un cambio di dominio
             * solo per caso, e un URL assoluto in una tabella è anche un
             * posto dove qualcuno può scrivere un link esterno.
             */
            $table->string('action_route')->nullable();
            $table->unsignedBigInteger('action_parameter')->nullable();

            $table->timestamp('read_at')->nullable();

            // Già inclusa in un riepilogo email: senza, il digest del giorno
            // dopo ripeterebbe tutto.
            $table->timestamp('digested_at')->nullable();

            $table->string('dedupe_key');

            $table->timestamps();

            // Una sola notifica per chiave e destinatario.
            $table->unique(['dedupe_key', 'user_id']);

            $table->index(['user_id', 'read_at']);
            $table->index(['client_id', 'read_at']);
            $table->index(['user_id', 'digested_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_notifications');
    }
};
