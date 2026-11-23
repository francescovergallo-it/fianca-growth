<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Gli obiettivi di fatturato: annuali, con tappe trimestrali.
 *
 * Perché le tappe
 * ---------------
 * Con il solo numero annuale si scopre a ottobre di non arrivarci. Le quattro
 * tappe servono a una domanda sola, che è quella per cui esistono gli
 * obiettivi: **dove dovrei essere oggi**.
 *
 * Le tappe non si sommano per forza al totale, e non si costringono a farlo:
 * un anno con la stagionalità dei bandi ha trimestri diversissimi, e un
 * sistema che riquadra i trimestri sul totale diviso quattro darebbe un
 * «sei in ritardo» falso a marzo. Se la somma non torna lo si dice e si lascia
 * decidere.
 *
 * Su cosa si misura
 * -----------------
 * `measure` sceglie il bersaglio: `accrued` (fatturato maturato) o `collected`
 * (incassato). La pagina mostra **sempre entrambi** i numeri — sono già
 * calcolati — e l'obiettivo si confronta con quello scelto. Fissare per tutti
 * lo stesso bersaglio avrebbe deciso una cosa commerciale dentro una
 * migrazione: premiare chi vende o chi fa rientrare i soldi non è lo stesso.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_targets', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 64)->index();

            /*
             * Nullo = obiettivo dello studio.
             *
             * Serve: «quest'anno vogliamo fatturare X» esiste come numero
             * complessivo, e non è la somma degli obiettivi delle persone -
             * quella somma di solito è più bassa, di proposito.
             */
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();

            $table->unsignedSmallInteger('year');

            // `accrued` | `collected`
            $table->string('measure', 16)->default('accrued');

            $table->decimal('amount', 14, 2);

            // Le tappe. Nulle = nessuna tappa dichiarata per quel trimestre.
            $table->decimal('q1_amount', 14, 2)->nullable();
            $table->decimal('q2_amount', 14, 2)->nullable();
            $table->decimal('q3_amount', 14, 2)->nullable();
            $table->decimal('q4_amount', 14, 2)->nullable();

            $table->text('notes')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();

            /*
             * Un obiettivo per persona, anno e misura.
             *
             * Due righe per la stessa persona sullo stesso anno e la stessa
             * misura sono un errore di inserimento, e lasciarle passare
             * significherebbe mostrare due percentuali di avanzamento diverse
             * senza sapere quale vale. In MariaDB i NULL multipli sono
             * ammessi, quindi l'obiettivo dello studio (user_id nullo) va
             * protetto altrove: lo fa il servizio.
             */
            $table->unique(['tenant_id', 'user_id', 'year', 'measure'], 'sales_targets_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_targets');
    }
};
