<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Il mandato professionale e le condizioni economiche.
 *
 * È il passaggio che oggi non esiste in piattaforma: dall'opportunità si va
 * alla pratica senza che da nessuna parte sia scritto **a quali condizioni**
 * si lavora. Il risultato è che le condizioni stanno in un PDF nella posta di
 * qualcuno, e quando arriva il momento di fatturare la success fee si
 * ricostruisce a memoria.
 *
 * Il listino è un dato, non una formula nel codice
 * ------------------------------------------------
 * Percentuali, minimi e scaglioni si concordano fra colleghi e cambiano da
 * bando a bando. Scriverli in PHP vorrebbe dire un rilascio per ogni nuovo
 * accordo, e nessuno saprebbe più da dove viene un numero in fattura.
 *
 * Le condizioni si CONGELANO sul mandato
 * --------------------------------------
 * Il mandato copia dentro di sé le condizioni al momento della firma. Se
 * leggesse il listino a ogni calcolo, cambiare il listino cambierebbe
 * retroattivamente quanto deve un cliente che ha firmato un anno fa — e
 * nessuno se ne accorgerebbe finché non arriva la contestazione.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fee_schedules', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 64)->index();

            /*
             * Il bando a cui si applica.
             *
             * Nullable = listino predefinito dello studio, usato quando il
             * bando non ne ha uno proprio. Senza un default, ogni bando nuovo
             * partirebbe senza condizioni e il mandato non si potrebbe
             * generare proprio nel momento in cui serve.
             */
            $table->foreignId('grant_program_id')->nullable()
                ->constrained()->cascadeOnDelete();

            $table->string('name');

            // Istruttoria: importo fisso, dovuto a prescindere dall'esito.
            $table->decimal('setup_fee', 12, 2)->default(0);

            /*
             * Success fee: minimo garantito e scaglioni.
             *
             * Il minimo è l'importo dovuto quando la percentuale produrrebbe
             * meno: «2.000 € fino a 50.000 € di agevolazione, oltre si applica
             * la percentuale».
             */
            $table->decimal('success_fee_minimum', 12, 2)->default(0);

            /*
             * Come si applicano gli scaglioni. [DA CONFERMARE]
             *
             * `on_total`: la percentuale dello scaglione in cui cade
             * l'importo si applica a TUTTO l'importo.
             * `marginal`: ogni scaglione si applica alla propria fetta, come
             * l'IRPEF.
             *
             * Su 300.000 € con 5% fino a 100.000 e 3% oltre, il primo modo dà
             * 9.000 € e il secondo 11.000 €: duemila euro di differenza su un
             * solo cliente. Il valore è una colonna e non una costante proprio
             * perché la risposta la dà chi ha scritto il contratto.
             */
            $table->string('bracket_mode', 16)->default('on_total');

            /*
             * La rendicontazione è compresa? [DECISIONE APERTA]
             *
             * Nullable di proposito: `null` significa «non deciso», ed è
             * diverso da «no». Un mandato generato con «no» implicito
             * farebbe fatturare a parte un servizio che il cliente credeva
             * incluso.
             */
            $table->boolean('reporting_included')->nullable();
            $table->decimal('reporting_fee', 12, 2)->nullable();

            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'grant_program_id'], 'fee_schedules_tenant_program_index');
        });

        Schema::create('fee_brackets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('fee_schedule_id')->constrained()->cascadeOnDelete();

            // Da quanto si applica, fino a quanto. `to_amount` nullo = oltre.
            $table->decimal('from_amount', 14, 2)->default(0);
            $table->decimal('to_amount', 14, 2)->nullable();
            $table->decimal('percent', 6, 3);

            $table->timestamps();

            $table->index(['fee_schedule_id', 'from_amount'], 'fee_brackets_schedule_from_index');
        });

        Schema::create('mandates', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 64)->index();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();

            $table->string('code', 32)->unique();

            /*
             * Mandato singolo o quadro.
             *
             * Il quadro copre più misure: è la forma che il committente usa
             * davvero, perché si firma una volta e si lavora su più bandi.
             */
            $table->string('scope', 16)->default('single');

            $table->foreignId('grant_program_id')->nullable()
                ->constrained()->nullOnDelete();

            $table->string('status', 16)->default('draft');

            /*
             * Le condizioni CONGELATE al momento della firma.
             *
             * Copiate dal listino e non lette da esso: cambiare il listino non
             * deve cambiare quanto deve un cliente che ha gia' firmato.
             */
            $table->foreignId('fee_schedule_id')->nullable()
                ->constrained()->nullOnDelete();
            $table->decimal('setup_fee', 12, 2)->default(0);
            $table->decimal('success_fee_minimum', 12, 2)->default(0);
            $table->string('bracket_mode', 16)->default('on_total');
            $table->boolean('reporting_included')->nullable();
            $table->decimal('reporting_fee', 12, 2)->nullable();

            // Copia degli scaglioni al momento della firma: stesso motivo.
            $table->json('brackets')->nullable();

            $table->date('valid_from')->nullable();
            $table->date('valid_until')->nullable();

            $table->timestamp('sent_at')->nullable();
            $table->timestamp('signed_at')->nullable();
            $table->string('signed_by_name')->nullable();
            $table->string('signature_method', 16)->nullable();

            // Il PDF generato, e poi quello firmato che torna indietro.
            $table->foreignId('document_id')->nullable()
                ->constrained('client_documents')->nullOnDelete();

            $table->text('conditions_note')->nullable();
            $table->text('resolution_note')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['client_id', 'status'], 'mandates_client_status_index');
        });

        Schema::table('grant_applications', function (Blueprint $table): void {
            /*
             * Il mandato che copre questa pratica.
             *
             * Nullable: le pratiche esistenti non ne hanno uno, e il blocco
             * sulla presentazione si accende solo per chi ne ha bisogno. Vedi
             * `fianca.mandates.required_to_submit`.
             */
            $table->foreignId('mandate_id')->nullable()->after('project_id')
                ->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('grant_applications', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('mandate_id');
        });

        Schema::dropIfExists('mandates');
        Schema::dropIfExists('fee_brackets');
        Schema::dropIfExists('fee_schedules');
    }
};
