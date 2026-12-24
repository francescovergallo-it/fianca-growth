<?php

namespace Tests\Feature\Drive;

use App\Jobs\ProvisionDriveFolders;
use App\Models\Client;
use App\Models\DriveFolder;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\Project;
use App\Models\User;
use App\Services\Drive\DriveFolderBlueprint;
use App\Services\Drive\DriveFolderProvisioner;
use App\Services\Grants\GrantApplicationService;
use App\Services\Settings\SettingsManager;
use App\Services\Tenancy\TenantRuntime;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * La struttura dell'archivio su Drive.
 *
 * Con Google non si parla: la struttura è un **dato**, quindi il piano si
 * verifica interamente offline. È il motivo per cui `plan()` esiste separato
 * dalla creazione — si può leggere cosa accadrà prima di avere accesso al
 * Drive.
 *
 * Le tre proprietà difese qui:
 *
 * 1. **i percorsi sono quelli attesi.** Un archivio è una convenzione: se
 *    cambia senza che nessuno lo decida, i documenti vecchi e nuovi finiscono
 *    in posti diversi;
 * 2. **non si scrive senza un Drive condiviso.** Creare l'archivio nel Drive
 *    personale di una persona è la situazione da cui si sta uscendo;
 * 3. **non si scrive per sbaglio.** Il comando non tocca niente senza
 *    `--apply`.
 */
class DriveArchiveTest extends TestCase
{
    use RefreshDatabase;

