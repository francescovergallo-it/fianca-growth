<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ATECO effettivo, unità locali e oggetto sociale.
 *
 * L'ATECO che conta non è sempre quello in visura
 * ----------------------------------------------
 * Le società non aggiornano il codice quando l'attività cambia, e quello vero
 * emerge dal colloquio o dalle fatture. Finora ne esisteva uno solo: il
 * matching con i bandi leggeva il codice della visura e scartava misure
 * adatte, o ne proponeva di inadatte, senza che nessuno capisse perché.
 *
 * Qui il codice della visura resta dov'è (`clients.ateco_code`) e si aggiunge
 * **l'effettivo**, con la nota di chi l'ha stabilito. Non si sovrascrive il
 * primo: la discrepanza fra i due è essa stessa un'informazione, e in sede di
 * controllo la domanda «perché avete dichiarato un codice diverso dalla
 * visura» vuole una risposta.
 *
 * La regione dell'unità locale
 * ----------------------------
 * I bandi regionali guardano **dove si fa l'investimento**, non dove è la sede
 * legale. Senza la regione sull'unità locale, il match regionale è sbagliato
 * per costruzione su ogni azienda multi-sede. E un'attività non prevalente
 * sull'azienda può essere prevalente su una singola unità: per questo l'unità
 * locale ha un ATECO suo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $table): void {
            // ATECO effettivo: quello reale, quando differisce dalla visura.
            $table->string('ateco_effective_code', 16)->nullable()->after('ateco_description');
            $table->string('ateco_effective_description')->nullable()->after('ateco_effective_code');
            $table->text('ateco_effective_note')->nullable()->after('ateco_effective_description');

            /*
             * L'oggetto sociale, da statuto o atto costitutivo.
             *
             * Contiene tutte le attività esercitabili: è quello che si legge
             * quando un bando chiede se l'impresa «può» fare una certa cosa, e
             * la risposta non sta nell'ATECO.
             */
            $table->text('business_purpose')->nullable()->after('ateco_effective_note');
            $table->foreignId('business_purpose_document_id')->nullable()
                ->after('business_purpose')
                ->constrained('client_documents')->nullOnDelete();
        });

        Schema::create('client_ateco_codes', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 64)->index();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();

            // Nullable: il codice può essere dell'azienda o di una sua unità.
            $table->foreignId('client_site_id')->nullable()
                ->constrained('client_sites')->cascadeOnDelete();

            $table->string('code', 16);
            $table->string('description')->nullable();
            $table->boolean('is_primary')->default(false);
            $table->string('source', 24)->default('visura');
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['client_id', 'code'], 'client_ateco_client_code_index');
        });

        Schema::table('client_sites', function (Blueprint $table): void {
            /*
             * La regione: il campo che rende possibile il match regionale.
             *
             * Separata dalla provincia perché i bandi ragionano per regione e
             * ricavarla dalla sigla provinciale richiederebbe una tabella di
             * conversione che andrebbe mantenuta: meglio un dato dichiarato.
             */
            $table->string('region', 64)->nullable()->after('province');

            $table->string('ateco_code', 16)->nullable()->after('region');
            $table->string('ateco_description')->nullable()->after('ateco_code');

            // A cosa serve l'unità: produzione, deposito, uffici, negozio.
            $table->string('site_use', 48)->nullable()->after('ateco_description');

            /*
             * Titolo di disponibilità: proprietà, affitto, comodato.
             *
             * Con la data di scadenza, perché un contratto d'affitto che scade
             * prima della fine dell'investimento è un problema di
             * ammissibilità — e lo si scopre in istruttoria.
             */
            $table->string('availability_title', 32)->nullable()->after('site_use');
            $table->date('availability_starts_at')->nullable()->after('availability_title');
            $table->date('availability_ends_at')->nullable()->after('availability_starts_at');
            $table->foreignId('availability_document_id')->nullable()
                ->after('availability_ends_at')
                ->constrained('client_documents')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('client_sites', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('availability_document_id');
            $table->dropColumn([
                'region',
                'ateco_code',
                'ateco_description',
                'site_use',
                'availability_title',
                'availability_starts_at',
                'availability_ends_at',
            ]);
        });

        Schema::dropIfExists('client_ateco_codes');

        Schema::table('clients', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('business_purpose_document_id');
            $table->dropColumn([
                'ateco_effective_code',
                'ateco_effective_description',
                'ateco_effective_note',
                'business_purpose',
            ]);
        });
    }
};
