<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Scheda azienda: dati economici per anno, dimensione d'impresa, registro
 * degli aiuti ricevuti.
 *
 * Il registro degli aiuti non è una comodità: è ciò che permette di sapere se
 * una nuova pratica in de minimis sfonda il plafond. Senza, lo si scopre dal
 * provvedimento di revoca.
 */
return new class extends Migration
{
    public function up(): void
    {
        /*
         * Dati economici per anno.
         *
         * Una riga per anno e non colonne sul cliente: la dimensione
         * d'impresa si valuta su due esercizi, e i dati dell'anno precedente
         * servono anche a mostrare l'andamento.
         */
        Schema::create('client_financials', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->default('default');
            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();

            $table->unsignedSmallInteger('year');

            $table->decimal('revenue', 15, 2)->nullable();
            $table->decimal('balance_sheet_total', 15, 2)->nullable();

            // ULA: unità lavorative annue. Decimale perché i part-time
            // contano in frazione, e arrotondare a intero spingerebbe
            // un'azienda nella classe sbagliata.
            $table->decimal('employees_ula', 8, 2)->nullable();

            $table->decimal('net_profit', 15, 2)->nullable();

            // Origine del dato: inserito a mano o estratto dal bilancio con
            // AI. Un dato estratto resta tale finché una persona non lo
            // confronta con il documento.
            $table->string('source', 30)->default('manual');
            $table->foreignId('extracted_from_document_id')->nullable()
                ->constrained('client_documents')->nullOnDelete();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable();

            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['client_id', 'year']);
            $table->index(['client_id', 'year']);
        });

        /*
         * Registro degli aiuti di Stato ricevuti.
         *
         * `grant_application_id` collega l'aiuto alla nostra pratica quando
         * c'è; resta null per gli aiuti ottenuti altrove, che il cliente
         * dichiara o che si leggono dal RNA.
         */
        Schema::create('client_state_aids', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->default('default');
            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();

            $table->foreignId('grant_application_id')->nullable()
                ->constrained('grant_applications')->nullOnDelete();

            $table->string('authority');
            $table->string('measure_name');
            $table->string('aid_scheme', 30)->default('de_minimis');

            // Settore de minimis: i massimali sono diversi per agricoltura e
            // pesca, e sommare tutto su un unico plafond darebbe un residuo
            // sbagliato.
            $table->string('de_minimis_sector', 30)->default('general');

            $table->date('granted_at');
            $table->decimal('amount', 15, 2);

            $table->string('source', 20)->default('manual');
            $table->string('rna_reference')->nullable();

            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['client_id', 'granted_at']);
            $table->index(['client_id', 'aid_scheme']);
        });

        /*
         * Dimensione d'impresa calcolata.
         *
         * `company_size` esistente resta il valore DICHIARATO in anagrafica,
         * che ammette anche «startup» — una situazione, non una dimensione.
         * Queste colonne tengono la classe calcolata dai bilanci, con la
         * verifica umana esplicita: imprese associate e collegate vanno
         * valutate da una persona, e il calcolo non lo sa fare.
         */
        Schema::table('clients', function (Blueprint $table): void {
            $table->string('company_size_computed', 20)->nullable()->after('company_size');
            $table->unsignedSmallInteger('company_size_computed_year')->nullable()
                ->after('company_size_computed');
            $table->boolean('company_size_verified_by_operator')->default(false)
                ->after('company_size_computed_year');
            $table->foreignId('company_size_verified_by')->nullable()
                ->after('company_size_verified_by_operator')
                ->constrained('users')->nullOnDelete();
            $table->timestamp('company_size_verified_at')->nullable()
                ->after('company_size_verified_by');
            $table->text('company_size_note')->nullable()->after('company_size_verified_at');

            /*
             * Identificativo esterno per l'ecosistema FIANCA (§3.11).
             *
             * Serve a far corrispondere questo cliente allo stesso soggetto
             * negli altri moduli (Contract, TimeFlow) senza accoppiare le
             * basi dati: nessuna logica oggi, solo la colonna.
             */
            $table->string('external_ref')->nullable()->after('tenant_id');
            $table->unique('external_ref');
        });
    }

    public function down(): void
    {
        Schema::table('clients', function (Blueprint $table): void {
            $table->dropUnique(['external_ref']);
            $table->dropConstrainedForeignId('company_size_verified_by');
            $table->dropColumn([
                'company_size_computed',
                'company_size_computed_year',
                'company_size_verified_by_operator',
                'company_size_verified_at',
                'company_size_note',
                'external_ref',
            ]);
        });

        Schema::dropIfExists('client_state_aids');
        Schema::dropIfExists('client_financials');
    }
};
