<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * L'acquisto come unità: il livello che mancava sopra le fatture.
 *
 * Perché serve
 * ------------
 * Finora il modello ragionava per **fatture**. Ma un acquisto da 500.000 euro
 * con un acconto da 30.000 è *una* spesa con due fatture, un DDT, due bonifici
 * e una liberatoria: guardando le fatture una per una non si può rispondere
 * alla domanda che conta, «questa spesa è completa?». Si vede una fattura
 * pagata e si conclude di sì, mentre restano 470.000 da fatturare.
 *
 * Il procurement è quella domanda fatta diventare una riga.
 *
 * Cosa NON è
 * ----------
 * Non sostituisce `expenses`: le fatture restano dove sono, con le loro righe
 * e i loro pagamenti, e puntano al procurement. Spostarle avrebbe rifatto da
 * zero la rendicontazione già funzionante per guadagnare un livello che si
 * ottiene con una colonna.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('procurements', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->default('default');

            $table->foreignId('grant_application_id')
                ->constrained('grant_applications')
                ->cascadeOnDelete();

            /*
             * La voce di piano: è il riferimento del controllo.
             *
             * Nullable perché un acquisto può comparire prima che il piano sia
             * stato messo in ordine, e rifiutarlo costringerebbe a inventare
             * una voce per poter registrare un documento che è già arrivato.
             * Senza, il confronto progetto ↔ documenti non si fa e la pagina
             * lo dice.
             */
            $table->foreignId('investment_plan_item_id')
                ->nullable()
                ->constrained('investment_plan_items')
                ->nullOnDelete();

            $table->foreignId('supplier_id')
                ->nullable()
                ->constrained('suppliers')
                ->nullOnDelete();

            $table->foreignId('expense_taxonomy_subcategory_id')
                ->nullable()
                ->constrained('expense_taxonomy_subcategories')
                ->nullOnDelete();

            $table->string('description');

            /*
             * L'importo contrattuale: il metro di tutto il resto.
             *
             * Le fatture si confrontano con questo, non fra loro. Senza, «sono
             * arrivate due fatture» non dice se manca il saldo.
             */
            $table->decimal('contract_amount', 15, 2)->nullable();

            /*
             * La natura è EREDITATA dalla sottocategoria ma modificabile.
             *
             * Ereditarla senza poterla cambiare obbligherebbe a creare una
             * sottocategoria nuova per il caso particolare - e il catalogo si
             * riempirebbe di voci create per aggirare un campo.
             */
            $table->string('nature', 20)->default('bene_fisico');
            $table->string('invoicing_mode', 24)->default('unica');

            /*
             * Lo stato si CALCOLA, non si scrive.
             *
             * La colonna esiste per poterlo filtrare e indicizzare, ma la
             * verità sono i documenti e i pagamenti: il servizio la riscrive
             * a ogni cambiamento. Uno stato scritto a mano diverge dai fatti
             * al primo documento caricato da qualcun altro.
             */
            $table->string('status', 30)->default('aperto');

            $table->text('notes')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['grant_application_id', 'status']);
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('procurement_documents', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->default('default');

            $table->foreignId('procurement_id')
                ->constrained('procurements')
                ->cascadeOnDelete();

            $table->foreignId('client_document_id')
                ->constrained('client_documents')
                ->cascadeOnDelete();

            /*
             * Il RUOLO, che non è il tipo di documento.
             *
             * Il tipo dice che cos'è il file (una fattura), il ruolo dice a
             * che serve qui (acconto o saldo). Il ciclo ragiona sui ruoli:
             * «manca il saldo» non si deduce da «ci sono due fatture».
             */
            $table->string('role', 30);

            $table->text('notes')->nullable();
            $table->foreignId('attached_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            /*
             * Lo stesso documento non si allega due volte con lo stesso ruolo.
             *
             * Senza il vincolo, un doppio clic farebbe comparire due fatture
             * di saldo: la somma delle fatture supererebbe il contrattuale e
             * il ciclo risulterebbe fuori tolleranza per un errore di
             * interfaccia.
             */
            $table->unique(['procurement_id', 'client_document_id', 'role'], 'procurement_document_unique');

            $table->index(['procurement_id', 'role']);
        });

        /*
         * Le fatture puntano all'acquisto.
         *
         * Nullable: le fatture che esistono già non hanno un procurement, e
         * crearne uno finto per ognuna avrebbe inventato acquisti che nessuno
         * ha registrato.
         */
        Schema::table('expenses', function (Blueprint $table): void {
            $table->foreignId('procurement_id')
                ->nullable()
                ->after('grant_application_id')
                ->constrained('procurements')
                ->nullOnDelete();
        });

        /*
         * Quanta parte di una spesa pagata solo in parte sia rendicontabile.
         *
         * `none` = niente finché non è pagata per intero; `pro_quota` = la
         * quota pagata. Dipende dal bando e NON si indovina: il default è
         * `none`, che è il verso prudente - rendicontare una quota che il
         * bando non ammette si scopre al controllo, con la revoca di quella
         * voce.
         *
         * [CHIEDERE] con quale valore partire per MiniPIA.
         */
        Schema::table('grant_programs', function (Blueprint $table): void {
            $table->string('partial_payment_reporting', 20)
                ->default('none')
                ->after('retention_months');
        });
    }

    public function down(): void
    {
        Schema::table('grant_programs', function (Blueprint $table): void {
            $table->dropColumn('partial_payment_reporting');
        });

        /*
         * La chiave esterna prima della colonna.
         *
         * Su MariaDB `dropColumn` su una colonna con un indice usato da una
         * foreign key dà l'errore 1553 e la migrazione in discesa si ferma a
         * metà; su SQLite passerebbe in silenzio, e il difetto si scoprirebbe
         * solo in produzione.
         */
        Schema::table('expenses', function (Blueprint $table): void {
            $table->dropForeign(['procurement_id']);
            $table->dropColumn('procurement_id');
        });

        Schema::dropIfExists('procurement_documents');
        Schema::dropIfExists('procurements');
    }
};
