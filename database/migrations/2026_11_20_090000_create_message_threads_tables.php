<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Il filo di conversazione con il cliente, attaccato alla pratica.
 *
 * Cosa manca oggi
 * ---------------
 * Il cliente scrive dall'Area Cliente, la richiesta diventa un avviso per lo
 * studio, e lì finisce: **non esiste una risposta dentro la piattaforma**.
 * L'operatore richiama o manda una email, e da quel momento la conversazione
 * vive in una casella personale. Tre mesi dopo, «ve l'avevo detto» non si può
 * né confermare né smentire, e chi prende in mano la pratica non trova
 * niente.
 *
 * Il filo e' SOLO verso il cliente
 * --------------------------------
 * Nessun messaggio interno qui dentro, e non per semplicita': un filo che
 * contiene sia messaggi al cliente sia note fra colleghi ha bisogno di un
 * flag per distinguerli, e quel flag un giorno viene impostato male. La nota
 * interna ha gia' il suo posto - `client_notes` per l'azienda, le attivita'
 * per il lavoro sulla pratica - e tenerla fuori toglie di mezzo un'intera
 * classe di fughe invece di difendersi da essa.
 *
 * Tutto quello che sta qui, il cliente lo vede. E' una regola che si verifica
 * guardando lo schema, non leggendo il codice che lo usa.
 *
 * Da dove arriva un messaggio
 * ---------------------------
 * `source` distingue cio' che e' stato scritto in piattaforma da cio' che e'
 * arrivato per email o e' stato trascritto da una telefonata. Serve al
 * giorno in cui l'ingresso delle email verra' collegato: un messaggio
 * indistinguibile dall'originale farebbe sembrare che il cliente abbia
 * scritto in piattaforma cose che ha detto al telefono.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('message_threads', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 64)->index();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();

            /*
             * La pratica e' facoltativa.
             *
             * «Mi serve una informazione sul mandato» non riguarda una
             * pratica, e obbligare a scegliertene una farebbe attaccare il
             * filo alla prima della lista - cioe' nel posto sbagliato, dove
             * chi cerca non guarda.
             */
            $table->foreignId('grant_application_id')->nullable()
                ->constrained()->cascadeOnDelete();

            $table->string('subject');

            /*
             * Lo stato dice DI CHI E' LA PALLA.
             *
             * Non «aperto/chiuso»: con due soli stati, un filo in cui lo
             * studio ha risposto e aspetta il cliente e uno in cui il cliente
             * aspetta da una settimana si somigliano, e il secondo si perde.
             */
            $table->string('status', 24)->default('waiting_studio');

            // Chi segue il filo per lo studio. Nullo = nessuno l'ha preso.
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();

            $table->foreignId('opened_by')->nullable()->constrained('users')->nullOnDelete();

            // Chi ha aperto: il cliente o lo studio. Cambia il tono della
            // pagina e il conteggio delle richieste del cliente.
            $table->string('opened_side', 16)->default('client');

            $table->timestamp('last_message_at')->nullable();

            /*
             * Ultima lettura, per lato.
             *
             * Due colonne e non una tabella di letture: serve rispondere a
             * «ci sono messaggi nuovi per me», non a «chi ha letto cosa». Una
             * tabella di letture per utente sarebbe stata precisa e inutile.
             */
            $table->timestamp('client_read_at')->nullable();
            $table->timestamp('staff_read_at')->nullable();

            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();

            $table->index(['tenant_id', 'client_id', 'status']);
            $table->index(['grant_application_id', 'status']);
            $table->index('last_message_at');
        });

        Schema::create('thread_messages', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 64)->index();
            $table->foreignId('message_thread_id')->constrained()->cascadeOnDelete();

            // Chi ha scritto. Nullo per un messaggio arrivato da fuori (email)
            // di cui non si riconosce l'autore fra gli utenti.
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();

            // `client` o `studio`: da che parte del tavolo arriva. Si ricava
            // dall'autore quando c'e', ma per un messaggio senza autore no.
            $table->string('side', 16);

            $table->text('body');

            // `platform`, `email`, `phone`: vedi la nota in testa.
            $table->string('source', 24)->default('platform');

            // Riferimento esterno, per non importare due volte la stessa
            // email il giorno in cui l'ingresso verra' collegato.
            $table->string('external_id')->nullable();

            $table->timestamps();

            $table->index(['message_thread_id', 'id']);
            $table->unique(['tenant_id', 'external_id'], 'thread_messages_external_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('thread_messages');
        Schema::dropIfExists('message_threads');
    }
};
