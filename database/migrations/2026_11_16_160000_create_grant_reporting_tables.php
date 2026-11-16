<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rendicontazione: modelli di export e SAL generati.
 *
 * La compilazione dei moduli dell'ente — i portali regionali — resta manuale.
 * Questa parte prepara i DATI e i FILE nel formato richiesto: il quadro spese
 * per capitolo, l'elenco pagamenti, gli allegati nominati secondo la
 * convenzione del bando.
 *
 * `grant_report_expenses` è una pivot con l'importo: la stessa spesa può
 * essere rendicontata in parte su un SAL e in parte sul finale, e senza
 * l'importo sulla pivot quel caso non si rappresenta.
 */
return new class extends Migration
{
    public function up(): void
    {
        /*
         * Modelli di export configurabili per bando.
         *
         * `grant_program_id` nullable: un modello senza bando è generico e
         * vale per tutti. Serve perché molti enti chiedono lo stesso formato.
         */
        Schema::create('grant_report_templates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('grant_program_id')->nullable()
                ->constrained('grant_programs')->cascadeOnDelete();

            $table->string('name');
            $table->string('format', 10)->default('xlsx');
            $table->string('phase', 30)->nullable();

            // File modello con segnaposto, quando l'ente ne fornisce uno.
            $table->string('template_path')->nullable();

            /*
             * Convenzione di denominazione dei file nello ZIP.
             *
             * Sta sul modello e non in configurazione globale perché ogni ente
             * ne pretende una sua: «CAPITOLO_FORNITORE_NUMERO» per uno,
             * «DATA_PROGRESSIVO» per un altro. Rinominare 80 allegati a mano
             * perché la convenzione era sbagliata è il tipo di lavoro che
             * questa colonna evita.
             */
            $table->string('filename_convention')->nullable();

            $table->json('placeholders')->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['grant_program_id', 'phase']);
        });

        /*
         * Un SAL o una rendicontazione finale.
         */
        Schema::create('grant_reports', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->default('default');

            $table->foreignId('grant_application_id')
                ->constrained('grant_applications')->cascadeOnDelete();

            $table->foreignId('grant_report_template_id')->nullable()
                ->constrained('grant_report_templates')->nullOnDelete();

            $table->string('kind', 20)->default('interim');
            $table->unsignedSmallInteger('sequence')->default(1);

            $table->date('reference_date');

            // Importi: quanto si rendiconta e quanto si chiede all'ente.
            $table->decimal('reported_amount', 15, 2)->default(0);
            $table->decimal('requested_amount', 15, 2)->nullable();

            /*
             * Stato.
             *
             * `bozza` → `generato` → `inviato`. Il passaggio a `inviato` è
             * quello che congela le spese: da quel momento non si modificano
             * più senza una comunicazione all'ente.
             */
            $table->string('status', 20)->default('bozza');

            $table->date('submitted_at')->nullable();
            $table->text('notes')->nullable();

            // File prodotti: percorsi sul disco privato.
            $table->json('generated_files')->nullable();

            $table->foreignId('generated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('generated_at')->nullable();

            $table->timestamps();

            $table->index(['grant_application_id', 'status']);
            $table->unique(['grant_application_id', 'kind', 'sequence'], 'grant_reports_application_kind_sequence_unique');
        });

        /*
         * Spese incluse in un SAL, con l'importo rendicontato.
         *
         * L'importo sulla pivot e non sulla spesa: la stessa fattura può
         * essere rendicontata in parte su un SAL e in parte sul finale, e con
         * un solo campo sulla spesa quel caso non si rappresenta.
         */
        Schema::create('grant_report_expenses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('grant_report_id')->constrained('grant_reports')->cascadeOnDelete();
            $table->foreignId('expense_id')->constrained('expenses')->cascadeOnDelete();

            $table->decimal('reported_amount', 15, 2);
            $table->text('note')->nullable();

            $table->timestamps();

            $table->unique(['grant_report_id', 'expense_id']);
            $table->index('expense_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('grant_report_expenses');
        Schema::dropIfExists('grant_reports');
        Schema::dropIfExists('grant_report_templates');
    }
};
