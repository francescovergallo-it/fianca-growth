<?php

namespace Tests\Feature\Security;

use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\Concerns\BelongsToTenant;
use App\Models\DocumentType;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\Project;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Settings\SettingsApplier;
use App\Services\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * L'isolamento fra studi.
 *
 * Due meccanismi, e il secondo conta quanto il primo: il filtro in lettura e
 * il **timbro** in scrittura. Un filtro corretto su righe timbrate male non
 * isola niente — la riga dello studio 2 archiviata come `default` sparisce per
 * il suo proprietario e compare a chi non c'entra.
 *
 * Il test che vale più degli altri è
 * `ogni_tabella_con_tenant_id_e_coperta_dal_trait`: enumera le tabelle e
 * fallisce quando una colonna `tenant_id` esiste su un modello che non filtra.
 * Senza, una tabella nuova nasce senza isolamento e nessuno se ne accorge,
 * perché in un'installazione a uno studio solo non cambia nulla.
 */
class TenantIsolationTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $studioA;

    private Tenant $studioB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        config(['fianca.tenancy_enforced' => true]);

        $this->studioA = Tenant::query()->create(['id' => 'studio-a', 'name' => 'Studio A']);
        $this->studioB = Tenant::query()->create(['id' => 'studio-b', 'name' => 'Studio B']);
    }

    private function makeClient(string $tenant, string $name): Client
    {
        return Client::withoutTenancy()->create([
            'tenant_id' => $tenant,
            'company_name' => $name,
            'company_size' => 'micro',
        ]);
    }

    private function actAsAdminOf(Tenant $tenant): User
    {
        $user = User::factory()->admin()->create(['tenant_id' => $tenant->id]);

        app(TenantContext::class)->forget();
        $this->actingAs($user);

        return $user;
    }

    // ------------------------------------------------------------------
    // Lettura
    // ------------------------------------------------------------------

    public function test_un_admin_vede_solo_le_aziende_del_suo_studio(): void
    {
        $this->makeClient('studio-a', 'Azienda A');
        $this->makeClient('studio-b', 'Azienda B');

        $this->actAsAdminOf($this->studioA);

        $this->assertSame(1, Client::query()->count());
        $this->assertSame('Azienda A', Client::query()->first()->company_name);
    }

    public function test_l_azienda_di_un_altro_studio_da_404_non_403(): void
    {
        $altrui = $this->makeClient('studio-b', 'Azienda B');

        $this->actAsAdminOf($this->studioA);

        /*
         * 404 e non 403, e la differenza non è estetica: un 403 confermerebbe
         * che quell'id esiste. Con il filtro nella query la riga non esiste
         * affatto, e la risposta non dice niente a chi va a tentativi.
         */
        $this->get(route('clients.show', $altrui->id))->assertNotFound();
    }

    public function test_il_superadmin_attraversa_gli_studi(): void
    {
        $this->makeClient('studio-a', 'Azienda A');
        $this->makeClient('studio-b', 'Azienda B');

        $superadmin = User::factory()->superadmin()->create(['tenant_id' => 'studio-a']);

        app(TenantContext::class)->forget();
        $this->actingAs($superadmin);

        $this->assertSame(2, Client::query()->count());
    }

    public function test_fuori_da_una_richiesta_non_si_filtra(): void
    {
        $this->makeClient('studio-a', 'Azienda A');
        $this->makeClient('studio-b', 'Azienda B');

        app(TenantContext::class)->forget();

        /*
         * Nessun utente autenticato: comandi pianificati e job in coda.
         *
         * Devono attraversare tutti gli studi. L'alternativa — filtrare sul
         * tenant di default — farebbe sparire in silenzio i dati di tutti gli
         * altri studi da ogni comando notturno, e un comando che gira senza
         * errori su metà dei dati non si nota.
         */
        $this->assertNull(app(TenantContext::class)->tenantId());
        $this->assertSame(2, Client::query()->count());
    }

    public function test_il_filtro_regge_se_il_contesto_viene_risolto_prima_dell_accesso(): void
    {
        $this->makeClient('studio-a', 'Azienda A');
        $this->makeClient('studio-b', 'Azienda B');

        $utente = User::factory()->admin()->create(['tenant_id' => 'studio-a']);

        /*
         * Questa riga riproduce l'ordine reale di una richiesta web.
         *
         * La configurazione per studio viene riversata all'avvio
         * dell'applicazione, **prima** che la richiesta risolva
         * l'autenticazione: a quel punto non c'e' nessun utente. Se quel
         * risultato finisse in cache, per tutto il resto della richiesta il
         * tenant corrente resterebbe null — e con tenant null il filtro non si
         * applica: isolamento spento su ogni richiesta web, senza che nessun
         * test con `forget()` esplicito se ne accorga.
         */
        app(SettingsApplier::class)->apply();

        // Nessun forget(): e' il punto del test.
        $this->actingAs($utente);

        $this->assertSame('studio-a', app(TenantContext::class)->tenantId());
        $this->assertSame(1, Client::query()->count());
    }

    public function test_run_as_vincola_anche_la_console(): void
    {
        $this->makeClient('studio-a', 'Azienda A');
        $this->makeClient('studio-b', 'Azienda B');

        app(TenantContext::class)->forget();

        $conteggio = app(TenantContext::class)->runAs('studio-b', fn (): int => Client::query()->count());

        $this->assertSame(1, $conteggio);

        // Fuori dal blocco il vincolo è caduto.
        $this->assertSame(2, Client::query()->count());
    }

    public function test_run_as_rilascia_il_contesto_anche_se_il_blocco_solleva(): void
    {
        app(TenantContext::class)->forget();

        try {
            app(TenantContext::class)->runAs('studio-b', function (): void {
                throw new \RuntimeException('errore dentro il blocco');
            });
        } catch (\RuntimeException) {
            // atteso
        }

        /*
         * Senza il `finally`, un'eccezione lascerebbe il contesto forzato
         * acceso per tutto il resto del processo: in un worker di coda vuol
         * dire i job successivi scritti sullo studio sbagliato.
         */
        $this->assertNull(app(TenantContext::class)->tenantId());
    }

    // ------------------------------------------------------------------
    // Scrittura: il timbro
    // ------------------------------------------------------------------

    public function test_una_riga_creata_in_una_richiesta_prende_il_tenant_dell_utente(): void
    {
        $this->actAsAdminOf($this->studioB);

        $client = Client::query()->create([
            'company_name' => 'Nata nello studio B',
            'company_size' => 'micro',
        ]);

        $this->assertSame('studio-b', $client->refresh()->tenant_id);
    }

    public function test_una_riga_creata_in_un_job_risale_al_tenant_dal_genitore(): void
    {
        $cliente = $this->makeClient('studio-b', 'Azienda B');
        $tipo = DocumentType::factory()->create(['code' => 'visura_test']);

        app(TenantContext::class)->forget();

        /*
         * Nessun utente autenticato, come in un job.
         *
         * È il caso che il timbro dal genitore esiste per salvare: senza, il
         * documento di un cliente dello studio B nascerebbe su `default` e
         * sparirebbe per il suo proprietario. Il danno si vedrebbe mesi dopo
         * come «mancano dei documenti», sul cliente di un altro studio.
         */
        $documento = ClientDocument::query()->create([
            'client_id' => $cliente->id,
            'document_type_id' => $tipo->id,
            'title' => 'Visura 2026',
            'disk' => 'local',
            'path' => 'test/visura.pdf',
            'original_filename' => 'visura.pdf',
        ]);

        $this->assertSame('studio-b', $documento->refresh()->tenant_id);
    }

    public function test_il_timbro_risale_anche_dalla_pratica_e_dal_progetto(): void
    {
        $cliente = $this->makeClient('studio-b', 'Azienda B');
        $programma = GrantProgram::query()->create(['name' => 'Bando di prova']);

        app(TenantContext::class)->forget();

        $progetto = Project::query()->create([
            'client_id' => $cliente->id,
            'name' => 'Progetto B',
        ]);

        $this->assertSame('studio-b', $progetto->refresh()->tenant_id);

        $pratica = GrantApplication::query()->create([
            'client_id' => $cliente->id,
            'grant_program_id' => $programma->id,
            'code' => 'PRT-TEST-1',
            'status' => 'in_preparazione',
        ]);

        $this->assertSame('studio-b', $pratica->refresh()->tenant_id);

        $fornitore = Supplier::query()->create([
            'client_id' => $cliente->id,
            'name' => 'Fornitore B',
        ]);

        $this->assertSame('studio-b', $fornitore->refresh()->tenant_id);
    }

    public function test_un_tenant_passato_a_mano_vince_sempre(): void
    {
        $this->actAsAdminOf($this->studioA);

        $client = Client::withoutTenancy()->create([
            'tenant_id' => 'studio-b',
            'company_name' => 'Assegnata a mano',
            'company_size' => 'micro',
        ]);

        $this->assertSame('studio-b', $client->refresh()->tenant_id);
    }

    // ------------------------------------------------------------------
    // Utenti
    // ------------------------------------------------------------------

    public function test_un_utente_cliente_prende_il_tenant_della_sua_azienda(): void
    {
        $cliente = $this->makeClient('studio-b', 'Azienda B');
        $admin = $this->actAsAdminOf($this->studioB);

        $this->post(route('users.store'), [
            'name' => 'Utente cliente',
            'email' => 'cliente@example.test',
            'password' => 'Password-molto-lunga-1',
            'role' => 'client',
            'client_id' => $cliente->id,
        ])->assertRedirect(route('users.index'));

        $nuovo = User::query()->where('email', 'cliente@example.test')->firstOrFail();

        // Se differissero, il cliente entrerebbe in un perimetro dove la sua
        // azienda non esiste e vedrebbe una pagina vuota.
        $this->assertSame('studio-b', $nuovo->tenant_id);
        $this->assertSame($admin->tenant_id, $nuovo->tenant_id);
    }

    public function test_un_collega_creato_da_un_admin_nasce_nel_suo_studio(): void
    {
        $this->actAsAdminOf($this->studioB);

        $this->post(route('users.store'), [
            'name' => 'Collega',
            'email' => 'collega@example.test',
            'password' => 'Password-molto-lunga-1',
            'role' => 'editor',
        ])->assertRedirect(route('users.index'));

        $this->assertSame(
            'studio-b',
            User::query()->where('email', 'collega@example.test')->value('tenant_id')
        );
    }

    // ------------------------------------------------------------------
    // Studio sospeso
    // ------------------------------------------------------------------

    public function test_uno_studio_sospeso_non_entra(): void
    {
        $this->studioB->update(['is_active' => false]);

        $user = User::factory()->admin()->create(['tenant_id' => 'studio-b']);

        app(TenantContext::class)->forget();

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertRedirect(route('login'));

        // Fa logout invece di rimbalzare a ogni pagina: una sessione aperta
        // che rimbalza lascia l'utente a chiedersi se è dentro o fuori.
        $this->assertGuest();
    }

    public function test_il_superadmin_entra_anche_in_uno_studio_sospeso(): void
    {
        $this->studioB->update(['is_active' => false]);

        $superadmin = User::factory()->superadmin()->create(['tenant_id' => 'studio-b']);

        app(TenantContext::class)->forget();

        // Altrimenti riattivarlo richiederebbe un accesso al database.
        $this->actingAs($superadmin)
            ->get(route('dashboard'))
            ->assertOk();
    }

    // ------------------------------------------------------------------
    // Integrità strutturale
    // ------------------------------------------------------------------

    public function test_ogni_tabella_con_tenant_id_e_coperta_dal_trait(): void
    {
        $modelli = collect(glob(app_path('Models/*.php')))
            ->map(fn (string $path): string => 'App\\Models\\'.basename($path, '.php'))
            ->filter(fn (string $class): bool => class_exists($class)
                && is_subclass_of($class, Model::class))
            ->mapWithKeys(function (string $class): array {
                $model = new $class;

                return [$model->getTable() => $class];
            });

        $scoperte = [];

        foreach ($modelli as $tabella => $class) {
            if (! DB::getSchemaBuilder()->hasColumn($tabella, 'tenant_id')) {
                continue;
            }

            /*
             * Le eccezioni, dichiarate.
             *
             * `tenants` definisce il tenant: filtrarla per tenant sarebbe
             * circolare. `app_settings` risolve a mano due scope - lo studio
             * e la piattaforma (`'*'`) - e un global scope sullo studio
             * nasconderebbe proprio le righe di riserva, cioe' la
             * configurazione in vigore.
             *
             * `normative_references` ha le norme comuni (`'*'`) accanto a
             * quelle aggiunte da uno studio: il trait nasconderebbe le comuni.
             * Si legge con `availableTo()`, provato in ComplianceNormsTest.
             *
             * `document_types` ha i tipi comuni (`'*'`) accanto a quelli
             * aggiunti da uno studio: ha un suo filtro globale che tiene
             * entrambi, provato in GrantDocumentPhasesTest.
             *
             * Sono elencate qui e non tolte dal controllo: cosi' aggiungerne
             * un'altra richiede di scrivere perche'.
             */
            if (in_array($tabella, ['tenants', 'app_settings', 'normative_references', 'document_types'], true)) {
                continue;
            }

            if (! in_array(BelongsToTenant::class, class_uses_recursive($class), true)) {
                $scoperte[] = sprintf('%s (%s)', $class, $tabella);
            }
        }

        $this->assertSame([], $scoperte, implode("\n", [
            'Questi modelli hanno la colonna tenant_id ma non il trait BelongsToTenant:',
            'le loro query non sono filtrate per studio, e in un\'installazione a uno',
            'studio solo la cosa non si nota.',
            ...$scoperte,
        ]));
    }

    public function test_il_comando_di_controllo_trova_i_tenant_orfani(): void
    {
        $this->makeClient('studio-inesistente', 'Azienda fantasma');

        /*
         * La chiave esterna sta solo su `users`: sulle altre ventisei tabelle
         * un tenant orfano non viene rifiutato dal database, e una riga con un
         * tenant inesistente scompare senza errori — il filtro non la trova e
         * nessuno la cerca.
         */
        $this->artisan('fianca:tenants', ['--check' => true])->assertFailed();

        Tenant::query()->create(['id' => 'studio-inesistente', 'name' => 'Recuperato']);

        $this->artisan('fianca:tenants', ['--check' => true])->assertSuccessful();
    }
}
