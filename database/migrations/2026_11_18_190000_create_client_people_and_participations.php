<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Soggetti e partecipazioni.
 *
 * Due buchi del modello dati, e il primo era grave: i **documenti d'identità
 * di amministratore e soci** sono obbligatori nella checklist di profilazione
 * e non avevano dove stare. Finivano in archivio come documenti dell'azienda,
 * senza sapere di chi fossero né quando scadessero — e un documento scaduto
 * ferma una domanda il giorno della presentazione.
 *
 * Il secondo è il presupposto del dimensionamento: senza la tabella delle
 * partecipazioni, le imprese associate e collegate non si possono nemmeno
 * registrare, quindi il calcolo aggregato non è rimandato, è impossibile.
 *
 * Quello che qui NON si fa
 * -----------------------
 * Non si classifica la partecipazione in autonoma / associata / collegata, e
 * non si somma niente. Le soglie sono marcate [DA VALIDARE] nel brief: la
 * consulente fornirà regole e foglio di calcolo. Si registra la percentuale e
 * la si mostra; la classificazione, quando arriva, legge questi dati senza
 * cambiarli.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_people', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 64)->index();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();

            $table->string('full_name');
            $table->string('fiscal_code', 16)->nullable();
            $table->date('birth_date')->nullable();
            $table->string('birth_place')->nullable();

            /*
             * Ruoli come colonne booleane e non come riga per ruolo.
             *
             * La stessa persona è spesso amministratore **e** socio: con una
             * riga per ruolo il suo documento d'identità andrebbe inserito due
             * volte, e basta aggiornarne uno per avere due scadenze diverse
             * sulla stessa persona.
             */
            $table->boolean('is_legal_representative')->default(false);
            $table->boolean('is_administrator')->default(false);
            $table->boolean('is_shareholder')->default(false);

            $table->string('role_title')->nullable();
            $table->date('appointed_at')->nullable();

            // Quota solo per i soci persona fisica: quelle delle società socie
            // stanno in client_participations.
            $table->decimal('ownership_percent', 7, 4)->nullable();

            /*
             * Documento d'identità: tipo, numero e SCADENZA.
             *
             * La scadenza è la colonna che giustifica tutta la tabella: è il
             * dato che genera l'avviso, e oggi non esisteva da nessuna parte.
             */
            $table->string('identity_document_type', 32)->nullable();
            $table->string('identity_document_number', 64)->nullable();
            $table->date('identity_document_expires_at')->nullable();
            $table->foreignId('identity_document_id')->nullable()
                ->constrained('client_documents')->nullOnDelete();

            $table->string('email')->nullable();
            $table->string('phone', 32)->nullable();
            $table->text('notes')->nullable();

            /*
             * Da dove viene il dato, e da quale documento.
             *
             * Principio generale del brief: ogni informazione estratta deve
             * sapere da quale documento viene. Senza, fra sei mesi nessuno sa
             * se quella quota è stata letta da una visura o detta al telefono.
             */
            $table->string('source', 24)->default('manuale');
            $table->foreignId('source_document_id')->nullable()
                ->constrained('client_documents')->nullOnDelete();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // Per l'avviso «documento in scadenza»: si interroga per data.
            $table->index('identity_document_expires_at', 'client_people_id_expiry_index');
        });

        Schema::create('client_participations', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 64)->index();

            // Chi partecipa.
            $table->foreignId('owner_client_id')->constrained('clients')->cascadeOnDelete();

            /*
             * La partecipata: collegata a un'anagrafica **quando esiste**.
             *
             * Nullable di proposito. La nota integrativa dà nome e quota; per
             * avere i dati che servono al dimensionamento aggregato bisogna
             * anagrafare quella società e leggerne la visura, e non succede
             * nello stesso momento. Una riga non collegata documenta il
             * legame; che non basti al calcolo lo dice l'interfaccia.
             */
            $table->foreignId('participated_client_id')->nullable()
                ->constrained('clients')->nullOnDelete();

            // Sempre valorizzato, anche quando c'è il collegamento: è il nome
            // come risulta dal documento, e può non coincidere.
            $table->string('participated_name');
            $table->string('participated_vat_number', 32)->nullable();

            $table->decimal('ownership_percent', 7, 4);

            /*
             * Classificazione UE: NON calcolata.
             *
             * Nullable e scritta da una persona. Le soglie (<25% autonoma,
             * 25-50% associata, >50% collegata) sono marcate [DA VALIDARE] e
             * il controllo non dipende solo dalla percentuale: esistono
             * controllo di fatto, patti parasociali, diritti di voto diversi
             * dalle quote. Una classificazione automatica su un solo numero
             * sarebbe una risposta inventata a una domanda normativa.
             */
            $table->string('relation_type', 16)->nullable();
            $table->boolean('has_control')->nullable();

            $table->string('source', 24)->default('manuale');
            $table->foreignId('source_document_id')->nullable()
                ->constrained('client_documents')->nullOnDelete();
            $table->text('notes')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            /*
             * Nome breve ed esplicito: il nome generato da Laravel sarebbe
             * `client_participations_owner_client_id_participated_client_id_unique`,
             * cioè 76 caratteri, e MariaDB si ferma a 64.
             */
            $table->unique(
                ['owner_client_id', 'participated_client_id'],
                'client_participations_pair_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_participations');
        Schema::dropIfExists('client_people');
    }
};
