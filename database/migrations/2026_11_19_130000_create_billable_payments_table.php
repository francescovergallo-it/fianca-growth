<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Gli incassi: attesi e ricevuti.
 *
 * Il pagamento lo conferma il **supervisore**, non chi lavora la pratica. È
 * una separazione dei compiti, non burocrazia: chi ha fatto il lavoro ha un
 * interesse a dichiararlo pagato — per sbloccare l'istruttoria, per chiudere
 * una riga che dà fastidio — e il modo più semplice per non mettere nessuno in
 * quella posizione è non dargli il bottone.
 *
 * Righe e non colonne
 * -------------------
 * Un compenso si incassa spesso in più volte: acconto e saldo, due rate, un
 * bonifico che arriva parziale. Con due colonne sulla voce da fatturare
 * (`pagato_il`, `importo_pagato`) il secondo incasso sovrascriverebbe il
 * primo, e la differenza la troverebbe il commercialista a fine anno.
 *
 * Atteso e ricevuto sono due date diverse
 * ---------------------------------------
 * `due_at` è la **scadenza di incasso** — quando ci si aspetta il denaro;
 * `received_at` è quando è arrivato davvero. Tenere una colonna sola vorrebbe
 * dire non poter rispondere a «cosa doveva entrare questo mese e non è
 * entrato», che è l'unica domanda per cui questa tabella esiste.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billable_payments', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 64)->index();
            $table->foreignId('billable_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();

            $table->decimal('amount', 12, 2);

            // Quando ci si aspetta l'incasso.
            $table->date('due_at')->nullable();

            // Quando è arrivato davvero. Nullo = atteso.
            $table->date('received_at')->nullable();

            $table->string('method', 24)->nullable();
            $table->string('reference')->nullable();
            $table->text('notes')->nullable();

            /*
             * Chi ha confermato, e quando.
             *
             * Resta scritto: un incasso registrato senza nome e' una riga che
             * nessuno si prende, e in sede di controllo interno non si risale
             * a chi ha deciso che quei soldi erano arrivati.
             */
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable();

            $table->timestamps();

            // Le due domande: «cosa deve entrare» e «cosa è entrato».
            $table->index(['client_id', 'received_at'], 'billable_payments_client_received_index');
            $table->index(['tenant_id', 'due_at'], 'billable_payments_tenant_due_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billable_payments');
    }
};
