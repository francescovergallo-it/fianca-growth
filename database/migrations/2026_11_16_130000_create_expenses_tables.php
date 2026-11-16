<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spese, righe e pagamenti: i dati su cui si regge la bussola.
 *
 * Due colonne meritano una spiegazione perché sembrano ridondanti e non lo
 * sono:
 *
 * - `eligible_amount` è distinto dall'imponibile: l'ente può ammettere meno di
 *   quanto fatturato (quota non ammissibile, bene parzialmente agevolabile), e
 *   senza una colonna sua quella differenza andrebbe perduta o, peggio,
 *   scritta sopra l'imponibile reale.
 *
 * - `suggested_category_id` è distinto da `grant_expense_category_id`: il
 *   primo è ciò che il sistema PROPONE, il secondo ciò che una persona ha
 *   CONFERMATO. Tenerli nella stessa colonna renderebbe impossibile
 *   distinguere una classificazione verificata da una indovinata.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expenses', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->default('default');

            $table->foreignId('grant_application_id')
                ->constrained('grant_applications')->cascadeOnDelete();

            // Nullable in bozza, OBBLIGATORIO per confermare: una spesa senza
            // capitolo non si può rendicontare e falserebbe ogni quota.
            $table->foreignId('grant_expense_category_id')->nullable()
                ->constrained('grant_expense_categories')->nullOnDelete();

            // Voce di piano collegata: opzionale. Serve a mostrare previsto,
            // fatturato e residuo per singolo preventivo.
            $table->foreignId('investment_plan_item_id')->nullable()
                ->constrained('investment_plan_items')->nullOnDelete();

            $table->foreignId('supplier_id')->nullable()
                ->constrained('suppliers')->nullOnDelete();

            $table->string('invoice_number')->nullable();
            $table->date('invoice_date')->nullable();

            // Anno della fattura, denormalizzato: serve all'indice di
            // riconoscimento dei duplicati (stesso fornitore, numero e anno).
            $table->unsignedSmallInteger('invoice_year')->nullable();

            $table->decimal('taxable_amount', 15, 2)->default(0);
            $table->decimal('vat_amount', 15, 2)->default(0);
            $table->decimal('total_amount', 15, 2)->default(0);

            $table->decimal('eligible_amount', 15, 2)->nullable();
            // Obbligatoria quando l'ammissibile differisce dall'imponibile: in
            // rendicontazione quella differenza va spiegata.
            $table->text('eligible_amount_note')->nullable();

            $table->string('status', 20)->default('caricata');
            $table->text('discard_reason')->nullable();

            $table->string('source', 30)->default('staff_upload');

            // File della fattura.
            $table->string('disk', 50)->nullable();
            $table->string('path')->nullable();
            $table->string('original_filename')->nullable();
            $table->string('mime_type', 150)->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->string('file_hash', 64)->nullable();

            // Suggerimento del capitolo. Il sistema propone, una persona
            // conferma: `suggestion_confidence` serve a far capire
            // all'operatore quanto fidarsi.
            $table->foreignId('suggested_category_id')->nullable()
                ->constrained('grant_expense_categories')->nullOnDelete();
            $table->decimal('suggestion_confidence', 4, 3)->nullable();
            $table->string('suggestion_source', 30)->nullable();
            $table->text('suggestion_reason')->nullable();

            // La conferma è sempre di una persona. Mai automatica.
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable();

            $table->text('notes')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->softDeletes();
            $table->timestamps();

            $table->index(['grant_application_id', 'status']);
            $table->index(['grant_application_id', 'grant_expense_category_id'], 'expenses_application_category_index');

            // Riconoscimento dei duplicati. Indice e non vincolo unico: una
            // nota di credito può portare lo stesso numero, e bloccare il
            // salvataggio impedirebbe di registrarla.
            $table->index(
                ['grant_application_id', 'supplier_id', 'invoice_number', 'invoice_year'],
                'expenses_duplicate_lookup_index'
            );
            $table->index('file_hash');
        });

        /*
         * Righe della fattura.
         *
         * Servono al suggerimento del capitolo: è la descrizione della riga,
         * non il totale, che dice se un bonifico è marketing o macchinari.
         */
        Schema::create('expense_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('expense_id')->constrained('expenses')->cascadeOnDelete();

            $table->unsignedSmallInteger('line_number')->nullable();
            $table->text('description')->nullable();
            $table->decimal('quantity', 15, 5)->nullable();
            $table->decimal('unit_price', 15, 5)->nullable();
            $table->decimal('total', 15, 2)->nullable();
            $table->decimal('vat_rate', 6, 2)->nullable();

            $table->timestamps();

            $table->index('expense_id');
        });

        /*
         * Pagamenti.
         *
         * Una fattura non pagata non si rendiconta: alcuni bandi pretendono
         * anche il CUP in causale, e `has_grant_reference` serve a sapere su
         * quali bonifici manca prima che sia troppo tardi per rifarli.
         */
        Schema::create('expense_payments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('expense_id')->constrained('expenses')->cascadeOnDelete();

            $table->date('paid_at');
            $table->decimal('amount', 15, 2);
            $table->string('method', 50)->nullable();
            $table->string('bank_reference')->nullable();
            $table->boolean('has_grant_reference')->default(false);

            $table->foreignId('proof_document_id')->nullable()
                ->constrained('client_documents')->nullOnDelete();

            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['expense_id', 'paid_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expense_payments');
        Schema::dropIfExists('expense_lines');
        Schema::dropIfExists('expenses');
    }
};
