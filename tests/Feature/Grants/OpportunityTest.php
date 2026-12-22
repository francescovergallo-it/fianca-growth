<?php

namespace Tests\Feature\Grants;

use App\Enums\GrantApplicationStatus;
use App\Enums\GrantProgramStatus;
use App\Enums\NeedCategory;
use App\Enums\OpportunityStatus;
use App\Models\Client;
use App\Models\ClientNeed;
use App\Models\ClientUserAssignment;
use App\Models\GrantOpportunity;
use App\Models\GrantProgram;
use App\Models\Project;
use App\Models\SurveyArea;
use App\Models\SurveyQuestion;
use App\Models\SurveyResponse;
use App\Models\TechnologyPartner;
use App\Models\User;
use App\Services\Grants\GrantApplicationService;
use App\Services\Grants\OpportunityMatcher;
use App\Services\Grants\OpportunityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * Bisogni, abbinamento e opportunità.
 *
 * La proprietà che questi test difendono sopra ogni altra: **il cliente non
 * vede nulla che una persona non abbia approvato e scritto per lui**. Un bando
 * proposto male costa credibilità allo studio, e il matcher lavora su
 * corrispondenze di categoria, non su una lettura del bando.
 */
class OpportunityTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->admin = User::factory()->admin()->create(['must_change_password' => false]);

        $this->client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Azienda di prova',
            'company_size' => 'micro',
            'company_size_computed' => 'micro',
            'province' => 'TA',
            'city' => 'Pulsano',
            'ateco_code' => '25.62.00',
        ]);
    }

    private function service(): OpportunityService
    {
        return app(OpportunityService::class);
    }

    private function matcher(): OpportunityMatcher
    {
        return app(OpportunityMatcher::class);
    }

    private function makeNeed(
        NeedCategory $category = NeedCategory::Macchinari,
        string $priority = 'media',
        string $title = 'Sostituire il tornio',
    ): ClientNeed {
        return $this->service()->createNeed($this->client, [
            'category' => $category->value,
            'title' => $title,
            'priority' => $priority,
        ], $this->admin);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeProgram(array $overrides = []): GrantProgram
    {
        return GrantProgram::factory()->create(array_merge([
            'name' => 'Bando macchinari',
            'need_categories' => [NeedCategory::Macchinari->value],
            'territory' => 'Puglia',
            'eligible_company_sizes' => ['micro', 'piccola'],
        ], $overrides));
    }

    // ------------------------------------------------------------------
    // Abbinamento
    // ------------------------------------------------------------------

    public function test_un_bando_che_copre_un_bisogno_genera_una_proposta(): void
    {
        $this->makeNeed();
        $program = $this->makeProgram();

        $result = $this->matcher()->matchForClient($this->client);

        $this->assertSame(1, $result['created']);

        $opportunity = GrantOpportunity::query()->firstOrFail();

        $this->assertSame($program->id, $opportunity->grant_program_id);
        // Nasce come PROPOSTA: il cliente non la vede.
        $this->assertSame(OpportunityStatus::PropostaSistema, $opportunity->status);
        $this->assertFalse($opportunity->status->isVisibleToClient());
    }

    /**
     * Il punteggio da solo non convince nessuno: all'operatore serve sapere
     * perché, per poterlo spiegare al cliente.
     */
    public function test_la_proposta_porta_motivazioni_leggibili(): void
    {
        $this->makeNeed(NeedCategory::Macchinari, 'alta', 'Tornio a fine vita');
        $this->makeProgram();

        $this->matcher()->matchForClient($this->client);

        $lines = GrantOpportunity::query()->firstOrFail()->reasonLines();

        $this->assertNotEmpty($lines);
        $this->assertStringContainsString('Tornio a fine vita', implode(' ', $lines));
        $this->assertStringContainsString('Territorio compatibile', implode(' ', $lines));
    }

    /**
     * Un bisogno prioritario conta più di uno marginale: altrimenti un bando
     * che copre tre bisogni secondari batterebbe quello che risolve l'unico
     * problema urgente.
     */
    public function test_la_priorita_del_bisogno_pesa_sul_punteggio(): void
    {
        $this->makeNeed(NeedCategory::Macchinari, 'alta');
        $alta = $this->makeProgram(['name' => 'Bando A']);

        $this->makeNeed(NeedCategory::Digitalizzazione, 'bassa', 'Sito da rifare');
        $bassa = $this->makeProgram([
            'name' => 'Bando B',
            'need_categories' => [NeedCategory::Digitalizzazione->value],
        ]);

        $this->matcher()->matchForClient($this->client);

        $punteggioAlta = GrantOpportunity::query()
            ->where('grant_program_id', $alta->id)->value('score');
        $punteggioBassa = GrantOpportunity::query()
            ->where('grant_program_id', $bassa->id)->value('score');

        $this->assertGreaterThan($punteggioBassa, $punteggioAlta);
    }

    public function test_un_bando_senza_corrispondenze_non_genera_proposte(): void
    {
        $this->makeNeed(NeedCategory::Macchinari);

        $this->makeProgram([
            'name' => 'Bando formazione',
            'need_categories' => [NeedCategory::Formazione->value],
            // Senza territorio e senza limiti dimensionali: niente bonus.
            'territory' => null,
            'eligible_company_sizes' => [],
        ]);

        $result = $this->matcher()->matchForClient($this->client);

        $this->assertSame(0, $result['created']);
    }

    /**
     * Un bando chiuso non è un'opportunità a punteggio basso: è un bando a cui
     * l'azienda non può partecipare. Proporlo farebbe perdere tempo.
     */
    public function test_un_bando_chiuso_non_viene_proposto(): void
    {
        $this->makeNeed();
        $this->makeProgram()->update(['status' => GrantProgramStatus::Closed]);

        $this->assertSame(0, $this->matcher()->matchForClient($this->client)['created']);
    }

    /**
     * Il territorio NON esclude, e non deve.
     *
     * `territory` è testo libero e nei bandi reali vale «Puglia», «ZES
     * Jonica», «aree interne», «Comune di Taranto»: una corrispondenza
     * affidabile richiederebbe una tabella geografica che la piattaforma non
     * ha. Escludere su un confronto che non può funzionare nasconderebbe ogni
     * bando legittimo, che è il danno peggiore fra i due.
     */
    public function test_un_bando_fuori_territorio_resta_proposto_senza_bonus(): void
    {
        $this->makeNeed(NeedCategory::Macchinari, 'alta');
        $program = $this->makeProgram(['territory' => 'Lombardia']);

        $this->assertSame(1, $this->matcher()->matchForClient($this->client)['created']);
        $this->assertNull($this->matcher()->exclusionReason($this->client, $program));

        // Nessun bonus territorio fra le motivazioni: l'operatore legge il
        // bando e decide.
        $lines = implode(' ', GrantOpportunity::query()->firstOrFail()->reasonLines());

        $this->assertStringNotContainsString('Territorio compatibile', $lines);
    }

    /**
     * Il confronto passa dalla mappa provincia → regione: un bando «per la
     * Puglia» e un'azienda in provincia di «TA» non si riconoscerebbero mai
     * con un confronto testuale, ed è il caso più comune.
     */
    public function test_la_regione_si_deduce_dalla_provincia(): void
    {
        $this->makeNeed();
        $this->makeProgram(['territory' => 'Puglia']);

        $this->matcher()->matchForClient($this->client);

        $lines = implode(' ', GrantOpportunity::query()->firstOrFail()->reasonLines());

        $this->assertStringContainsString('Territorio compatibile: Puglia', $lines);
    }

    public function test_un_bando_comunale_riconosce_il_comune(): void
    {
        $this->makeNeed();
        $this->makeProgram(['territory' => 'Comune di Pulsano']);

        $this->matcher()->matchForClient($this->client);

        $lines = implode(' ', GrantOpportunity::query()->firstOrFail()->reasonLines());

        $this->assertStringContainsString('Territorio compatibile', $lines);
    }

    public function test_un_bando_fuori_dimensione_viene_escluso(): void
    {
        $this->makeNeed();
        $program = $this->makeProgram(['eligible_company_sizes' => ['media', 'grande']]);

        $this->assertSame(0, $this->matcher()->matchForClient($this->client)['created']);
        $this->assertStringContainsString(
            'Dimensione',
            (string) $this->matcher()->exclusionReason($this->client, $program)
        );
    }

    /**
     * Si usa la dimensione CALCOLATA, non quella dichiarata: l'anagrafica
     * ammette «startup», che non è una dimensione.
     */
    public function test_si_usa_la_dimensione_calcolata_non_quella_dichiarata(): void
    {
        $this->client->update([
            'company_size' => 'startup',
            'company_size_computed' => 'media',
        ]);

        $this->makeNeed();
        $program = $this->makeProgram(['eligible_company_sizes' => ['media']]);

        $result = $this->matcher()->matchForClient($this->client);

        $this->assertSame(1, $result['created']);
        $this->assertNull($this->matcher()->exclusionReason($this->client, $program));
    }

    /**
     * I bandi elencano divisioni ATECO («25.6»), l'azienda ha il codice
     * completo («25.62.00»): un confronto esatto non troverebbe mai niente.
     */
    public function test_l_ateco_si_confronta_per_prefisso(): void
    {
        $this->makeNeed();
        $this->makeProgram(['ateco_included' => ['25.6']]);

        $this->matcher()->matchForClient($this->client);

        $lines = implode(' ', GrantOpportunity::query()->firstOrFail()->reasonLines());

        $this->assertStringContainsString('ATECO', $lines);
    }

    public function test_un_ateco_escluso_blocca_la_proposta(): void
    {
        $this->makeNeed();
        $program = $this->makeProgram(['ateco_excluded' => ['25']]);

        $this->assertSame(0, $this->matcher()->matchForClient($this->client)['created']);
        $this->assertStringContainsString(
            'esclusi',
            (string) $this->matcher()->exclusionReason($this->client, $program)
        );
    }

    public function test_un_ateco_fuori_elenco_ammessi_blocca_la_proposta(): void
    {
        $this->makeNeed();
        $this->makeProgram(['ateco_included' => ['10', '11']]);

        $this->assertSame(0, $this->matcher()->matchForClient($this->client)['created']);
    }

    /**
     * Senza ATECO sull'azienda non si esclude: il dato manca, e non si può
     * concludere nulla.
     */
    public function test_senza_ateco_sull_azienda_non_si_esclude(): void
    {
        $this->client->update(['ateco_code' => null]);

        $this->makeNeed();
        $this->makeProgram(['ateco_included' => ['10']]);

        $this->assertSame(1, $this->matcher()->matchForClient($this->client)['created']);
    }

    public function test_rieseguire_il_matcher_non_duplica_le_proposte(): void
    {
        $this->makeNeed();
        $this->makeProgram();

        $this->matcher()->matchForClient($this->client);
        $secondo = $this->matcher()->matchForClient($this->client);

        $this->assertSame(0, $secondo['created']);
        $this->assertSame(1, $secondo['updated']);
        $this->assertSame(1, GrantOpportunity::query()->count());
    }

    /**
     * Il matcher non deve riportare in discussione una decisione umana, né
     * cambiare il messaggio scritto per il cliente.
     */
    public function test_il_matcher_non_tocca_le_proposte_gia_valutate(): void
    {
        $this->makeNeed();
        $this->makeProgram();

        $this->matcher()->matchForClient($this->client);

        $opportunity = GrantOpportunity::query()->firstOrFail();
        $this->service()->approve($opportunity, $this->admin);
        $this->service()->sendToClient($opportunity->refresh(), $this->admin, 'Messaggio scritto a mano.');

        $result = $this->matcher()->matchForClient($this->client);

        $opportunity->refresh();

        $this->assertSame(0, $result['created']);
        $this->assertSame(0, $result['updated']);
        $this->assertSame(OpportunityStatus::InviataCliente, $opportunity->status);
        $this->assertSame('Messaggio scritto a mano.', $opportunity->client_message);
    }

    public function test_i_bisogni_coperti_non_alimentano_il_matcher(): void
    {
        $need = $this->makeNeed();
        $need->update(['status' => ClientNeed::STATUS_COVERED]);

        $this->makeProgram(['territory' => null, 'eligible_company_sizes' => []]);

        $this->assertSame(0, $this->matcher()->matchForClient($this->client)['created']);
    }

    // ------------------------------------------------------------------
    // Flusso di approvazione
    // ------------------------------------------------------------------

    public function test_una_proposta_approvata_resta_invisibile_al_cliente(): void
    {
        $this->makeNeed();
        $this->makeProgram();
        $this->matcher()->matchForClient($this->client);

        $opportunity = $this->service()->approve(
            GrantOpportunity::query()->firstOrFail(),
            $this->admin
        );

        $this->assertSame(OpportunityStatus::ApprovataStaff, $opportunity->status);
        $this->assertFalse(
            $opportunity->status->isVisibleToClient(),
            'Approvata internamente non significa comunicata: mostrarla sarebbe un invio automatico mascherato.'
        );
    }

    /**
     * Il messaggio è obbligatorio: il punteggio del matcher non è un testo da
     * mostrare a un imprenditore.
     */
    public function test_l_invio_pretende_un_messaggio_per_il_cliente(): void
    {
        $this->makeNeed();
        $this->makeProgram();
        $this->matcher()->matchForClient($this->client);

        $opportunity = $this->service()->approve(
            GrantOpportunity::query()->firstOrFail(),
            $this->admin
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/messaggio per il cliente/i');

        $this->service()->sendToClient($opportunity, $this->admin, '   ');
    }

    /**
     * Non si salta l'approvazione: dalla proposta del sistema al cliente non
     * esiste una scorciatoia.
     */
    public function test_non_si_invia_una_proposta_non_approvata(): void
    {
        $this->makeNeed();
        $this->makeProgram();
        $this->matcher()->matchForClient($this->client);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/Non si passa/i');

        $this->service()->sendToClient(
            GrantOpportunity::query()->firstOrFail(),
            $this->admin,
            'Messaggio'
        );
    }

    public function test_lo_scarto_pretende_una_motivazione(): void
    {
        $this->makeNeed();
        $this->makeProgram();
        $this->matcher()->matchForClient($this->client);

        $this->expectException(RuntimeException::class);

        $this->service()->discard(
            GrantOpportunity::query()->firstOrFail(),
            $this->admin,
            '  '
        );
    }

    public function test_l_invio_al_cliente_finisce_nel_registro(): void
    {
        $this->makeNeed();
        $this->makeProgram();
        $this->matcher()->matchForClient($this->client);

        $opportunity = $this->service()->approve(
            GrantOpportunity::query()->firstOrFail(),
            $this->admin
        );

        $this->service()->sendToClient($opportunity, $this->admin, 'Messaggio per il cliente.');

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'opportunity.sent_to_client',
            'client_id' => $this->client->id,
        ]);
    }

    // ------------------------------------------------------------------
    // Conversione in pratica
    // ------------------------------------------------------------------

    public function test_un_opportunita_accettata_diventa_una_pratica(): void
    {
        $need = $this->makeNeed();
        $this->makeProgram();
        $this->matcher()->matchForClient($this->client);

        $opportunity = GrantOpportunity::query()->firstOrFail();
        $this->service()->approve($opportunity, $this->admin);
        $this->service()->sendToClient($opportunity->refresh(), $this->admin, 'Messaggio.');
        $this->service()->accept($opportunity->refresh(), $this->admin);

        $application = $this->service()->convertToApplication(
            $opportunity->refresh(),
            $this->admin,
            app(GrantApplicationService::class)
        );

        $this->assertSame($this->client->id, $application->client_id);
        $this->assertSame(GrantApplicationStatus::Richiesta, $application->status);
        $this->assertSame($application->id, $opportunity->refresh()->grant_application_id);

        // I bisogni che l'hanno motivata risultano coperti: lasciarli aperti
        // li farebbe riproporre su altri bandi.
        $this->assertSame(ClientNeed::STATUS_COVERED, $need->refresh()->status);
    }

    /**
     * Creare una pratica su un bando che il cliente non ha approvato significa
     * cominciare a lavorare senza mandato.
     */
    public function test_non_si_converte_un_opportunita_non_accettata(): void
    {
        $this->makeNeed();
        $this->makeProgram();
        $this->matcher()->matchForClient($this->client);

        $opportunity = $this->service()->approve(
            GrantOpportunity::query()->firstOrFail(),
            $this->admin
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/senza mandato/i');

        $this->service()->convertToApplication(
            $opportunity,
            $this->admin,
            app(GrantApplicationService::class)
        );
    }

    public function test_un_opportunita_non_genera_due_pratiche(): void
    {
        $this->makeNeed();
        $this->makeProgram();
        $this->matcher()->matchForClient($this->client);

        $opportunity = GrantOpportunity::query()->firstOrFail();
        $this->service()->approve($opportunity, $this->admin);
        $this->service()->sendToClient($opportunity->refresh(), $this->admin, 'Messaggio.');
        $this->service()->accept($opportunity->refresh(), $this->admin);

        $this->service()->convertToApplication(
            $opportunity->refresh(),
            $this->admin,
            app(GrantApplicationService::class)
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/già generato una pratica/i');

        $this->service()->convertToApplication(
            $opportunity->refresh(),
            $this->admin,
            app(GrantApplicationService::class)
        );
    }

    // ------------------------------------------------------------------
    // Import dei bisogni
    // ------------------------------------------------------------------

    public function test_i_gap_dell_ascolto_si_importano_come_bisogni(): void
    {
        $project = Project::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'name' => 'Commessa',
        ]);

        $area = SurveyArea::query()->create(['code' => 'A1', 'name' => 'Area di prova']);

        $question = SurveyQuestion::query()->create([
            'area_id' => $area->id,
            'code' => 'Q1',
            'question_text' => 'Esiste una procedura di controllo qualità?',
            'question_type' => 'yes_no_partial',
        ]);

        SurveyResponse::query()->create([
            'project_id' => $project->id,
            'question_id' => $question->id,
            'response_value' => 'no',
            'is_gap' => true,
            'consultant_notes' => 'Nessuna procedura formalizzata.',
        ]);

        $created = $this->service()->importFromSurveyGaps($this->client, $this->admin);

        $this->assertSame(1, $created);

        $need = ClientNeed::query()->firstOrFail();

        $this->assertSame(ClientNeed::ORIGIN_SURVEY_GAP, $need->origin);
        $this->assertStringContainsString('controllo qualità', $need->title);
        $this->assertSame('Nessuna procedura formalizzata.', $need->description);

        // La categoria resta «altro»: dal testo della domanda non si indovina,
        // e assegnarla a caso farebbe abbinare bandi sbagliati.
        $this->assertSame(NeedCategory::Altro, $need->category);
    }

    public function test_rieseguire_l_import_non_duplica_i_bisogni(): void
    {
        $project = Project::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'name' => 'Commessa',
        ]);

        $area = SurveyArea::query()->create(['code' => 'A1', 'name' => 'Area']);

        $question = SurveyQuestion::query()->create([
            'area_id' => $area->id,
            'code' => 'Q1',
            'question_text' => 'Domanda',
            'question_type' => 'yes_no_partial',
        ]);

        SurveyResponse::query()->create([
            'project_id' => $project->id,
            'question_id' => $question->id,
            'is_gap' => true,
        ]);

        $this->service()->importFromSurveyGaps($this->client, $this->admin);
        $secondo = $this->service()->importFromSurveyGaps($this->client, $this->admin);

        $this->assertSame(0, $secondo);
        $this->assertSame(1, ClientNeed::query()->count());
    }

    public function test_i_gap_di_un_altro_cliente_non_si_importano(): void
    {
        $altroCliente = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Azienda B',
            'company_size' => 'micro',
        ]);

        $project = Project::query()->create([
            'tenant_id' => 'default',
            'client_id' => $altroCliente->id,
            'name' => 'Commessa di B',
        ]);

        $area = SurveyArea::query()->create(['code' => 'A1', 'name' => 'Area']);

        $question = SurveyQuestion::query()->create([
            'area_id' => $area->id,
            'code' => 'Q1',
            'question_text' => 'Domanda',
            'question_type' => 'yes_no_partial',
        ]);

        SurveyResponse::query()->create([
            'project_id' => $project->id,
            'question_id' => $question->id,
            'is_gap' => true,
        ]);

        $this->assertSame(0, $this->service()->importFromSurveyGaps($this->client, $this->admin));
    }

    // ------------------------------------------------------------------
    // Visibilità
    // ------------------------------------------------------------------

    /**
     * Il controllo che conta: il cliente non vede nulla prima dell'invio.
     */
    public function test_il_cliente_non_vede_le_proposte_prima_dell_invio(): void
    {
        $this->makeNeed();
        $this->makeProgram();
        $this->matcher()->matchForClient($this->client);

        $clientUser = User::factory()->clientUser($this->client->id)->create([
            'must_change_password' => false,
        ]);

        $this->assertCount(0, GrantOpportunity::query()->visibleTo($clientUser)->get());

        $opportunity = GrantOpportunity::query()->firstOrFail();
        $this->service()->approve($opportunity, $this->admin);

        // Approvata internamente: ancora invisibile.
        $this->assertCount(0, GrantOpportunity::query()->visibleTo($clientUser)->get());

        $this->service()->sendToClient($opportunity->refresh(), $this->admin, 'Messaggio.');

        $this->assertCount(1, GrantOpportunity::query()->visibleTo($clientUser)->get());
    }

    public function test_un_operatore_vede_solo_le_opportunita_dei_clienti_assegnati(): void
    {
        $altroCliente = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Azienda B',
            'company_size' => 'micro',
        ]);

        $program = $this->makeProgram();

        GrantOpportunity::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'grant_program_id' => $program->id,
            'score' => 5,
            'status' => OpportunityStatus::PropostaSistema,
        ]);

        GrantOpportunity::query()->create([
            'tenant_id' => 'default',
            'client_id' => $altroCliente->id,
            'grant_program_id' => $program->id,
            'score' => 5,
            'status' => OpportunityStatus::PropostaSistema,
        ]);

        $editor = User::factory()->editor()->create(['must_change_password' => false]);

        ClientUserAssignment::query()->create([
            'user_id' => $editor->id,
            'client_id' => $this->client->id,
            'assigned_by' => $this->admin->id,
        ]);

        $visibili = GrantOpportunity::query()->visibleTo($editor)->pluck('client_id')->all();

        $this->assertSame([$this->client->id], $visibili);
    }

    public function test_un_operatore_non_apre_le_opportunita_di_un_altro_cliente(): void
    {
        $editor = User::factory()->editor()->create(['must_change_password' => false]);

        $this->actingAs($editor)
            ->get(route('clients.opportunities.index', $this->client))
            ->assertForbidden();
    }

    public function test_un_opportunita_di_un_altro_cliente_non_si_approva(): void
    {
        $altroCliente = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Azienda B',
            'company_size' => 'micro',
        ]);

        $opportunity = GrantOpportunity::query()->create([
            'tenant_id' => 'default',
            'client_id' => $altroCliente->id,
            'grant_program_id' => $this->makeProgram()->id,
            'score' => 5,
            'status' => OpportunityStatus::PropostaSistema,
        ]);

        $this->actingAs($this->admin)
            ->post(route('clients.opportunities.approve', [$this->client, $opportunity]))
            ->assertNotFound();
    }

    public function test_la_pagina_separa_le_proposte_per_stato(): void
    {
        $this->makeNeed();
        $this->makeProgram();
        $this->matcher()->matchForClient($this->client);

        $this->actingAs($this->admin)
            ->get(route('clients.opportunities.index', $this->client))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Clients/Opportunities/Index')
                ->has('opportunities', 1)
                ->has('needs', 1)
                ->where('opportunities.0.status', 'proposta_sistema')
                ->where('opportunities.0.visible_to_client', false)
            );
    }

    // ------------------------------------------------------------------
    // Partner tecnologici: predisposizione
    // ------------------------------------------------------------------

    /**
     * In questa fase i partner sono SOLO DATI: nessuna logica di abbinamento.
     * Le chiavi delle categorie sono le stesse dei bandi, così il confronto
     * sarà possibile senza migrazioni.
     */
    public function test_i_partner_tecnologici_si_filtrano_per_categoria_di_bisogno(): void
    {
        TechnologyPartner::query()->create([
            'tenant_id' => 'default',
            'name' => 'Recupero Scarti Srl',
            'need_categories' => [NeedCategory::EconomiaCircolare->value],
            'is_active' => true,
        ]);

        TechnologyPartner::query()->create([
            'tenant_id' => 'default',
            'name' => 'Software House',
            'need_categories' => [NeedCategory::Digitalizzazione->value],
            'is_active' => true,
        ]);

        $trovati = TechnologyPartner::query()
            ->forNeedCategory(NeedCategory::EconomiaCircolare->value)
            ->pluck('name')
            ->all();

        $this->assertSame(['Recupero Scarti Srl'], $trovati);
    }

    public function test_il_comando_di_abbinamento_e_eseguibile(): void
    {
        $this->makeNeed();
        $this->makeProgram();

        $this->artisan('fianca:match-opportunities')->assertSuccessful();

        $this->assertSame(1, GrantOpportunity::query()->count());
        // Nessuna visibile al cliente: il comando genera proposte, non invii.
        $this->assertSame(
            0,
            GrantOpportunity::query()->visibleToClient()->count()
        );
    }

    public function test_un_bando_con_lo_sportello_gia_chiuso_non_si_propone(): void
    {
        $this->makeNeed();
        $this->makeProgram([
            'status' => GrantProgramStatus::Open->value,
            'window_closes_at' => now()->subDay()->toDateString(),
        ]);

        // Lo stato dice ancora «aperto»: comanda la data.
        $this->assertSame(0, $this->matcher()->matchForClient($this->client)['created']);
    }

    public function test_un_bando_che_chiude_oggi_o_senza_data_si_propone_ancora(): void
    {
        $this->makeNeed();
        $this->makeProgram(['name' => 'Chiude oggi', 'window_closes_at' => now()->toDateString()]);
        $this->makeProgram(['name' => 'Senza data', 'window_closes_at' => null]);

        $this->assertSame(2, $this->matcher()->matchForClient($this->client)['created']);
    }
}
