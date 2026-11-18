<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Collegamento ore → azione.
 *
 * Serve a rispondere a una domanda che oggi non ha risposta: **quante
 * giornate avevamo pianificato su questa azione e quante ne abbiamo
 * consumate**. `action_plans.planned_days` esiste da sempre, ma le ore
 * stavano solo sul progetto e sulla fase: il confronto non era possibile, e
 * una previsione senza consuntivo non serve a nessuno.
 *
 * **Nullable, e deve restarlo.** Le ore già registrate non hanno un'azione, e
 * non si può inventare quale fosse: restano sul progetto e sulla fase, come
 * prima. Rendere la colonna obbligatoria avrebbe richiesto di assegnarle a
 * caso, cioè di produrre un consuntivo falso proprio sul dato che serve a
 * verificare le previsioni.
 *
 * Anche in futuro resta nullable: non tutte le ore di una commessa cadono
 * sotto un'azione del piano. Una riunione di avvio o una telefonata non sono
 * un'azione, e costringere l'operatore a scegliere un'azione per registrarle
 * lo porterebbe a scegliere quella sbagliata.
 *
 * `nullOnDelete`: eliminando un'azione le ore non si perdono. Sono lavoro
 * fatto e fatturato; l'azione a cui erano imputate può sparire, le ore no.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('time_entries', function (Blueprint $table): void {
            $table->foreignId('action_plan_id')
                ->nullable()
                ->after('project_id')
                ->constrained('action_plans')
                ->nullOnDelete();

            // Il confronto pianificato/consuntivato interroga sempre per
            // azione: senza indice, su una commessa con molte ore la pagina
            // del piano diventa lenta.
            $table->index(['action_plan_id', 'activity_date']);
        });
    }

    public function down(): void
    {
        /*
         * L'indice NON si elimina a parte, e solo su MySQL e MariaDB si vede
         * perché.
         *
         * Là una chiave esterna ha bisogno di un indice sulla propria colonna,
         * e questo indice composito è quello che la soddisfa: eliminandolo
         * prima del vincolo il database rifiuta con «Cannot drop index: needed
         * in a foreign key constraint». SQLite non ha quel legame, quindi
         * l'ordine sbagliato funzionava in sviluppo e si sarebbe rotto al
         * primo rollback in produzione.
         *
         * `dropConstrainedForeignId` elimina vincolo **e colonna**, e con la
         * colonna sparisce anche l'indice che la contiene: una riga sola fa
         * tutto, nell'ordine giusto.
         */
        Schema::table('time_entries', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('action_plan_id');
        });
    }
};
