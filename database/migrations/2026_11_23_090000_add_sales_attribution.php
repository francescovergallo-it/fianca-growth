<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Chi ha venduto, e a chi conta la produttività.
 *
 * Sono DUE dati e non uno
 * -----------------------
 * `sold_by` è chi ha portato l'affare; `credited_to` è la persona al cui
 * obiettivo quel fatturato va in conto. Spesso coincidono, ma non sempre: chi
 * porta il cliente può essere diverso da chi fattura, e con un campo solo una
 * delle due domande resterebbe senza risposta. Averli distinti costa una
 * colonna e permette due statistiche; averne uno sola costa una riscrittura.
 *
 * Perché su tre livelli
 * ---------------------
 * Un cliente «è di» qualcuno, e tutto quello che arriva da lui lo è di
 * conseguenza. Ma un mandato può essere un'eccezione, e una singola voce può
 * essere stata attribuita male e andare corretta senza toccare il resto.
 *
 * L'eredità avviene **alla creazione** e non in lettura: una voce porta
 * scritto a chi era attribuita quando è nata. Risolvere la catena ogni volta
 * che si legge farebbe cambiare il fatturato dell'anno scorso il giorno in cui
 * un cliente passa a un altro collega — e i numeri di un anno chiuso non si
 * muovono.
 */
return new class extends Migration
{
    /**
     * @var array<int, string>
     */
    private array $tabelle = ['clients', 'mandates', 'billable_items'];

    public function up(): void
    {
        foreach ($this->tabelle as $tabella) {
            Schema::table($tabella, function (Blueprint $table) use ($tabella): void {
                $table->foreignId('sold_by')->nullable()->after('tenant_id')
                    ->constrained('users')->nullOnDelete();

                $table->foreignId('credited_to')->nullable()->after('sold_by')
                    ->constrained('users')->nullOnDelete();

                // Si cercano «le voci di una persona»: senza indice, su un archivio
                // di qualche anno la pagina performance diventa una scansione.
                $table->index('credited_to', $tabella.'_credited_idx');
            });
        }
    }

    /**
     * Prima le chiavi esterne, poi il resto.
     *
     * L'indice su `credited_to` NON si lascia cadere a mano: MariaDB risponde
     * «1553 Cannot drop index: needed in a foreign key constraint», perché la
     * chiave esterna su quella colonna si appoggia a quell'indice. Cade da sé
     * quando cade la colonna.
     *
     * Su SQLite la stessa `down()` passava senza lamentarsi: è il tipo di
     * differenza che si vede solo provando il giro su MariaDB, e che al
     * rilascio avrebbe lasciato una migrazione non annullabile.
     */
    public function down(): void
    {
        foreach ($this->tabelle as $tabella) {
            Schema::table($tabella, function (Blueprint $table): void {
                $table->dropConstrainedForeignId('sold_by');
                $table->dropConstrainedForeignId('credited_to');
            });
        }
    }
};
