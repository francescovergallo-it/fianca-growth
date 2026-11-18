<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Piano investimenti, versioni e fornitori.
 *
 * Il piano NON si sovrascrive. Quando arriva una variante si crea una
 * versione nuova e la precedente resta: la domanda presentata all'ente
 * conteneva quei numeri, e in rendicontazione va dimostrato lo scostamento
 * rispetto a ciò che era stato approvato — non rispetto all'ultima modifica
 * fatta da qualcuno.
 */
return new class extends Migration
{
    public function up(): void
    {
        /*
         * Fornitori, per cliente.
         *
         * Deduplicati per partita IVA: le fatture arrivano in XML con la
         * ragione sociale scritta ogni volta un po' diversa, e senza
         * deduplica lo stesso fornitore comparirebbe tre volte sulla bussola.
         *
         * L'indice unico è parziale a livello applicativo: la P.IVA può
         * mancare (fornitore estero, persona fisica), e più NULL non violano
         * un UNIQUE su SQLite e MySQL.
         */
        Schema::create('suppliers', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->default('default');
            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();

            $table->string('name');
            $table->string('vat_number', 30)->nullable();
            $table->string('fiscal_code', 30)->nullable();
            $table->string('country', 2)->default('IT');

            $table->string('address')->nullable();
            $table->string('city')->nullable();
            $table->string('province', 5)->nullable();
            $table->string('postal_code', 10)->nullable();

            $table->string('email')->nullable();
            $table->string('phone', 50)->nullable();

            // `fatturapa` = creato dall'import di una fattura elettronica.
            $table->string('source', 30)->default('manual');
            $table->text('notes')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['client_id', 'vat_number']);
            $table->index(['client_id', 'name']);
        });

        /*
         * Versioni del piano.
         *
         * `kind` distingue il piano presentato da quello ammesso dall'ente e
         * dalle varianti successive. `is_current` indica quello su cui la
         * bussola misura l'avanzamento: una sola versione per pratica.
         */
        Schema::create('investment_plan_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('grant_application_id')
                ->constrained('grant_applications')->cascadeOnDelete();

            $table->unsignedSmallInteger('version_number');
            $table->string('kind', 20)->default('submitted');

            $table->date('effective_from')->nullable();

            // Perché esiste questa versione. Obbligatoria per le varianti: in
            // rendicontazione va spiegato perché il piano è cambiato, e
            // ricostruirlo a posteriori non si riesce.
            $table->text('reason')->nullable();

            $table->boolean('is_current')->default(false);

            // Da dove arrivano i dati: inserimento a mano, estrazione AI
            // dalla domanda presentata, import da modello Excel.
            $table->string('source', 30)->default('manual');

            // Una bozza da estrazione AI non è un piano: diventa versione
            // vigente solo quando un operatore la conferma.
            $table->boolean('is_draft')->default(false);
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // Nome esplicito: il generato sarebbe di 67 caratteri, oltre il
            // limite di 64 di MySQL e MariaDB.
            $table->unique(
                ['grant_application_id', 'version_number'],
                'ipv_application_version_unique'
            );
            $table->index(['grant_application_id', 'is_current']);
        });

        /*
         * Voci del piano.
         *
         * Il fornitore previsto è un'informazione di CONTROLLO, non un
         * vincolo: cambiare fornitore è ammesso, il criterio di
         * rendicontazione è il capitolo di spesa. Se arriva una fattura da un
         * fornitore diverso, il sistema avvisa e non blocca.
         */
        Schema::create('investment_plan_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('investment_plan_version_id')
                ->constrained('investment_plan_versions')->cascadeOnDelete();

            $table->foreignId('grant_expense_category_id')
                ->constrained('grant_expense_categories')->restrictOnDelete();

            $table->string('description');
            $table->decimal('planned_amount', 15, 2)->default(0);

            $table->foreignId('supplier_id')->nullable()
                ->constrained('suppliers')->nullOnDelete();

            $table->string('quote_reference')->nullable();
            $table->foreignId('quote_document_id')->nullable()
                ->constrained('client_documents')->nullOnDelete();

            // Data presunta della fattura: alimenta le «fatture attese».
            $table->date('expected_invoice_date')->nullable();

            $table->text('notes')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['investment_plan_version_id', 'grant_expense_category_id'], 'ipi_version_category_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('investment_plan_items');
        Schema::dropIfExists('investment_plan_versions');
        Schema::dropIfExists('suppliers');
    }
};