    private const DRIVE_ID = '0AORq5EjEDYtuUk9PVA';

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Rossi S.r.l.',
            'company_size' => 'micro',
            'vat_number' => 'IT 01234567890',
        ]);
    }

    private function provisioner(): DriveFolderProvisioner
    {
        return app(DriveFolderProvisioner::class);
    }

    private function blueprint(): DriveFolderBlueprint
    {
        return app(DriveFolderBlueprint::class);
    }

    private function sharedMode(): void
    {
        config([
            'services.google_drive.shared_drive_id' => self::DRIVE_ID,
            'services.google_drive.impersonated_user' => null,
            'services.google_drive.service_account_credentials' => 'storage/app/private/google/finto.json',
        ]);
        app(TenantRuntime::class)->forTenant('default', fn () => app(SettingsManager::class)
            ->setMany(['studio.drive_client_documents' => true]));
        // Lasciando lo studio la configurazione si riscrive.
        config(['services.google_drive.shared_drive_id' => self::DRIVE_ID]);
    }

    /**
     * @return array<int, string>
     */
    private function paths(array $piano): array
    {
        return array_map(fn (array $r): string => $r['path'], $piano);
    }

    // ------------------------------------------------------------------
    // I percorsi
    // ------------------------------------------------------------------

    /**
     * Il ramo dello studio contiene lo spazio per la modulistica.
     *
     * È l'ingresso da cui, in una fase successiva, si produrranno i moduli
     * compilati: se cambia posizione, cambia anche quella fase.
     */
    public function test_il_ramo_dello_studio_ha_lo_spazio_per_la_modulistica(): void
    {
        $percorsi = $this->paths($this->provisioner()->plan());

        $this->assertContains('00 Studio', $percorsi);
        $this->assertContains('00 Studio/Modulistica per misura', $percorsi);
        $this->assertContains('00 Studio/Modelli documenti', $percorsi);
        $this->assertContains('Clienti', $percorsi);
    }

    public function test_il_ramo_di_un_azienda_e_quello_atteso(): void
    {
        $percorsi = $this->paths($this->provisioner()->plan($this->client));

        $radice = 'Clienti/Rossi S.r.l. — 01234567890';

        foreach ([
            $radice,
            $radice.'/01 Anagrafica e societario',
            $radice.'/01 Anagrafica e societario/Visure',
            $radice.'/01 Anagrafica e societario/Atto costitutivo e statuto',
            $radice.'/01 Anagrafica e societario/Organigramma e processi',
            $radice.'/01 Anagrafica e societario/Deleghe e procure',
            $radice.'/02 Bilanci e fiscale',
            $radice.'/02 Bilanci e fiscale/Dimensione d\'impresa',
            $radice.'/03 DURC e certificazioni',
            $radice.'/04 Metodo 4A',
            $radice.'/05 Pratiche',
            $radice.'/99 Altro',
        ] as $atteso) {
            $this->assertContains($atteso, $percorsi, 'Percorso mancante: '.$atteso);
        }
    }

    /**
     * Il nome della cartella porta la partita IVA, normalizzata.
     *
     * La ragione sociale si scrive in dieci modi e può cambiare, la partita
     * IVA no: chi guarda il Drive senza FIANCA deve poter riconoscere
     * l'azienda, e un `#47` non glielo dice.
     */
    public function test_il_nome_della_cartella_porta_la_partita_iva(): void
    {
        $this->assertSame(
            'Rossi S.r.l. — 01234567890',
            $this->blueprint()->clientFolderName($this->client)
        );
    }

    /**
     * Senza partita IVA si cade sull'id, non su un nome ambiguo.
     *
     * Due aziende possono chiamarsi allo stesso modo: senza un elemento
     * univoco, il provisioning della seconda adotterebbe la cartella della
     * prima e i documenti si mescolerebbero.
     */
    public function test_senza_partita_iva_il_nome_cade_sull_id(): void
    {
        $senza = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Senza Partita IVA',
            'company_size' => 'micro',
        ]);

        $this->assertSame(
            'Senza Partita IVA — #'.$senza->id,
            $this->blueprint()->clientFolderName($senza)
        );
    }

    /**
     * Una barra nel nome non diventa un livello di cartelle.
     *
     * «Rossi / Bianchi Snc» creerebbe altrimenti un percorso ambiguo per
     * chiunque lo legga.
     */
    public function test_una_barra_nel_nome_non_crea_un_livello(): void
    {
        $strano = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Rossi / Bianchi Snc',
            'company_size' => 'micro',
            'vat_number' => '99999999999',
        ]);

        $nome = $this->blueprint()->clientFolderName($strano);

        $this->assertStringNotContainsString('/', $nome);
        $this->assertStringContainsString('99999999999', $nome);
    }

    /**
     * Il ramo di una pratica separa ciò che riceviamo da ciò che produciamo.
     *
     * Mescolati, non si sa più quale versione del modulo è stata inoltrata
     * all'ente.
     */
    public function test_il_ramo_di_una_pratica_separa_ricevuto_e_prodotto(): void
    {
        $application = $this->makeApplication();

        $percorsi = $this->paths($this->provisioner()->plan($this->client, null, $application));

        $pratica = 'Clienti/Rossi S.r.l. — 01234567890/05 Pratiche/PRA-001 — Bando macchinari';

        foreach ([
            $pratica.'/1 Domanda/Ricevuto dal cliente',
            $pratica.'/1 Domanda/Prodotto da FIANCA',
            $pratica.'/2 Concessione',
            $pratica.'/3 Spese/Preventivi',
            $pratica.'/3 Spese/Fatture',
            $pratica.'/3 Spese/Quietanze e pagamenti',
            $pratica.'/4 Rendicontazione/SAL',
            $pratica.'/4 Rendicontazione/Finale',
            $pratica.'/5 Comunicazioni e varianti',
        ] as $atteso) {
            $this->assertContains($atteso, $percorsi, 'Percorso mancante: '.$atteso);
        }
    }

    /**
     * Nessun nome di cartella contiene uno stato della pratica.
     *
     * Lo stato cambia, e cambiarlo significherebbe **spostare** i file:
     * spostandoli su Drive gli id cambiano, quindi l'archivio si romperebbe a
     * ogni avanzamento. Si raggruppa per natura del documento, che non cambia.
     */
    public function test_nessuna_cartella_porta_uno_stato_nel_nome(): void
    {
        $nodi = [
            ...$this->blueprint()->studio(),
            ...$this->blueprint()->client(),
            ...$this->blueprint()->project(),
            ...$this->blueprint()->application(),
        ];

        $vietati = [
            'istruttoria', 'ammessa', 'ammesso', 'respinta', 'approvata',
            'in corso', 'chiusa', 'chiuso', 'aperta', 'sospesa', 'archiviata',
        ];

        foreach ($nodi as $slug => $nodo) {
            $nome = mb_strtolower((string) ($nodo['name'] ?? ''));

            foreach ($vietati as $parola) {
                $this->assertStringNotContainsString(
                    $parola,
                    $nome,
                    sprintf('Il nodo «%s» contiene uno stato nel nome: %s', $slug, $nodo['name'])
                );
            }
        }
    }

    /**
     * I documenti dell'azienda non si ripetono dentro la pratica.
     *
     * La visura vive in «01 Anagrafica/Visure» e nella pratica si mette una
     * scorciatoia: due copie divergono, una scade e l'altra no, e non si sa
     * quale sia stata inoltrata.
     */
    public function test_la_pratica_non_ha_una_cartella_per_le_visure(): void
    {
        $application = $this->makeApplication();

        $nodiPratica = $this->blueprint()->application();

        foreach ($nodiPratica as $nodo) {
            $nome = mb_strtolower((string) ($nodo['name'] ?? ''));

            foreach (['visur', 'statuto', 'bilanc', 'durc'] as $parola) {
                $this->assertStringNotContainsString(
                    $parola,
                    $nome,
                    'La pratica duplica un documento dell\'azienda: '.$nodo['name']
                );
            }
        }
    }

    /**
     * Le quattro A della commessa.
     */
    public function test_la_commessa_ha_le_quattro_fasi(): void
    {
        $project = Project::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'name' => 'Commessa di prova',
            'current_phase' => 'analisi',
            'status' => 'active',
        ]);

        $percorsi = $this->paths($this->provisioner()->plan($this->client, $project));

        $commessa = 'Clienti/Rossi S.r.l. — 01234567890/04 Metodo 4A/Commessa di prova';

        foreach (['1 Ascolto', '2 Analisi', '3 Azioni', '4 Assistenza'] as $fase) {
            $this->assertContains($commessa.'/'.$fase, $percorsi);
        }
    }

    /**
     * Ogni nodo ha un genitore che esiste.
     *
     * Un refuso nello slug di un genitore produrrebbe una cartella appesa alla
     * radice del Drive invece che al suo posto, e nessuno lo noterebbe finché
     * non va a cercarla.
     */
    public function test_ogni_nodo_ha_un_genitore_valido(): void
    {
        $tutti = [
            ...array_keys($this->blueprint()->studio()),
            ...array_keys($this->blueprint()->client()),
            ...array_keys($this->blueprint()->project()),
            ...array_keys($this->blueprint()->application()),
        ];

        $gruppi = [
            $this->blueprint()->studio(),
            $this->blueprint()->client(),
            $this->blueprint()->project(),
            $this->blueprint()->application(),
        ];

        foreach ($gruppi as $gruppo) {
            foreach ($gruppo as $slug => $nodo) {
                if ($nodo['parent'] === null) {
                    continue;
                }

                $this->assertContains(
                    $nodo['parent'],
                    $tutti,
                    sprintf('Il nodo «%s» punta a un genitore inesistente: %s', $slug, $nodo['parent'])
                );
            }
        }
    }

    // ------------------------------------------------------------------
    // Non si scrive per sbaglio
    // ------------------------------------------------------------------

    /**
     * Senza un Drive condiviso non si crea niente.
     *
     * Creare l'archivio nel Drive personale di una persona renderebbe il
     * passaggio al Drive condiviso più costoso invece di meno: ci sarebbero
     * anche le cartelle da spostare, non solo i file.
     */
    public function test_senza_drive_condiviso_non_si_crea_niente(): void
    {
        config(['services.google_drive.shared_drive_id' => null]);

        $provisioner = $this->provisioner();

        $this->assertFalse($provisioner->isReady());
        $this->assertStringContainsString(
            'GOOGLE_DRIVE_SHARED_DRIVE_ID',
            (string) $provisioner->readinessProblem()
        );

        $this->expectException(\RuntimeException::class);
        $provisioner->ensureForClient($this->client);
    }

    public function test_il_comando_non_scrive_senza_apply(): void
    {
        $this->sharedMode();

        $esito = Artisan::call('fianca:drive-provision', ['--client' => (string) $this->client->id]);
        $output = Artisan::output();

        $this->assertSame(0, $esito);
        $this->assertStringContainsString('nessuna cartella viene creata', $output);
        $this->assertStringContainsString('Rossi S.r.l. — 01234567890', $output);
        $this->assertStringContainsString('aggiungi --apply', $output);

        // Niente è stato registrato: la prova a vuoto non scrive nemmeno a
        // database.
        $this->assertSame(0, DriveFolder::query()->count());
    }

    /**
     * La prova a vuoto funziona anche senza accesso a Drive.
     *
     * È il punto: si legge la struttura prima di aver aggiunto il service
     * account al Drive condiviso, quindi prima di poter sbagliare.
     */
    public function test_la_prova_a_vuoto_funziona_senza_accesso(): void
    {
        config([
            'services.google_drive.shared_drive_id' => null,
            'services.google_drive.service_account_credentials' => null,
        ]);

        $esito = Artisan::call('fianca:drive-provision', ['--client' => (string) $this->client->id]);
        $output = Artisan::output();

        $this->assertSame(0, $esito);
        $this->assertStringContainsString('Rossi S.r.l.', $output);
        // E dice cosa manca per creare davvero.
        $this->assertStringContainsString('GOOGLE_DRIVE_SHARED_DRIVE_ID', $output);
    }

    public function test_il_comando_con_apply_si_ferma_se_non_e_pronto(): void
    {
        config(['services.google_drive.shared_drive_id' => null]);

        $esito = Artisan::call('fianca:drive-provision', [
            '--client' => (string) $this->client->id,
            '--apply' => true,
        ]);

        $this->assertSame(1, $esito);
        $this->assertSame(0, DriveFolder::query()->count());
    }

    public function test_un_azienda_inesistente_e_un_errore(): void
    {
        $esito = Artisan::call('fianca:drive-provision', ['--client' => '999999']);

        $this->assertSame(1, $esito);
        $this->assertStringContainsString('Nessuna azienda trovata', Artisan::output());
    }

    /**
     * L'azienda si trova anche per partita IVA.
     *
     * In un elenco di cinquanta clienti nessuno ricorda gli id, e la partita
     * IVA è quello che si ha sotto mano.
     */
    public function test_l_azienda_si_trova_per_partita_iva(): void
    {
        $this->sharedMode();

        Artisan::call('fianca:drive-provision', ['--client' => '01234567890']);

        $this->assertStringContainsString('Rossi S.r.l.', Artisan::output());
    }

    // ------------------------------------------------------------------
    // L'accodamento alla creazione
    // ------------------------------------------------------------------

    /**
     * Un'azienda nuova accoda la creazione dell'archivio.
     */
    public function test_un_azienda_nuova_accoda_l_archivio(): void
    {
        $this->sharedMode();
        Queue::fake();

        $admin = User::factory()->admin()->create(['must_change_password' => false]);

        $this->actingAs($admin)->post(route('clients.store'), [
            'company_name' => 'Nuova Azienda Srl',
            'company_size' => 'micro',
        ])->assertRedirect();

        Queue::assertPushed(
            ProvisionDriveFolders::class,
            fn (ProvisionDriveFolders $job): bool => $job->target === ProvisionDriveFolders::TARGET_CLIENT
        );
    }

    public function test_una_pratica_nuova_accoda_l_archivio(): void
    {
        $this->sharedMode();
        Queue::fake();

        app(TenantRuntime::class)->forTenant('default', fn () => $this->makeApplication());

        Queue::assertPushed(
            ProvisionDriveFolders::class,
            fn (ProvisionDriveFolders $job): bool => $job->target === ProvisionDriveFolders::TARGET_APPLICATION
        );
    }

    /**
     * Senza Drive condiviso non si accoda nulla.
     *
     * Una coda piena di job che non fanno niente nasconde quelli che contano.
     */
    public function test_senza_drive_condiviso_non_si_accoda_nulla(): void
    {
        config(['services.google_drive.shared_drive_id' => null]);
        Queue::fake();

        $this->makeApplication();

        Queue::assertNotPushed(ProvisionDriveFolders::class);
    }

    /**
     * Il job su un record cancellato non solleva.
     */
    public function test_il_job_su_un_record_cancellato_non_solleva(): void
    {
        $this->sharedMode();

        app()->call([new ProvisionDriveFolders(ProvisionDriveFolders::TARGET_CLIENT, 999999), 'handle']);

        $this->assertSame(0, DriveFolder::query()->count());
    }

    /**
     * Un errore del job non si propaga.
     *
     * Se le cartelle non si creano il record resta valido, e la struttura si
     * rifà con il comando, che è idempotente. Far fallire il job in loop su un
     * Drive mal configurato produrrebbe solo rumore.
     */
    public function test_un_errore_del_job_non_si_propaga(): void
    {
        $this->sharedMode();

        // Credenziali inesistenti: il provisioner solleva, il job no.
        config(['services.google_drive.service_account_credentials' => 'niente/di/reale.json']);

        app()->call([new ProvisionDriveFolders(ProvisionDriveFolders::TARGET_CLIENT, $this->client->id), 'handle']);

        $this->assertSame(0, DriveFolder::query()->count());
    }

    // ------------------------------------------------------------------
    // Idempotenza a database
    // ------------------------------------------------------------------

    /**
     * Due righe per lo stesso nodo non si possono inserire.
     *
     * È il vincolo che impedisce a due provisioning in parallelo di registrare
     * due cartelle per lo stesso posto.
     */
    public function test_il_vincolo_impedisce_due_righe_per_lo_stesso_nodo(): void
    {
        $comune = [
            'owner_type' => $this->client->getMorphClass(),
            'owner_id' => $this->client->id,
            'node' => DriveFolderBlueprint::CLIENT_VISURE,
        ];

        DriveFolder::query()->create([...$comune, 'drive_folder_id' => 'a', 'name' => 'Visure']);

        $this->expectException(UniqueConstraintViolationException::class);

        DriveFolder::query()->create([...$comune, 'drive_folder_id' => 'b', 'name' => 'Visure']);
    }

    /**
     * I nodi dello studio sono vincolati come gli altri.
     *
     * Hanno `owner_id = 0` e non NULL proprio per questo: in SQLite come in
     * MariaDB un indice unico ammette più NULL, quindi con una chiave
     * nullabile «00 Studio» si potrebbe registrare due volte.
     */
    public function test_anche_i_nodi_dello_studio_sono_vincolati(): void
    {
        $comune = [
            'owner_type' => DriveFolderBlueprint::OWNER_STUDIO,
            'owner_id' => 0,
            'node' => DriveFolderBlueprint::STUDIO_ROOT,
        ];

        DriveFolder::query()->create([...$comune, 'drive_folder_id' => 'a', 'name' => '00 Studio']);

        $this->expectException(UniqueConstraintViolationException::class);

        DriveFolder::query()->create([...$comune, 'drive_folder_id' => 'b', 'name' => '00 Studio']);
    }

    /**
     * Un nodo già registrato compare come tale nella prova a vuoto.
     */
    public function test_un_nodo_registrato_non_risulta_da_creare(): void
    {
        DriveFolder::query()->create([
            'owner_type' => DriveFolderBlueprint::OWNER_STUDIO,
            'owner_id' => 0,
            'node' => DriveFolderBlueprint::STUDIO_ROOT,
            'drive_folder_id' => 'cartella-studio',
            'name' => '00 Studio',
        ]);

        $piano = $this->provisioner()->plan();

        $riga = collect($piano)->firstWhere('node', DriveFolderBlueprint::STUDIO_ROOT);

        $this->assertTrue($riga['exists']);
    }

    private function makeApplication(): GrantApplication
    {
        $admin = User::factory()->admin()->create(['must_change_password' => false]);
        $program = GrantProgram::factory()->create(['name' => 'Bando macchinari']);

        return app(GrantApplicationService::class)->create([
            'client_id' => $this->client->id,
            'grant_program_id' => $program->id,
            'code' => 'PRA-001',
            'planned_investment_amount' => 50000,
        ], $admin)->refresh();
    }
}
