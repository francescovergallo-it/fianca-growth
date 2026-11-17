<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Il collegamento fra una chat Telegram e un utente.
 *
 * Tutto l'isolamento della piattaforma poggia su `$user`: gli strumenti
 * dell'assistente filtrano su `visibleClientIds()`. Sul web `$user` arriva
 * dalla sessione, protetta da password e secondo fattore. **Su Telegram non
 * c'è sessione**: c'è un `chat_id`, cioè un numero legato a una SIM, con i
 * messaggi in chiaro sui server di un terzo.
 *
 * Questa tabella è il ponte, e il modo in cui si costruisce è la differenza
 * fra un canale utile e una porta di servizio:
 *
 * - il collegamento nasce da un **codice monouso** generato dentro FIANCA, da
 *   una sessione già autenticata. L'autorizzazione al canale *deriva* da un
 *   accesso forte invece di sostituirlo. Mai «chi scrive al bot è chi dice di
 *   essere»;
 * - il codice è **hashato**, come i codici di recupero del secondo fattore: a
 *   database non serve poterlo rileggere, serve poterlo verificare;
 * - `chat_id` è **unico**: due utenti non possono condividere una chat, o la
 *   risposta uscirebbe dal perimetro di uno dei due;
 * - `confirmed_until` scade. Un telefono cambiato e non revocato resterebbe
 *   altrimenti un accesso aperto a tempo indeterminato.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_links', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->default('default');

            /*
             * Un utente, un canale.
             *
             * Più chat per lo stesso utente moltiplicherebbero i punti da
             * revocare quando serve chiudere in fretta.
             */
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();

            /*
             * L'id della chat, come stringa.
             *
             * Telegram usa interi a 64 bit e per i canali anche negativi:
             * stringa per non dipendere dalla dimensione dell'intero del
             * database e non perdere cifre su una conversione.
             */
            $table->string('chat_id', 64)->nullable()->unique();

            // Nome su Telegram, solo per far riconoscere il canale nel
            // pannello: «@francesco» dice quale telefono revocare.
            $table->string('chat_username')->nullable();

            // Il codice monouso, hashato, con la sua scadenza.
            $table->string('code_hash')->nullable();
            $table->timestamp('code_expires_at')->nullable();
            $table->unsignedSmallInteger('code_attempts')->default(0);

            $table->timestamp('linked_at')->nullable();

            // Oltre questa data il canale non risponde più e serve un nuovo
            // codice generato da dentro FIANCA.
            $table->timestamp('confirmed_until')->nullable();

            $table->timestamp('last_message_at')->nullable();
            $table->unsignedInteger('messages_count')->default(0);

            /*
             * La conversazione dell'assistente associata alla chat.
             *
             * Serve a far funzionare «e su quella pratica?»: senza una
             * conversazione che continua, ogni messaggio sarebbe isolato e i
             * riferimenti al messaggio precedente non significherebbero
             * niente.
             */
            $table->foreignId('assistant_conversation_id')
                ->nullable()
                ->constrained('assistant_conversations')
                ->nullOnDelete();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_links');
    }
};
