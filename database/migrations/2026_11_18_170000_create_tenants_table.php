<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Gli studi, e il tenant dell'utente.
 *
 * La colonna `tenant_id` esisteva già su ventisette tabelle, ma non esisteva
 * l'elenco degli studi né il tenant **dell'utente**: lo staff lo ereditava
 * dall'azienda collegata (`users.client_id`), che per un operatore è vuota.
 * Risultato: tutti su `default`. Con il filtro spento non si vedeva.
 *
 * La chiave esterna è solo su `users`
 * -----------------------------------
 * Un vincolo su tutte e ventisette avrebbe migliorato l'integrità e reso la
 * migrazione molto più rischiosa da annullare. Su `users` conta più che
 * altrove: un utente con un tenant inesistente non vedrebbe niente e il
 * motivo non comparirebbe da nessuna parte. Per le altre tabelle c'è un test
 * che verifica che ogni `tenant_id` in uso corrisponda a uno studio esistente.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('tenants')) {
            Schema::create('tenants', function (Blueprint $table): void {
                // Chiave testuale e non numerica: `tenant_id` è già una
                // stringa su ventisette tabelle, e convertirle avrebbe
                // richiesto di riscrivere quei dati per un guadagno nullo.
                $table->string('id', 64)->primary();
                $table->string('name');
                $table->string('vat_number', 32)->nullable();

                /*
                 * Studio sospeso: i dati restano, l'accesso no.
                 *
                 * Senza questa colonna sospendere un abbonamento vorrebbe
                 * dire cancellare gli utenti, cioè perdere il registro di chi
                 * ha fatto cosa.
                 */
                $table->boolean('is_active')->default(true);
                $table->text('notes')->nullable();
                $table->timestamps();
            });
        }

        $this->ensureDefaultTenant();

        if (! Schema::hasColumn('users', 'tenant_id')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->string('tenant_id', 64)->default('default')->after('id');
                $table->index('tenant_id', 'users_tenant_id_index');
            });
        }

        // Idempotente: rieseguendo la migrazione su un database già
        // aggiornato non cambia niente.
        DB::table('users')->whereNull('tenant_id')->update(['tenant_id' => 'default']);

        /*
         * Gli utenti cliente prendono il tenant della loro azienda.
         *
         * È l'invariante che tiene in piedi l'Area Cliente: se differissero,
         * il cliente entrerebbe in un perimetro dove la sua azienda non
         * esiste e vedrebbe una pagina vuota.
         */
        $this->alignClientUsers();

        $this->addForeignKey();
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'tenant_id')) {
            Schema::table('users', function (Blueprint $table): void {
                if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
                    // L'indice serve alla chiave esterna: va tolto il vincolo
                    // prima dell'indice, altrimenti errno 150.
                    $table->dropForeign('users_tenant_id_foreign');
                }

                $table->dropIndex('users_tenant_id_index');
                $table->dropColumn('tenant_id');
            });
        }

        Schema::dropIfExists('tenants');
    }

    private function ensureDefaultTenant(): void
    {
        $id = (string) config('fianca.default_tenant', 'default');

        if (DB::table('tenants')->where('id', $id)->exists()) {
            return;
        }

        DB::table('tenants')->insert([
            'id' => $id,
            'name' => (string) config('owner_company.display_name', 'Studio'),
            'vat_number' => config('owner_company.vat_number') ?: null,
            'is_active' => true,
            'notes' => 'Studio creato dalla migrazione: raccoglie tutti i dati preesistenti.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function alignClientUsers(): void
    {
        $righe = DB::table('users')
            ->join('clients', 'clients.id', '=', 'users.client_id')
            ->whereNotNull('users.client_id')
            ->select('users.id', 'clients.tenant_id')
            ->get();

        foreach ($righe as $riga) {
            if (blank($riga->tenant_id)) {
                continue;
            }

            DB::table('users')->where('id', $riga->id)->update(['tenant_id' => $riga->tenant_id]);
        }
    }

    private function addForeignKey(): void
    {
        // SQLite non aggiunge vincoli a una tabella esistente senza
        // ricostruirla: in sviluppo si resta senza, e il test di integrità
        // copre il caso.
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        $esiste = DB::selectOne(
            'SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ?',
            ['users', 'users_tenant_id_foreign']
        );

        if ($esiste !== null) {
            return;
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->foreign('tenant_id', 'users_tenant_id_foreign')
                ->references('id')
                ->on('tenants')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
        });
    }
};
