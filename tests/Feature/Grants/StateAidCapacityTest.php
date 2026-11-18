<?php

namespace Tests\Feature\Grants;

use App\Enums\AidScheme;
use App\Enums\GrantApplicationStatus as Status;
use App\Models\Client;
use App\Models\ClientStateAid;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\User;
use App\Services\Grants\GrantApplicationService;
use App\Services\Grants\StateAidLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Capienza degli aiuti: registro automatico e prospettiva.
 *
 * Il buco che si chiude
 * ---------------------
 * Il plafond de minimis c'era già — massimali per settore su 36 mesi mobili,
 * avvisi all'80% — ma il registro si **riempiva a mano**: una pratica concessa
 * dalla piattaforma non consumava la capienza. Chi guardava la scheda vedeva
 * capienza che non c'era, e l'errore emergeva dal diniego.
 *
 * Le quattro proprietà difese qui:
 *
 * 1. **una pratica concessa consuma il plafond**, da sé;
 * 2. **una concessione che viene meno libera il plafond**: lasciare la riga
 *    consumerebbe capienza per un aiuto che non c'è;
 * 3. **solo il de minimis consuma quel plafond**: un bando in esenzione
 *    registrato là farebbe risultare esaurita una capienza intatta;
 * 4. **la capienza prospettica**: con le domande in corso, ci sta? È la
 *    domanda vera, e a mano nessuno la rifà ogni volta.
 */
class StateAidCapacityTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        config([
            'finanza.de_minimis.period_months' => 36,
            'finanza.de_minimis.ceilings' => [
                'general' => 300000,
                'agriculture' => 50000,
            ],
            'finanza.de_minimis.warning_threshold_percent' => 80,
        ]);

        $this->admin = User::factory()->admin()->create(['must_change_password' => false]);

        $this->client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Rossi S.r.l.',
            'company_size' => 'micro',
        ]);
    }

    private function ledger(): StateAidLedger
    {
        return app(StateAidLedger::class);
    }

    private function program(
        string $nome,
        AidScheme $regime = AidScheme::DeMinimis,
        ?string $settore = 'general',
    ): GrantProgram {
        return GrantProgram::factory()->create([
            'name' => $nome,
            'aid_scheme' => $regime,
            'de_minimis_sector' => $settore,
            'funding_entity' => 'Regione Puglia',
        ]);
    }

    private function application(
        GrantProgram $program,
        string $codice,
        ?float $richiesto = null,
    ): GrantApplication {
        return app(GrantApplicationService::class)->create([
            'client_id' => $this->client->id,
            'grant_program_id' => $program->id,
            'code' => $codice,
            'planned_investment_amount' => 200000,
            'requested_aid_amount' => $richiesto,
        ], $this->admin)->refresh();
    }

    /**
     * Porta la pratica a concessa con un importo.
     *
     * Gli stati intermedi si impostano direttamente: il percorso
     * Richiesta -> Valutazione -> Preparazione -> Presentata ha i suoi
     * requisiti (documenti, date) che non riguardano la capienza. L'ultimo
     * passaggio invece e' una transizione VERA, perche' e' quello che deve
     * far scattare la registrazione dell'aiuto.
     */
    private function grant(GrantApplication $application, float $importo): GrantApplication
    {
        $application->forceFill([
            'status' => Status::Presentata->value,
            'granted_aid_amount' => $importo,
            'granted_at' => Carbon::today(),
        ])->save();

        return app(GrantApplicationService::class)
            ->transition($application->refresh(), Status::Ammessa, $this->admin);
    }

    // ------------------------------------------------------------------
    // La registrazione automatica
    // ------------------------------------------------------------------

    /**
     * Una pratica concessa consuma il plafond, da sé.
     *
     * È il buco che questa fase chiude: prima il registro si riempiva a mano.
     */
    public function test_una_pratica_concessa_consuma_il_plafond(): void
    {
        $application = $this->application($this->program('Bando macchinari'), 'PRA-001');

        $this->grant($application, 80000);

        $aiuto = ClientStateAid::query()
            ->where('grant_application_id', $application->id)
            ->firstOrFail();

        $this->assertSame(80000.0, (float) $aiuto->amount);
        $this->assertSame(AidScheme::DeMinimis, $aiuto->aid_scheme);
        $this->assertSame('general', $aiuto->de_minimis_sector);
        $this->assertSame(ClientStateAid::SOURCE_APPLICATION, $aiuto->source);
        $this->assertSame('Bando macchinari', $aiuto->measure_name);
        $this->assertSame('Regione Puglia', $aiuto->authority);

        // E il plafond lo vede.
        $capienza = $this->ledger()->capacity($this->client);
        $this->assertSame(80000.0, $capienza['sectors']['general']['used']);
    }

    /**
     * Si registra UNA riga per pratica, anche su più transizioni.
     *
     * Ogni avanzamento riallinea il registro: senza idempotenza, una pratica
     * che passa da ammessa a in realizzazione a erogata consumerebbe il
     * plafond tre volte.
     */
    public function test_piu_transizioni_non_moltiplicano_l_aiuto(): void
    {
        $application = $this->application($this->program('Bando macchinari'), 'PRA-001');

        $application = $this->grant($application, 80000);

        $service = app(GrantApplicationService::class);
        $application = $service->transition($application, Status::InRealizzazione, $this->admin);
        $service->transition($application, Status::SalInCorso, $this->admin);

        $this->assertSame(1, ClientStateAid::query()->count());
        $this->assertSame(
            80000.0,
            $this->ledger()->capacity($this->client)['sectors']['general']['used']
        );
    }

    /**
     * Una concessione che viene meno libera il plafond.
     *
     * Lasciare la riga consumerebbe capienza per un aiuto che non c'è, e
     * l'azienda risulterebbe non capiente a torto: il danno è lo stesso
     * dell'errore opposto, solo nella direzione che fa perdere occasioni.
     */
    public function test_una_rinuncia_libera_il_plafond(): void
    {
        $application = $this->application($this->program('Bando macchinari'), 'PRA-001');
        $application = $this->grant($application, 80000);

        $this->assertSame(1, ClientStateAid::query()->count());

        app(GrantApplicationService::class)
            ->transition($application, Status::Rinunciata, $this->admin);

        $this->assertSame(0, ClientStateAid::query()->count());
        $this->assertSame(
            0.0,
            $this->ledger()->capacity($this->client)['sectors']['general']['used']
        );
    }

    /**
     * Un bando in esenzione NON consuma il plafond de minimis.
     *
     * Registrarlo là farebbe risultare esaurita una capienza intatta, e si
     * rinuncerebbe a domande presentabili.
     */
    public function test_un_bando_in_esenzione_non_consuma_il_plafond(): void
    {
        $application = $this->application(
            $this->program('Bando in esenzione', AidScheme::Exemption, null),
            'PRA-ESE'
        );

        $this->grant($application, 500000);

        $this->assertSame(0, ClientStateAid::query()->count());
        $this->assertSame(
            0.0,
            $this->ledger()->capacity($this->client)['sectors']['general']['used']
        );
    }

    /**
     * Una concessione senza importo non registra zero.
     *
     * Una riga da zero euro comparirebbe nel registro come un aiuto ricevuto
     * e non cambierebbe il conteggio: solo rumore su una pagina che serve a
     * decidere.
     */
    public function test_una_concessione_senza_importo_non_registra_niente(): void
    {
        $application = $this->application($this->program('Bando macchinari'), 'PRA-001');

        // Zero e non null: la transizione pretende un importo, e zero e' il
        // caso di una concessione formale senza contributo.
        $this->grant($application, 0.0);

        $this->assertSame(0, ClientStateAid::query()->count());
    }

    /**
     * L'importo si aggiorna se la concessione cambia.
     */
    public function test_l_importo_si_aggiorna(): void
    {
        $application = $this->application($this->program('Bando macchinari'), 'PRA-001');
        $application = $this->grant($application, 80000);

        $application->forceFill(['granted_aid_amount' => 95000])->save();
        $this->ledger()->syncFromApplication($application->refresh(), $this->admin);

        $this->assertSame(1, ClientStateAid::query()->count());
        $this->assertSame(
            95000.0,
            (float) ClientStateAid::query()->firstOrFail()->amount
        );
    }

    /**
     * Le righe dichiarate a mano non vengono toccate.
     *
     * Il registro contiene anche aiuti di altri enti, letti dal RNA o
     * dichiarati dal cliente: il riallineamento automatico riguarda solo le
     * righe che ha creato lui.
     */
    public function test_le_righe_a_mano_non_vengono_toccate(): void
    {
        $manuale = ClientStateAid::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'authority' => 'Altro ente',
            'measure_name' => 'Aiuto dichiarato dal cliente',
            'aid_scheme' => AidScheme::DeMinimis,
            'de_minimis_sector' => 'general',
            'granted_at' => Carbon::today()->subMonths(6),
            'amount' => 50000,
            'source' => ClientStateAid::SOURCE_MANUAL,
        ]);

        $application = $this->application($this->program('Bando macchinari'), 'PRA-001');
        $application = $this->grant($application, 80000);

        app(GrantApplicationService::class)
            ->transition($application, Status::Rinunciata, $this->admin);

        // La riga automatica è sparita, quella a mano no.
        $this->assertSame(1, ClientStateAid::query()->count());
        $this->assertSame($manuale->id, ClientStateAid::query()->firstOrFail()->id);
    }

    // ------------------------------------------------------------------
    // Il settore
    // ------------------------------------------------------------------

    /**
     * Il settore del bando determina quale plafond si consuma.
     *
     * I massimali differiscono di un ordine di grandezza: un contributo
     * agricolo scalato dal plafond generale farebbe risultare capiente
     * un'azienda che non lo è.
     */
    public function test_il_settore_del_bando_determina_il_plafond(): void
    {
        $application = $this->application(
            $this->program('Bando agricolo', AidScheme::DeMinimis, 'agriculture'),
            'PRA-AGR'
        );

        $this->grant($application, 45000);

        $capienza = $this->ledger()->capacity($this->client);

        $this->assertSame(45000.0, $capienza['sectors']['agriculture']['used']);
        $this->assertSame(0.0, $capienza['sectors']['general']['used']);

        /*
         * 45.000 su 50.000 e' il 90%: plafond quasi esaurito.
         *
         * Lo stesso importo sul plafond generale (300.000) sarebbe il 15% e
         * non direbbe niente: e' il motivo per cui il settore deve essere
         * giusto.
         */
        $this->assertSame(90.0, $capienza['sectors']['agriculture']['used_percent']);
        $this->assertTrue($capienza['sectors']['agriculture']['near_ceiling']);
        $this->assertFalse($capienza['sectors']['general']['near_ceiling']);
    }

    /**
     * Senza settore dichiarato si assume il generale, E SI DICHIARA.
     *
     * Assegnarlo d'ufficio in silenzio nasconderebbe l'assunzione dentro un
     * numero che sembra certo.
     */
    public function test_il_settore_assunto_viene_dichiarato(): void
    {
        $application = $this->application(
            $this->program('Bando senza settore', AidScheme::DeMinimis, null),
            'PRA-001'
        );

        $this->grant($application, 50000);

        $capienza = $this->ledger()->capacity($this->client);

        $this->assertSame(50000.0, $capienza['sectors']['general']['used']);
        $this->assertSame(1, $capienza['assumed_sector_count']);
    }

    /**
     * Un settore non configurato nei massimali ricade sul generale.
     *
     * Meglio il generale dichiarato che un plafond da zero euro, che farebbe
     * risultare qualunque aiuto come superamento.
     */
    public function test_un_settore_sconosciuto_ricade_sul_generale(): void
    {
        $application = $this->application(
            $this->program('Bando strano', AidScheme::DeMinimis, 'settore_inventato'),
            'PRA-001'
        );

        $this->assertSame('general', $this->ledger()->sectorFor($application));
    }

    // ------------------------------------------------------------------
    // La capienza prospettica
    // ------------------------------------------------------------------

    /**
     * Le domande in corso contano nella prospettiva.
     *
     * È la domanda vera: «se concedono anche queste, ci sta?». Con 300.000 di
     * plafond, 120.000 usati e due domande da 150.000 e 90.000, concederle
     * entrambe sfora di 60.000 — un calcolo che a mano nessuno rifà ogni
     * volta.
     */
    public function test_la_capienza_prospettica_conta_le_domande_in_corso(): void
    {
        $program = $this->program('Bando macchinari');

        $concessa = $this->application($program, 'PRA-CONCESSA');
        $this->grant($concessa, 120000);

        $this->application($program, 'PRA-A', 150000);
        $this->application($program, 'PRA-B', 90000);

        $settore = $this->ledger()->capacity($this->client)['sectors']['general'];

        $this->assertSame(120000.0, $settore['used']);
        $this->assertSame(240000.0, $settore['pending_amount']);
        $this->assertSame(2, $settore['pending_count']);
        $this->assertSame(360000.0, $settore['projected']);
        $this->assertSame(60000.0, $settore['projected_overflow']);
        $this->assertSame(0.0, $settore['projected_remaining']);

        // Il plafond di oggi NON è superato: è la prospettiva che lo sarebbe.
        $this->assertFalse($settore['exceeded']);
    }

    public function test_senza_sforamento_la_prospettiva_dice_quanto_resta(): void
    {
        $program = $this->program('Bando macchinari');

        $concessa = $this->application($program, 'PRA-CONCESSA');
        $this->grant($concessa, 100000);

        $this->application($program, 'PRA-A', 50000);

        $settore = $this->ledger()->capacity($this->client)['sectors']['general'];

        $this->assertSame(150000.0, $settore['projected']);
        $this->assertSame(0.0, $settore['projected_overflow']);
        $this->assertSame(150000.0, $settore['projected_remaining']);
    }

    /**
     * Una pratica già concessa non conta due volte.
     *
     * È nel registro: contarla anche fra le domande in corso raddoppierebbe
     * il suo peso e farebbe rinunciare a domande presentabili.
     */
    public function test_una_pratica_concessa_non_conta_due_volte(): void
    {
        $program = $this->program('Bando macchinari');

        $concessa = $this->application($program, 'PRA-001', 80000);
        $this->grant($concessa, 80000);

        $settore = $this->ledger()->capacity($this->client)['sectors']['general'];

        $this->assertSame(80000.0, $settore['used']);
        $this->assertSame(0.0, $settore['pending_amount']);
        $this->assertSame(80000.0, $settore['projected']);
    }

    /**
     * Le pratiche terminali non contano nella prospettiva.
     */
    public function test_le_pratiche_terminali_non_contano(): void
    {
        $program = $this->program('Bando macchinari');

        $rifiutata = $this->application($program, 'PRA-NO', 200000);

        $rifiutata->forceFill(['status' => Status::Presentata->value])->save();

        app(GrantApplicationService::class)
            ->transition($rifiutata->refresh(), Status::NonAmmessa, $this->admin);

        $settore = $this->ledger()->capacity($this->client)['sectors']['general'];

        $this->assertSame(0.0, $settore['pending_amount']);
    }

    /**
     * Si usa il contributo RICHIESTO, non l'investimento pianificato.
     *
     * L'investimento è un numero più grande: usarlo farebbe sembrare esaurita
     * una capienza che c'è.
     */
    public function test_si_usa_il_contributo_richiesto_non_l_investimento(): void
    {
        $this->application($this->program('Bando macchinari'), 'PRA-A', 40000);

        $settore = $this->ledger()->capacity($this->client)['sectors']['general'];

        // L'investimento pianificato è 200.000, il richiesto 40.000.
        $this->assertSame(40000.0, $settore['pending_amount']);
    }

    /**
     * Una domanda senza importo richiesto non entra nella prospettiva.
     *
     * Contarla a zero è corretto; inventarle un importo no.
     */
    public function test_una_domanda_senza_importo_non_entra(): void
    {
        $this->application($this->program('Bando macchinari'), 'PRA-A');

        $settore = $this->ledger()->capacity($this->client)['sectors']['general'];

        $this->assertSame(0.0, $settore['pending_amount']);
        $this->assertSame(0, $settore['pending_count']);
    }

    // ------------------------------------------------------------------
    // Il peso di ogni misura
    // ------------------------------------------------------------------

    /**
     * Ogni aiuto dice quanto pesa e quando esce dal periodo mobile.
     *
     * È il «quanto una misura influenza l'altra» in una cifra, e la data di
     * uscita dice su quale aspettare.
     */
    public function test_ogni_aiuto_dice_quanto_pesa_e_quando_esce(): void
    {
        $program = $this->program('Bando macchinari');
        $application = $this->application($program, 'PRA-001');

        $this->grant($application, 75000);

        $aiuti = $this->ledger()->capacity($this->client)['sectors']['general']['aids'];

        $this->assertCount(1, $aiuti);
        // 75.000 su 300.000 = 25%.
        $this->assertSame(25.0, $aiuti[0]['share_percent']);
        $this->assertTrue($aiuti[0]['is_automatic']);
        $this->assertSame('PRA-001', $aiuti[0]['application_code']);
        $this->assertSame(
            Carbon::today()->addMonths(36)->toDateString(),
            $aiuti[0]['leaves_period_on']
        );
    }

    /**
     * Un aiuto fuori dal periodo mobile non compare.
     *
     * Il plafond si conta sugli ultimi 36 mesi: un aiuto del 2020 non consuma
     * più niente, e mostrarlo farebbe credere il contrario.
     */
    public function test_un_aiuto_fuori_periodo_non_compare(): void
    {
        ClientStateAid::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'authority' => 'Altro ente',
            'measure_name' => 'Aiuto vecchio',
            'aid_scheme' => AidScheme::DeMinimis,
            'de_minimis_sector' => 'general',
            'granted_at' => Carbon::today()->subMonths(40),
            'amount' => 100000,
            'source' => ClientStateAid::SOURCE_MANUAL,
        ]);

        $settore = $this->ledger()->capacity($this->client)['sectors']['general'];

        $this->assertSame(0.0, $settore['used']);
        $this->assertSame([], $settore['aids']);
    }

    /**
     * Il cumulo sugli stessi costi è dichiarato come non calcolato.
     *
     * Due aiuti possono stare ciascuno nel proprio plafond e superare insieme
     * l'intensità massima sulle stesse spese: un numero automatico su quel
     * punto sarebbe una risposta inventata a una domanda normativa.
     */
    public function test_il_cumulo_sugli_stessi_costi_e_dichiarato_fuori(): void
    {
        $capienza = $this->ledger()->capacity($this->client);

        $this->assertStringContainsString('cumulo', $capienza['cumulation_note']);
        $this->assertStringContainsString('singola pratica', $capienza['cumulation_note']);
    }

    // ------------------------------------------------------------------
    // Il comando di riallineamento
    // ------------------------------------------------------------------

    /**
     * Il comando non scrive senza `--apply`.
     */
    public function test_il_comando_non_scrive_senza_apply(): void
    {
        $application = $this->application($this->program('Bando macchinari'), 'PRA-001');

        $application->forceFill([
            'status' => Status::Ammessa->value,
            'granted_aid_amount' => 80000,
            'granted_at' => Carbon::today(),
        ])->save();

        $this->artisan('fianca:sync-state-aids')
            ->expectsOutputToContain('non viene modificato')
            ->assertExitCode(0);

        $this->assertSame(0, ClientStateAid::query()->count());
    }

    /**
     * Il comando recupera le pratiche concesse prima della registrazione
     * automatica.
     *
     * È il caso che esiste su un database reale: quelle pratiche non hanno
     * consumato il plafond, e la capienza mostrata è più alta del vero.
     */
    public function test_il_comando_recupera_le_pratiche_gia_concesse(): void
    {
        $application = $this->application($this->program('Bando macchinari'), 'PRA-001');

        // Concessa «a mano», senza passare da una transizione.
        $application->forceFill([
            'status' => Status::Ammessa->value,
            'granted_aid_amount' => 80000,
            'granted_at' => Carbon::today(),
        ])->save();

        $this->assertSame(0, ClientStateAid::query()->count());

        $this->artisan('fianca:sync-state-aids', ['--apply' => true])->assertExitCode(0);

        $this->assertSame(1, ClientStateAid::query()->count());
        $this->assertSame(
            80000.0,
            $this->ledger()->capacity($this->client)['sectors']['general']['used']
        );
    }
}
