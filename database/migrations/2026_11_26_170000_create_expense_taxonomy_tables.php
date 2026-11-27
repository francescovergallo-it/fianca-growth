<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tassonomia delle spese: categorie, sottocategorie, beni e servizi tipo.
 *
 * Perché serve una tassonomia COMUNE, accanto ai capitoli dei bandi
 * ---------------------------------------------------------------------
 * I capitoli di spesa esistono già, ma sono **del bando**: «Opere murarie e
 * assimilate» di MiniPIA non è la stessa riga di «Opere murarie» di un altro
 * avviso, e un bene classificato su un capitolo non si ritrova su un'altra
 * pratica. La tassonomia è il linguaggio unico con cui si dice *che cosa* è
 * stato comprato — scaffalature, vetrate divisorie, un plotter — e i capitoli
 * dei bandi vi si **mappano**.
 *
 * Senza quel livello comune ogni classificazione ricomincia da zero su ogni
 * bando, e la domanda «le vetrate divisorie sono ammissibili?» non ha un posto
 * dove essere risposta una volta.
 *
 * Tre livelli, e il terzo è opzionale
 * -----------------------------------
 * Categoria → sottocategoria → bene o servizio tipo. Il terzo livello serve
 * alla classificazione assistita (sinonimi e parole chiave con cui una riga di
 * fattura si riconosce), non alla rendicontazione: una pratica può vivere
 * benissimo con i primi due.
 *
 * Quello che la tassonomia NON decide
 * -----------------------------------
 * **L'ammissibilità.** Una sottocategoria ammissibile in un bando può non
 * esserlo in un altro, e nessuna regola generale lo dice: sta nell'Avviso. Per
 * questo la mappatura bando ↔ tassonomia porta un flag di ammissibilità *per
 * bando* con la nota, e lo stato di validazione resta «da validare» finché una
 * persona non lo conferma su fonte.
 *
 * **I titoli tecnici.** `potential_technical_requirements` è un elenco di
 * *possibilità* — una tettoia PUÒ richiedere una SCIA — e genera un
 * suggerimento, non un requisito. Trasformarlo in obbligo automatico
 * aprirebbe pratiche edilizie su interventi in edilizia libera.
 */
