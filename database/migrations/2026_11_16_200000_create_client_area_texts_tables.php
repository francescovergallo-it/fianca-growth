<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Testi dell'Area Cliente, gestiti dall'amministratore.
 *
 * Una tabella sola per tre cose che sembrano diverse e hanno la stessa forma:
 * la guida «Come funziona», l'informativa privacy e il testo del consenso al
 * trattamento tramite AI. Tutte e tre sono testo scritto da una persona,
 * pubblicato o no, e in due casi su tre va registrato chi le ha accettate.
 *
 * `version` + `published_at` non sono un lusso. **L'informativa va provata**:
 * fra due anni la domanda non sarà «il cliente ha accettato», sarà «cosa
 * aveva accettato». Senza la versione, la riga dell'accettazione punta a un
 * testo che nel frattempo è stato riscritto, e non prova niente.
 *
 * Per questo una versione pubblicata **non si modifica**: si pubblica una
 * versione nuova. Il vincolo lo garantisce il service, perché un vincolo di
 * database su «modificabile solo se non pubblicata» richiederebbe un trigger.
 *
 * `requires_acceptance` distingue i due regimi:
 *
 * - l'**informativa** è una presa d'atto, e può bloccare l'accesso: non è un
 *   consenso, è un'informazione che il titolare deve dare;
 * - il **consenso AI** non può bloccare niente. Un consenso necessario per
 *   usare il servizio non è liberamente prestato, e quindi non è un consenso
 *   valido. Resta una scelta, revocabile, e chi dice no usa l'area
 *   esattamente come prima.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_area_texts', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->default('default');

            // guida | privacy | consenso_ai
            $table->string('kind', 30);

            /*
             * Identificatore stabile fra le versioni.
             *
             * «informativa-privacy» resta lo stesso dalla v1 alla v3: è la
             * colonna che permette di dire «la versione corrente di QUESTO
             * testo», e senza di essa due versioni dello stesso documento
             * sarebbero due documenti diversi.
             */
            $table->string('slug', 120);

            $table->string('version', 20)->default('1');

            $table->string('title');
            $table->text('body');

            $table->boolean('requires_acceptance')->default(false);

            // NULL = bozza: non la vede nessun cliente.
            $table->timestamp('published_at')->nullable();

            $table->unsignedInteger('sort_order')->default(0);

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();

            // Una versione per slug.
            $table->unique(['kind', 'slug', 'version']);
            $table->index(['kind', 'published_at']);
        });

        Schema::create('client_area_text_acceptances', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->default('default');

            $table->foreignId('client_area_text_id')->constrained('client_area_texts')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();

            // accepted | declined. Il rifiuto si registra: è un fatto, e
            // serve a sapere che la domanda è già stata posta.
            $table->string('decision', 20);

            $table->timestamp('decided_at');

            $table->timestamps();

            /*
             * Una decisione per testo e per persona.
             *
             * Cambiare idea sul consenso AI è possibile e deve restare
             * possibile: la riga si aggiorna. Una cronologia di ogni
             * ripensamento sarebbe un registro di comportamento di una
             * persona fisica, che non ci serve.
             */
            $table->unique(['client_area_text_id', 'user_id']);
            $table->index(['client_id', 'decision']);
        });

        /*
         * Quello che NON c'è, di proposito: indirizzo IP e user agent.
         *
         * Il committente ha chiesto di registrare data, versione
         * dell'informativa e utente, e sono registrati. IP e user agent sono
         * dati personali ulteriori, raccolti su iniziativa di chi scrive il
         * codice invece che su decisione del titolare: se il DPO li vuole
         * come prova dell'accettazione, sono due colonne e una migrazione.
         * Il contrario — raccoglierli e poi doverli giustificare — non si
         * disfa.
         */
    }

    public function down(): void
    {
        Schema::dropIfExists('client_area_text_acceptances');
        Schema::dropIfExists('client_area_texts');
    }
};
