<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La prova del pagamento ESEGUITO, e il piano canoni del leasing.
 *
 * Perché «eseguito» è la parola che conta
 * ---------------------------------------
 * Una **disposizione** inserita in banca non è un pagamento: può essere
 * revocata, può non avere fondi, può restare sospesa. Rendicontare una
 * disposizione significa dichiarare una spesa che forse non è mai partita, e la
 * differenza si scopre al controllo — quando il termine per rifare il bonifico
 * è passato.
 *
 * Il CRO/TRN è l'unico dato che distingue le due cose: lo assegna la banca
 * **dopo** l'esecuzione. Per questo un pagamento senza CRO resta «da
 * verificare» invece di contare.
 *
 * I campi nuovi, e perché ognuno
 * ------------------------------
 * `ordinante` e `beneficiario`: un bonifico pagato da un conto che non è
 * dell'impresa, o a un soggetto che non è il fornitore, non è ammissibile — e
 * senza i due nomi quel controllo non si può fare.
 *
 * `causale`: alcuni bandi pretendono il CUP o il riferimento alla fattura
 * nella causale. Il testo va conservato, perché «c'era il CUP» detto a memoria
 * non è una prova.
 *
 * `verification_status`: lo stato della prova, separato dall'importo. Un
 * pagamento registrato non è un pagamento verificato, e confonderli fa
 * risultare pagata una fattura su cui nessuno ha visto una contabile.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expense_payments', function (Blueprint $table): void {
            $table->string('payer_name')->nullable()->after('method');
            $table->string('beneficiary_name')->nullable()->after('payer_name');
            $table->text('payment_reason')->nullable()->after('beneficiary_name');

            /*
             * `da_verificare` | `verificato` | `respinto`
             *
             * Il default è `da_verificare`: un pagamento appena inserito non è
             * verificato, nemmeno se lo inserisce chi ha fatto il bonifico.
             * La verifica è un atto separato, come per i documenti.
             */
            $table->string('verification_status', 20)->default('da_verificare')->after('payment_reason');
            $table->foreignId('verified_by')->nullable()->after('verification_status')
                ->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable()->after('verified_by');
            $table->text('verification_note')->nullable()->after('verified_at');

            // La causale riporta il riferimento alla fattura? Separato da
            // `has_grant_reference`, che riguarda il CUP: sono due pretese
            // diverse, e alcuni bandi ne chiedono una sola.
            $table->boolean('has_invoice_reference')->default(false)->after('has_grant_reference');
        });

        /*
         * Che cosa il bando pretende nella causale.
         *
         * Nullo = non lo sappiamo, e non si pretende: un controllo su una
         * regola inventata farebbe risultare non verificabili pagamenti in
         * regola. [CHIEDERE] per MiniPIA.
         */
        Schema::table('grant_programs', function (Blueprint $table): void {
            $table->boolean('requires_cup_in_payment_reason')->nullable()
                ->after('spending_constraint_note');
            $table->boolean('requires_invoice_in_payment_reason')->nullable()
                ->after('requires_cup_in_payment_reason');
        });

        /*
         * Il piano canoni del leasing.
         *
         * Deve risultare DAL CONTRATTO: un piano inserito a mano senza il
         * contratto che lo conferma è una dichiarazione dell'operatore su
         * numeri che l'ente leggerà come dell'impresa. Per questo la riga
         * porta il documento da cui viene.
         */
        Schema::create('lease_instalments', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->default('default');

            $table->foreignId('procurement_id')
                ->constrained('procurements')
                ->cascadeOnDelete();

            $table->unsignedSmallInteger('number');
            $table->date('due_date')->nullable();
            $table->decimal('amount', 15, 2);

            // `atteso` | `pagato` | `non_ammissibile`
            $table->string('status', 20)->default('atteso');

            /*
             * Quali canoni siano RENDICONTABILI dipende dal bando.
             *
             * Nullable e non `true`: dare per ammissibile ogni canone
             * gonfierebbe la rendicontazione di un leasing con quote che il
             * bando esclude (interessi, maxicanone, riscatto). [CHIEDERE] per
             * MiniPIA.
             */
            $table->boolean('is_eligible')->nullable();
            $table->text('eligibility_note')->nullable();

            $table->foreignId('source_document_id')->nullable()
                ->constrained('client_documents')->nullOnDelete();

            $table->foreignId('expense_payment_id')->nullable()
                ->constrained('expense_payments')->nullOnDelete();

            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['procurement_id', 'number'], 'lease_instalment_unique');
            $table->index(['procurement_id', 'status'], 'lease_instalment_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lease_instalments');

        Schema::table('grant_programs', function (Blueprint $table): void {
            $table->dropColumn([
                'requires_cup_in_payment_reason',
                'requires_invoice_in_payment_reason',
            ]);
        });

        Schema::table('expense_payments', function (Blueprint $table): void {
            // La chiave esterna prima della colonna: su MariaDB l'ordine
            // inverso dà l'errore 1553.
            $table->dropForeign(['verified_by']);
            $table->dropColumn([
                'payer_name',
                'beneficiary_name',
                'payment_reason',
                'verification_status',
                'verified_by',
                'verified_at',
                'verification_note',
                'has_invoice_reference',
            ]);
        });
    }
};