return new class extends Migration
{
    public function up(): void
    {
        /*
         * Categorie: il primo livello.
         *
         * Non per studio (`tenant_id`) e non per bando: è un catalogo comune.
         * Se un domani servisse per studio, la colonna si aggiunge; partire
         * per studio avrebbe moltiplicato subito lo stesso censimento.
         */
        Schema::create('expense_taxonomy_categories', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);

            // Da validare come ogni dato che somiglia a una regola: una
            // categoria sbagliata non si vede, si vede in rendicontazione.
            $table->string('validation_state', 20)->default('da_validare');
            $table->foreignId('validated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('validated_at')->nullable();

            $table->timestamps();

            $table->index(['is_active', 'sort_order']);
        });

        Schema::create('expense_taxonomy_subcategories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('expense_taxonomy_category_id')
                ->constrained('expense_taxonomy_categories', 'id', 'tax_sub_category_fk')
                ->cascadeOnDelete();

            $table->string('code', 60)->unique();
            $table->string('name');
            $table->text('description')->nullable();

            /*
             * La natura: decide quali documenti servono.
             *
             * È il campo su cui si regge la checklist del ciclo documentale:
             * il DDT si pretende per un bene fisico e non per un software, e
             * pretenderlo per tutti insegnerebbe a marcare «non applicabile»
             * senza guardare - che è il modo in cui una checklist smette di
             * servire.
             */
            $table->string('nature', 20)->default('bene_fisico');

            /*
             * I titoli tecnici POSSIBILI, non dovuti.
             *
             * JSON e non una tabella di legame: è un elenco di suggerimenti
             * che si legge sempre intero, e una tabella darebbe l'impressione
             * di un vincolo.
             */
            $table->json('potential_technical_requirements')->nullable();

            /*
             * Tolleranza predefinita sugli scostamenti.
             *
             * Nullable: senza un valore non si applica nessuna tolleranza
             * invece di applicarne una inventata. «Entro 100 euro è
             * irrilevante» è una scelta dello studio, non una norma.
             */
            $table->decimal('default_tolerance_amount', 12, 2)->nullable();
            $table->decimal('default_tolerance_percent', 6, 2)->nullable();

            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);

            $table->string('validation_state', 20)->default('da_validare');
            $table->foreignId('validated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('validated_at')->nullable();

            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['expense_taxonomy_category_id', 'is_active'], 'tax_sub_category_active_idx');
            $table->index('nature');
        });

        /*
         * Beni e servizi tipo: il terzo livello, opzionale.
         *
         * Serve alla classificazione assistita. `keywords` e `synonyms` sono
         * il materiale con cui una riga di fattura («scaffalatura metallica
         * 5 ripiani») si riconosce senza chiamare un modello: il
         * riconoscimento per parole chiave è ripetibile e spiegabile, e dove
         * basta costa zero.
         */
        Schema::create('expense_taxonomy_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('expense_taxonomy_subcategory_id')
                ->constrained('expense_taxonomy_subcategories', 'id', 'tax_item_sub_fk')
                ->cascadeOnDelete();

            $table->string('name');
            $table->text('description')->nullable();
            $table->json('synonyms')->nullable();
            $table->json('keywords')->nullable();

            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['expense_taxonomy_subcategory_id', 'is_active'], 'tax_item_sub_active_idx');
        });

        /*
         * La mappatura bando ↔ tassonomia, con l'ammissibilità PER BANDO.
         *
         * È il cuore della fase. Una sottocategoria ammissibile in un bando
         * può non esserlo in un altro, e la differenza non si deduce: sta
         * nell'Avviso. Il flag vive qui, con la nota e la fonte, e non sulla
         * sottocategoria - dove avrebbe significato «ammissibile sempre», che
         * è falso e invisibile.
         */
        Schema::create('grant_expense_category_mappings', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('grant_expense_category_id')
                ->constrained('grant_expense_categories', 'id', 'gec_map_category_fk')
                ->cascadeOnDelete();

            $table->foreignId('expense_taxonomy_category_id')
                ->constrained('expense_taxonomy_categories', 'id', 'gec_map_tax_category_fk')
                ->cascadeOnDelete();

            /*
             * La sottocategoria è facoltativa.
             *
             * Riga senza sottocategoria = tutta la categoria della tassonomia
             * si mappa su quel capitolo. Con sottocategoria = la regola vale
             * per quella sola, e vince sulla riga generica: serve per il caso
             * «la categoria sì, ma questa voce no».
             */
            $table->foreignId('expense_taxonomy_subcategory_id')
                ->nullable()
                ->constrained('expense_taxonomy_subcategories', 'id', 'gec_map_tax_sub_fk')
                ->cascadeOnDelete();

            $table->boolean('is_eligible')->default(true);
            $table->text('eligibility_note')->nullable();

            // La fonte: l'articolo dell'Avviso da cui viene la risposta.
            $table->string('source_reference')->nullable();

            $table->string('validation_state', 20)->default('da_validare');
            $table->foreignId('validated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('validated_at')->nullable();

            $table->timestamps();

            /*
             * Una riga sola per combinazione.
             *
             * Due righe contraddittorie sulla stessa voce darebbero una
             * risposta che dipende dall'ordine di lettura: l'ammissibilità
             * cambierebbe senza che nessuno abbia cambiato niente.
             *
             * Nome dell'indice accorciato a mano: con i nomi completi delle
             * tre colonne MariaDB supera il limite di 64 caratteri.
             */
            $table->unique(
                [
                    'grant_expense_category_id',
                    'expense_taxonomy_category_id',
                    'expense_taxonomy_subcategory_id',
                ],
                'grant_taxonomy_mapping_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('grant_expense_category_mappings');
        Schema::dropIfExists('expense_taxonomy_items');
        Schema::dropIfExists('expense_taxonomy_subcategories');
        Schema::dropIfExists('expense_taxonomy_categories');
    }
};
