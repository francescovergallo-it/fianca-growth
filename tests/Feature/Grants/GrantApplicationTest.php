<?php

namespace Tests\Feature\Grants;

use App\Enums\GrantApplicationStatus as Status;
use App\Enums\GrantPhase;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\ClientUserAssignment;
use App\Models\DocumentType;
use App\Models\GrantApplication;
use App\Models\GrantApplicationDocument;
use App\Models\GrantDocumentRequirement;
use App\Models\GrantProgram;
use App\Models\Project;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Grants\GrantApplicationService;
use App\Services\Grants\GrantApplicationStateMachine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Pratiche di finanza agevolata.
 *
 * I test interessanti qui non sono il CRUD: sono
 *  - che una pratica non possa dichiararsi presentata senza i documenti che
 *    il bando chiede, perché da quel momento nessuno li chiederebbe più;
 *  - che la visura caricata una volta serva tutte le pratiche aperte;
 *  - che un operatore non veda le pratiche dei clienti che non gli sono
 *    assegnati.
 */
class GrantApplicationTest extends TestCase
{
    use RefreshDatabase;

    private GrantProgram $program;

    private Client $client;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
        $this->client = $this->makeClient('Azienda di prova');
        $this->program = GrantProgram::factory()->create(['name' => 'Bando di prova']);
    }

    private function makeClient(string $name): Client
    {
        return Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => $name,
            'company_size' => 'micro',
        ]);
    }

    private function service(): GrantApplicationService
    {
        return app(GrantApplicationService::class);
    }

    private function makeApplication(?Client $client = null): GrantApplication
    {
        return $this->service()->create([
            'client_id' => ($client ?? $this->client)->id,
            'grant_program_id' => $this->program->id,
            'code' => 'PRA-001',
        ], $this->admin);
    }

    /**
     * Aggiunge al bando un requisito documentale.
     */
    private function requireDocument(
        string $typeCode,
        GrantPhase $phase,
        bool $mandatory = true,
        string $scope = GrantDocumentRequirement::SCOPE_SPECIFIC,
    ): GrantDocumentRequirement {
        $type = DocumentType::query()->firstOrCreate(
            ['code' => $typeCode],
            ['name' => ucfirst(str_replace('_', ' ', $typeCode))]
        );

        return $this->program->documentRequirements()->create([
            'document_type_id' => $type->id,
            'phase' => $phase->value,
            'is_mandatory' => $mandatory,
            'scope' => $scope,
            'is_active' => true,
        ]);
    }

    public function test_una_pratica_nasce_in_stato_richiesta_con_lo_storico(): void
    {
        $application = $this->makeApplication();

        $this->assertSame(Status::Richiesta, $application->status);
        $this->assertSame(1, $application->statusHistory()->count());
        $this->assertSame(
            Status::Richiesta,
            $application->statusHistory()->firstOrFail()->to_status
        );
    }

    /**
     * Più pratiche aperte insieme sulla stessa azienda: è la ragione per cui
     * la pratica è un'entità a sé e non una colonna sulla commessa.
     */
    public function test_un_cliente_puo_avere_piu_pratiche_aperte(): void
    {
        $secondo = GrantProgram::factory()->create(['name' => 'Secondo bando']);

        $this->makeApplication();
        $this->service()->create([
            'client_id' => $this->client->id,
            'grant_program_id' => $secondo->id,
            'code' => 'PRA-002',
        ], $this->admin);

        $this->assertSame(2, GrantApplication::query()->where('client_id', $this->client->id)->count());
    }

    /**
     * I documenti richiesti dal bando arrivano da soli: se qualcuno dovesse
     * riscriverli a mano per ogni pratica, li riscriverebbe diversi ogni volta.
     */
    public function test_la_pratica_eredita_i_documenti_richiesti_dal_bando(): void
    {
        $this->requireDocument('visura_camerale', GrantPhase::Evaluation, true, GrantDocumentRequirement::SCOPE_BASE);
        $this->requireDocument('preventivo', GrantPhase::Application);

        $application = $this->makeApplication();

        $this->assertSame(2, $application->documents()->count());
        $this->assertSame(
            GrantApplicationDocument::STATUS_MISSING,
            $application->documents()->firstOrFail()->status
        );
    }

    /**
     * Il requisito che fa risparmiare più lavoro di tutti: la visura si carica
     * una volta e vale per tutte le pratiche.
     */
    public function test_un_documento_aziendale_valido_si_collega_dall_archivio(): void
    {
        $type = DocumentType::query()->create([
            'code' => 'visura_camerale',
            'name' => 'Visura camerale',
            'default_validity_days' => 180,
            'is_base_document' => true,
        ]);

        $this->program->documentRequirements()->create([
            'document_type_id' => $type->id,
            'phase' => GrantPhase::Evaluation->value,
            'is_mandatory' => true,
            'scope' => GrantDocumentRequirement::SCOPE_BASE,
            'is_active' => true,
        ]);

        // Visura già in archivio, verificata e non scaduta.
        ClientDocument::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'document_type_id' => $type->id,
            'title' => 'Visura 2026',
            'document_date' => now()->subDays(10)->toDateString(),
            'expires_at' => now()->addDays(170)->toDateString(),
            'path' => 'private/clients/1/visura.pdf',
            'original_filename' => 'visura.pdf',
            'verification_status' => ClientDocument::VERIFICATION_VERIFIED,
        ]);

        $application = $this->makeApplication();
        $document = $application->documents()->firstOrFail();

        $this->assertNotNull($document->client_document_id);
        $this->assertSame(GrantApplicationDocument::STATUS_VERIFIED, $document->status);
    }

    /**
     * Collegare un documento ancora da verificare farebbe risultare
     * soddisfatto un requisito su cui nessuno ha guardato.
     */
    public function test_un_documento_da_verificare_non_si_collega(): void
    {
        $type = DocumentType::query()->create([
            'code' => 'visura_camerale',
            'name' => 'Visura camerale',
            'is_base_document' => true,
        ]);

        $this->program->documentRequirements()->create([
            'document_type_id' => $type->id,
            'phase' => GrantPhase::Evaluation->value,
            'is_mandatory' => true,
            'scope' => GrantDocumentRequirement::SCOPE_BASE,
            'is_active' => true,
        ]);

        ClientDocument::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'document_type_id' => $type->id,
            'title' => 'Visura appena caricata',
            'path' => 'private/clients/1/visura.pdf',
            'original_filename' => 'visura.pdf',
            'verification_status' => ClientDocument::VERIFICATION_PENDING,
        ]);

        $document = $this->makeApplication()->documents()->firstOrFail();

        $this->assertNull($document->client_document_id);
        $this->assertSame(GrantApplicationDocument::STATUS_MISSING, $document->status);
    }

    /**
     * Un documento scaduto non si collega: la scadenza è il motivo per cui il
     * documento esiste come dato e non come file.
     */
    public function test_un_documento_scaduto_non_si_collega(): void
    {
        $type = DocumentType::query()->create([
            'code' => 'durc',
            'name' => 'DURC',
            'default_validity_days' => 120,
            'is_base_document' => true,
        ]);

        $this->program->documentRequirements()->create([
            'document_type_id' => $type->id,
            'phase' => GrantPhase::Evaluation->value,
            'is_mandatory' => true,
            'scope' => GrantDocumentRequirement::SCOPE_BASE,
            'is_active' => true,
        ]);

        ClientDocument::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'document_type_id' => $type->id,
            'title' => 'DURC vecchio',
            'document_date' => now()->subDays(200)->toDateString(),
            'expires_at' => now()->subDays(80)->toDateString(),
            'path' => 'private/clients/1/durc.pdf',
            'original_filename' => 'durc.pdf',
            'verification_status' => ClientDocument::VERIFICATION_VERIFIED,
        ]);

        $document = $this->makeApplication()->documents()->firstOrFail();

        $this->assertNull($document->client_document_id);
    }

    /**
     * Il controllo che conta: dichiarare presentata una domanda incompleta
     * perde la traccia di cosa resta da fare.
     */
    public function test_non_si_presenta_una_domanda_con_documenti_obbligatori_mancanti(): void
    {
        $this->requireDocument('preventivo', GrantPhase::Application);

        $application = $this->makeApplication();
        $application->update(['planned_investment_amount' => 100000]);

        $machine = app(GrantApplicationStateMachine::class);

        // Prima si porta la pratica fino a «in preparazione».
        $this->service()->transition($application, Status::ValutazionePreliminare, $this->admin);
        $application = $this->service()->transition($application, Status::InPreparazione, $this->admin);

        $blockers = $machine->blockers($application, Status::Presentata);

        $this->assertNotEmpty($blockers);
        $this->assertStringContainsString('documenti obbligatori', $blockers[0]);
    }

    public function test_con_i_documenti_a_posto_la_domanda_si_presenta(): void
    {
        $requirement = $this->requireDocument('preventivo', GrantPhase::Application);

        $application = $this->makeApplication();
        $application->update(['planned_investment_amount' => 100000]);

        $this->service()->transition($application, Status::ValutazionePreliminare, $this->admin);
        $application = $this->service()->transition($application, Status::InPreparazione, $this->admin);

        // Il documento viene verificato.
        $application->documents()
            ->where('grant_document_requirement_id', $requirement->id)
            ->update(['status' => GrantApplicationDocument::STATUS_VERIFIED]);

        $application = $this->service()->transition(
            $application->fresh(),
            Status::Presentata,
            $this->admin
        );

        $this->assertSame(Status::Presentata, $application->status);
        // La data di presentazione viene compilata dal passaggio: una data
        // dedotta è meglio di nessuna data.
        $this->assertNotNull($application->submitted_at);
    }

    public function test_un_documento_facoltativo_non_blocca_la_presentazione(): void
    {
        $this->requireDocument('dichiarazione_de_minimis', GrantPhase::Application, false);

        $application = $this->makeApplication();
        $application->update(['planned_investment_amount' => 50000]);

        $this->service()->transition($application, Status::ValutazionePreliminare, $this->admin);
        $application = $this->service()->transition($application, Status::InPreparazione, $this->admin);

        $application = $this->service()->transition($application, Status::Presentata, $this->admin);

        $this->assertSame(Status::Presentata, $application->status);
    }

    public function test_le_transizioni_non_previste_vengono_rifiutate(): void
    {
        $application = $this->makeApplication();
        $machine = app(GrantApplicationStateMachine::class);

        // Da «richiesta» non si salta a «erogata».
        $this->assertFalse($machine->canTransition(Status::Richiesta, Status::Erogata));
        $this->assertNotEmpty($machine->blockers($application, Status::Erogata));

        $this->expectException(\RuntimeException::class);
        $this->service()->transition($application, Status::Erogata, $this->admin);
    }

    public function test_lo_stato_non_si_cambia_dal_form_di_modifica(): void
    {
        $application = $this->makeApplication();

        $this->actingAs($this->admin)
            ->put(route('grant-applications.update', $application), [
                'client_id' => $this->client->id,
                'grant_program_id' => $this->program->id,
                'status' => Status::Erogata->value,
                'code' => 'PRA-001',
            ])
            ->assertRedirect();

        // Lo `status` non è fra i campi accettati: la state machine è l'unica
        // via per cambiarlo.
        $this->assertSame(Status::Richiesta, $application->refresh()->status);
    }

    public function test_un_passaggio_bloccato_dalla_rotta_torna_il_motivo(): void
    {
        $this->requireDocument('preventivo', GrantPhase::Application);

        $application = $this->makeApplication();
        $application->update(['planned_investment_amount' => 100000]);
        $this->service()->transition($application, Status::ValutazionePreliminare, $this->admin);
        $application = $this->service()->transition($application, Status::InPreparazione, $this->admin);

        $this->actingAs($this->admin)
            ->post(route('grant-applications.transition', $application), [
                'status' => Status::Presentata->value,
            ])
            ->assertSessionHas('error');

        $this->assertSame(Status::InPreparazione, $application->refresh()->status);
    }

    public function test_ogni_passaggio_finisce_nello_storico_con_utente_e_nota(): void
    {
        $application = $this->makeApplication();

        $this->service()->transition(
            $application,
            Status::ValutazionePreliminare,
            $this->admin,
            'Verifica requisiti avviata.'
        );

        $change = $application->statusHistory()->firstOrFail();

        $this->assertSame(Status::ValutazionePreliminare, $change->to_status);
        $this->assertSame(Status::Richiesta, $change->from_status);
        $this->assertSame($this->admin->id, $change->user_id);
        $this->assertSame('Verifica requisiti avviata.', $change->note);
    }

    /**
     * Isolamento fra clienti sull'elenco, che non passa dal middleware perché
     * non ha un id nell'URL.
     */
    public function test_l_elenco_mostra_solo_le_pratiche_dei_clienti_assegnati(): void
    {
        $altroCliente = $this->makeClient('Azienda B');

        $this->makeApplication();
        $this->makeApplication($altroCliente);

        $editor = User::factory()->editor()->create(['must_change_password' => false]);

        ClientUserAssignment::query()->create([
            'user_id' => $editor->id,
            'client_id' => $this->client->id,
            'assigned_by' => $this->admin->id,
        ]);

        $visibili = GrantApplication::query()->visibleTo($editor)->pluck('client_id')->all();

        $this->assertSame([$this->client->id], array_values(array_unique($visibili)));
    }

    public function test_un_utente_cliente_vede_solo_le_proprie_pratiche(): void
    {
        $altroCliente = $this->makeClient('Azienda B');

        $mia = $this->makeApplication();
        $altrui = $this->makeApplication($altroCliente);

        $clientUser = User::factory()->clientUser($this->client->id)->create([
            'must_change_password' => false,
        ]);

        $visibili = GrantApplication::query()->visibleTo($clientUser)->pluck('id')->all();

        $this->assertSame([$mia->id], $visibili);
        $this->assertNotContains($altrui->id, $visibili);
    }

    /**
     * Collegare la pratica alla commessa di un altro cliente mescolerebbe i
     * dati di due aziende.
     */
    public function test_non_si_collega_la_commessa_di_un_altro_cliente(): void
    {
        $altroCliente = $this->makeClient('Azienda B');

        $commessaAltrui = Project::query()->create([
            'tenant_id' => 'default',
            'client_id' => $altroCliente->id,
            'name' => 'Commessa di B',
        ]);

        $this->actingAs($this->admin)
            ->post(route('grant-applications.store'), [
                'client_id' => $this->client->id,
                'grant_program_id' => $this->program->id,
                'project_id' => $commessaAltrui->id,
            ])
            ->assertSessionHasErrors('project_id');
    }

    public function test_l_azienda_di_una_pratica_non_si_cambia(): void
    {
        $altroCliente = $this->makeClient('Azienda B');
        $application = $this->makeApplication();

        $this->actingAs($this->admin)
            ->put(route('grant-applications.update', $application), [
                'client_id' => $altroCliente->id,
                'grant_program_id' => $this->program->id,
            ])
            ->assertSessionHasErrors('client_id');

        $this->assertSame($this->client->id, $application->refresh()->client_id);
    }

    public function test_un_importo_concesso_superiore_al_richiesto_viene_segnalato(): void
    {
        $application = $this->makeApplication();

        $this->actingAs($this->admin)
            ->put(route('grant-applications.update', $application), [
                'client_id' => $this->client->id,
                'grant_program_id' => $this->program->id,
                'requested_aid_amount' => 10000,
                'granted_aid_amount' => 15000,
            ])
            ->assertSessionHasErrors('granted_aid_amount');
    }

    /**
     * Allineare al bando è idempotente: rieseguirlo non duplica i requisiti.
     */
    public function test_allineare_i_documenti_al_bando_non_duplica_le_righe(): void
    {
        $this->requireDocument('preventivo', GrantPhase::Application);

        $application = $this->makeApplication();
        $this->assertSame(1, $application->documents()->count());

        // Nuovo requisito aggiunto al bando dopo l'apertura della pratica.
        $this->requireDocument('statuto', GrantPhase::Application);

        // La rendicontazione è una fase chiusa: non arriva adesso.
        $this->requireDocument('quietanza', GrantPhase::FinalReport);

        $created = $this->service()->syncRequiredDocuments($application->fresh(), $this->admin);

        $this->assertSame(1, $created);
        $this->assertSame(2, $application->fresh()->documents()->count());

        // Rieseguito: nessuna aggiunta.
        $this->assertSame(0, $this->service()->syncRequiredDocuments($application->fresh(), $this->admin));
        $this->assertSame(2, $application->fresh()->documents()->count());
    }

    /**
     * Un documento scade senza che nessuno tocchi la pratica: il requisito
     * deve smettere di risultare soddisfatto.
     */
    public function test_un_documento_che_scade_riapre_il_requisito(): void
    {
        $type = DocumentType::query()->create([
            'code' => 'visura_camerale',
            'name' => 'Visura camerale',
            'default_validity_days' => 180,
            'is_base_document' => true,
        ]);

        $this->program->documentRequirements()->create([
            'document_type_id' => $type->id,
            'phase' => GrantPhase::Evaluation->value,
            'is_mandatory' => true,
            'scope' => GrantDocumentRequirement::SCOPE_BASE,
            'is_active' => true,
        ]);

        $documento = ClientDocument::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'document_type_id' => $type->id,
            'title' => 'Visura',
            'document_date' => now()->subDays(10)->toDateString(),
            'expires_at' => now()->addDays(5)->toDateString(),
            'path' => 'private/clients/1/visura.pdf',
            'original_filename' => 'visura.pdf',
            'verification_status' => ClientDocument::VERIFICATION_VERIFIED,
        ]);

        $application = $this->makeApplication();
        $this->assertSame(
            GrantApplicationDocument::STATUS_VERIFIED,
            $application->documents()->firstOrFail()->status
        );

        // Il tempo passa e la visura scade.
        $documento->update(['expires_at' => now()->subDay()->toDateString()]);

        $this->service()->refreshDocumentStatuses($application->fresh());

        $this->assertSame(
            GrantApplicationDocument::STATUS_EXPIRED,
            $application->fresh()->documents()->firstOrFail()->status
        );
    }

    public function test_la_pratica_registra_le_azioni_nel_registro(): void
    {
        $application = $this->makeApplication();

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'grant_application.created',
            'client_id' => $this->client->id,
        ]);

        $this->service()->transition($application, Status::ValutazionePreliminare, $this->admin);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'grant_application.status_changed',
        ]);
    }

    /**
     * Gli stati terminali non hanno uscite: una pratica rinunciata non torna
     * viva da sola.
     */
    public function test_gli_stati_terminali_non_hanno_uscite(): void
    {
        $machine = app(GrantApplicationStateMachine::class);

        $this->assertSame([], $machine->allowedFrom(Status::Rinunciata));
        $this->assertSame([], $machine->allowedFrom(Status::Archiviata));
    }

    /**
     * Il titolo di un documento senza relazioni risolte non deve far
     * esplodere la pagina: succede sulle righe migrate dalle vecchie
     * checklist, che non hanno requisito né tipo.
     */
    public function test_il_titolo_di_un_documento_senza_relazioni_non_rompe(): void
    {
        $document = new GrantApplicationDocument(['phase' => GrantPhase::Application->value]);

        $this->assertSame('Documento', $document->displayTitle());

        $document->title = 'Allegato chiesto a voce';
        $this->assertSame('Allegato chiesto a voce', $document->displayTitle());
    }

    /**
     * Ogni stato deve avere un testo per il cliente: uno stato senza
     * spiegazione è un cliente che telefona.
     */
    public function test_ogni_stato_ha_un_testo_per_il_cliente(): void
    {
        foreach (Status::cases() as $status) {
            $this->assertNotSame('', trim($status->clientLabel()), $status->value);
            $this->assertNotSame('', trim($status->clientDescription()), $status->value);
            // Il testo per il cliente non deve coincidere con il gergo
            // interno: se coincide, non è stato scritto per lui.
            $this->assertNotSame(
                $status->label(),
                $status->clientLabel(),
                "Lo stato «{$status->value}» usa la stessa etichetta per staff e cliente."
            );
        }
    }

    /**
     * Nominare un operatore responsabile di una pratica gli dà accesso al
     * cliente: senza, resterebbe responsabile di qualcosa che non può aprire.
     */
    public function test_nominare_un_operatore_responsabile_gli_da_accesso_al_cliente(): void
    {
        $application = $this->makeApplication();
        $operatore = User::factory()->editor()->create();

        // Parte senza vedere la pratica.
        $this->assertFalse(
            GrantApplication::query()->visibleTo($operatore)->whereKey($application->id)->exists()
        );

        $this->service()->update($application, ['owner_user_id' => $operatore->id], $this->admin);

        $this->assertTrue(
            GrantApplication::query()->visibleTo($operatore->refresh())->whereKey($application->id)->exists()
        );
        $this->assertContains(
            $this->client->id,
            Client::query()->visibleTo($operatore)->pluck('id')->all()
        );
    }

    /**
     * L'accesso dato col responsabile si crea solo quando il responsabile
     * cambia. Se l'admin lo toglie a mano, una modifica qualsiasi della
     * pratica non deve ridarlo.
     */
    public function test_una_modifica_qualsiasi_non_ridà_un_accesso_tolto_a_mano(): void
    {
        $application = $this->makeApplication();
        $operatore = User::factory()->editor()->create();

        $this->service()->update($application, ['owner_user_id' => $operatore->id], $this->admin);
        $this->assertContains(
            $this->client->id,
            Client::query()->visibleTo($operatore->refresh())->pluck('id')->all()
        );

        // L'amministratore gli toglie il cliente a mano.
        ClientUserAssignment::query()
            ->where('user_id', $operatore->id)
            ->where('client_id', $this->client->id)
            ->delete();

        // Una modifica che non tocca il responsabile non deve ridarglielo.
        $this->service()->update($application->refresh(), ['code' => 'PRA-999'], $this->admin);

        $this->assertNotContains(
            $this->client->id,
            Client::query()->visibleTo($operatore->refresh())->pluck('id')->all()
        );
    }

    /**
     * Gli importi si scrivono all'italiana. «1.800» è milleottocento, non 1,8.
     */
    public function test_gli_importi_all_italiana_si_salvano_giusti(): void
    {
        $this->actingAs($this->admin)
            ->post(route('grant-applications.store'), [
                'client_id' => $this->client->id,
                'grant_program_id' => $this->program->id,
                'planned_investment_amount' => '1.800.000,50',
                'admitted_investment_amount' => '1.800',
                'requested_aid_amount' => '1,8',
            ])
            ->assertSessionHasNoErrors();

        $application = GrantApplication::query()->latest('id')->firstOrFail();

        $this->assertEqualsWithDelta(1800000.50, (float) $application->planned_investment_amount, 0.001);
        $this->assertEqualsWithDelta(1800.0, (float) $application->admitted_investment_amount, 0.001);
        $this->assertEqualsWithDelta(1.8, (float) $application->requested_aid_amount, 0.001);
    }

    public function test_un_anno_a_cinque_cifre_nelle_date_viene_rifiutato(): void
    {
        $this->actingAs($this->admin)
            ->post(route('grant-applications.store'), [
                'client_id' => $this->client->id,
                'grant_program_id' => $this->program->id,
                'investment_end_date' => '20300-12-01',
            ])
            ->assertSessionHasErrors('investment_end_date');
    }

    public function test_un_anno_prima_del_1900_viene_rifiutato(): void
    {
        // «0026» ha quattro cifre ma è l'anno 26: lo prendiamo per un errore.
        $this->actingAs($this->admin)
            ->post(route('grant-applications.store'), [
                'client_id' => $this->client->id,
                'grant_program_id' => $this->program->id,
                'investment_end_date' => '0026-12-01',
            ])
            ->assertSessionHasErrors('investment_end_date');
    }

    public function test_nominare_il_responsabile_dice_che_ora_vede_il_cliente(): void
    {
        $application = $this->makeApplication();
        $operatore = User::factory()->editor()->create();

        $this->actingAs($this->admin)
            ->put(route('grant-applications.update', $application->id), [
                'client_id' => $application->client_id,
                'grant_program_id' => $application->grant_program_id,
                'owner_user_id' => $operatore->id,
            ])
            ->assertSessionHas(
                'success',
                fn (string $message): bool => str_contains($message, 'ora vede questo cliente')
            );
    }

    public function test_non_si_nomina_responsabile_una_persona_di_un_altro_studio(): void
    {
        $application = $this->makeApplication();
        Tenant::query()->firstOrCreate(['id' => 'altro-studio'], ['name' => 'Altro studio']);
        $altroStudio = User::factory()->editor()->create(['tenant_id' => 'altro-studio']);

        $this->actingAs($this->admin)
            ->put(route('grant-applications.update', $application->id), [
                'client_id' => $application->client_id,
                'grant_program_id' => $application->grant_program_id,
                'owner_user_id' => $altroStudio->id,
            ])
            ->assertSessionHasErrors('owner_user_id');
    }

    /**
     * CUP, CIG e protocollo li assegna l'ente alla presentazione: alla
     * creazione della pratica non possono essere obbligatori, o nessuna
     * pratica nuova potrebbe nascere.
     */
    public function test_la_pratica_nasce_senza_cup_cig_protocollo(): void
    {
        $this->actingAs($this->admin)
            ->post(route('grant-applications.store'), [
                'client_id' => $this->client->id,
                'grant_program_id' => $this->program->id,
            ])
            ->assertSessionHasNoErrors();

        $application = GrantApplication::query()->latest('id')->firstOrFail();

        $this->assertNull($application->cup);
        $this->assertNull($application->cig);
        $this->assertNull($application->protocol_number);
    }
}
