<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * L'imputazione di una riga di fattura: a quale voce di piano, e per quanto.
 *
 * Il caso che la rende necessaria
 * -------------------------------
 * Una sola fattura può contenere computer, fotocamere, plotter e scaffali:
 * quattro sottocategorie, e magari tre voci di piano diverse. Imputare la
 * fattura «a testata» significa scegliere una categoria per tutto, e in
 * rendicontazione quella fattura risulta interamente su un capitolo che ne
 * copre un quarto.
 *
 * Perché una tabella e non due colonne sulla riga
 * -----------------------------------------------
 * Perché una riga può essere **ripartita**: 10.000 euro di impianto su due
 * voci da 6.000 e 4.000. Con due colonne sulla riga quella ripartizione non si
 * può esprimere, e si finisce per spezzare la riga della fattura in due —
 * falsificando il documento per far quadrare il sistema.
 *
 * La proprietà che la tabella deve garantire
 * ------------------------------------------
 * La somma delle imputazioni non può superare il totale della riga. Il resto
 * **non imputato** resta visibile come tale: azzerarlo d'ufficio, o ripartirlo
 * in proporzione, produrrebbe un totale che quadra su numeri che nessuno ha
 * scelto.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expense_line_allocations', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('expense_line_id')
                ->constrained('expense_lines')
                ->cascadeOnDelete();

            $table->foreignId('investment_plan_item_id')
                ->nullable()
                ->constrained('investment_plan_items')
                ->nullOnDelete();

            $table->foreignId('procurement_id')
                ->nullable()
                ->constrained('procurements')
                ->nullOnDelete();

            $table->foreignId('expense_taxonomy_subcategory_id')
                ->nullable()
                ->constrained('expense_taxonomy_subcategories')
                ->nullOnDelete();

            /*
             * L'importo imputato, imponibile.
             *
             * Esplicito e non calcolato: una ripartizione «in proporzione»
             * sarebbe una scelta del sistema su un dato che l'ente leggera'
             * come una dichiarazione dell'impresa.
             */
            $table->decimal('amount', 15, 2);

            /*
             * Chi ha proposto e chi ha confermato.
             *
             * `source` dice da dove viene la proposta (ai, cliente, regole,
             * manuale) e `confirmed_at` se qualcuno l'ha validata.
             * L'abbinamento vale SOLO da confermato: una classificazione
             * proposta che risultasse valida renderebbe l'AI responsabile
             * della rendicontazione.
             */
            $table->string('source', 20)->default('manual');
            $table->decimal('confidence', 5, 2)->nullable();
            $table->text('explanation')->nullable();

            $table->foreignId('proposed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable();

            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['expense_line_id', 'confirmed_at'], 'allocation_line_confirmed_idx');
            $table->index('investment_plan_item_id', 'allocation_plan_item_idx');
            $table->index('procurement_id', 'allocation_procurement_idx');
        });

        /*
         * La sottocategoria anche sulla riga, come classificazione diretta.
         *
         * Serve quando la riga e' classificata ma non ancora imputata a una
         * voce di piano: sapere CHE COSA e' un bene e sapere SU QUALE VOCE va
         * sono due informazioni diverse, e tenerle insieme obbligherebbe a
         * inventare una voce per poter classificare.
         */
        Schema::table('expense_lines', function (Blueprint $table): void {
            $table->foreignId('expense_taxonomy_subcategory_id')
                ->nullable()
                ->after('description')
                ->constrained('expense_taxonomy_subcategories')
                ->nullOnDelete();

            $table->string('classification_source', 20)->nullable()->after('expense_taxonomy_subcategory_id');
            $table->decimal('classification_confidence', 5, 2)->nullable()->after('classification_source');
        });
    }

    public function down(): void
    {
        Schema::table('expense_lines', function (Blueprint $table): void {
            /*
             * La chiave esterna prima della colonna: su MariaDB l'ordine
             * inverso da' l'errore 1553 e la discesa si ferma a meta', mentre
             * su SQLite passerebbe in silenzio.
             */
            $table->dropForeign(['expense_taxonomy_subcategory_id']);
            $table->dropColumn([
                'expense_taxonomy_subcategory_id',
                'classification_source',
                'classification_confidence',
            ]);
        });

        Schema::dropIfExists('expense_line_allocations');
    }
};
