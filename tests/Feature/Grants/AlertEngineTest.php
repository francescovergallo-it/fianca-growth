<?php

namespace Tests\Feature\Grants;

use App\Enums\AidScheme;
use App\Enums\AlertType;
use App\Enums\ExpenseStatus;
use App\Enums\GrantApplicationStatus as Status;
use App\Enums\GrantPhase;
use App\Enums\GrantRuleType;
use App\Enums\RuleSeverity;
use App\Mail\AlertDigestMail;
use App\Models\Alert;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\ClientUserAssignment;
use App\Models\DocumentType;
use App\Models\GrantApplication;
use App\Models\GrantDocumentRequirement;
use App\Models\GrantProgram;
use App\Models\InvestmentPlanVersion;
use App\Models\User;
use App\Services\Alerts\AlertEngine;
use App\Services\Grants\CompanyProfileService;
use App\Services\Grants\ExpenseService;
use App\Services\Grants\GrantApplicationService;
use App\Services\Grants\InvestmentPlanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\TestCase;

/**
 * Motore di avvisi.
 *
 * Tre proprietà determinano se la pagina degli avvisi resterà utile o verrà
 * ignorata dopo una settimana, e i test le difendono:
 *
 * 1. deduplica — un comando giornaliero senza deduplica riempie la pagina di
 *    copie e nessuno la guarda più;
 * 2. chiusura automatica di ciò che è rientrato — altrimenti qualcuno dovrebbe
 *    chiuderne decine a mano, e il primo che smette rende sospetta la lista;
 * 3. il cliente vede solo ciò che ha un messaggio per lui — «pratica ferma da
 *    50 giorni» produce ansia senza dargli nulla da fare.
 */
class AlertEngineTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private User $admin;

    private GrantProgram $program;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->admin = User::factory()->admin()->create(['must_change_password' => false]);

        $this->client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Azienda di prova',
            'company_size' => 'micro',
        ]);

        $this->program = GrantProgram::factory()->create(['name' => 'Bando di prova']);
    }

    private function engine(): AlertEngine
    {
        return app(AlertEngine::class);
    }

    private function makeApplication(array $overrides = []): GrantApplication
    {
        $application = app(GrantApplicationService::class)->create(array_merge([
            'client_id' => $this->client->id,
            'grant_program_id' => $this->program->id,
            'code' => 'PRA-001',
            'owner_user_id' => $this->admin->id,
        ], $overrides), $this->admin);

        return $application;
    }

    private function makeDocument(int $daysToExpiry): ClientDocument
    {
        $type = DocumentType::query()->firstOrCreate(
            ['code' => 'visura_camerale'],
            ['name' => 'Visura camerale', 'default_validity_days' => 180, 'is_base_document' => true]
        );

        return ClientDocument::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'document_type_id' => $type->id,
            'title' => 'Visura camerale',
            'document_date' => now()->subDays(180 - $daysToExpiry)->toDateString(),
            'expires_at' => now()->addDays($daysToExpiry)->toDateString(),
            'path' => 'private/clients/1/visura.pdf',
            'original_filename' => 'visura.pdf',
            'verification_status' => ClientDocument::VERIFICATION_VERIFIED,
        ]);
    }

    // ------------------------------------------------------------------
    // Deduplica e chiusura automatica
    // ------------------------------------------------------------------

    public function test_rieseguire_il_ricalcolo_non_duplica_gli_avvisi(): void
    {
        $this->makeDocument(10);

        $this->engine()->refreshAll();
        $primo = Alert::query()->count();

        $this->engine()->refreshAll();
        $this->engine()->refreshAll();

        $this->assertSame($primo, Alert::query()->count());
        $this->assertSame(1, Alert::query()->where('type', AlertType::DocumentExpiring)->count());
    }

    /**
     * Il messaggio si aggiorna mano a mano che la situazione cambia, ma lo
     * stato e l'assegnazione non si toccano: il lavoro già fatto su
     * quell'avviso non va perso.
     */
    public function test_il_ricalcolo_aggiorna_il_messaggio_senza_perdere_il_lavoro(): void
    {
        $document = $this->makeDocument(20);

        $this->engine()->refreshAll();

        $alert = Alert::query()->where('type', AlertType::DocumentExpiring)->firstOrFail();
        $this->engine()->take($alert, $this->admin);

        $primoMessaggio = $alert->refresh()->staff_message;

        // Il tempo passa: ora scade fra 5 giorni.
        $document->update(['expires_at' => now()->addDays(5)->toDateString()]);

        $this->engine()->refreshAll();

        $alert->refresh();

        $this->assertNotSame($primoMessaggio, $alert->staff_message);
        $this->assertStringContainsString('5 giorni', $alert->staff_message);

        // Lo stato e l'assegnazione restano.
        $this->assertSame(Alert::STATUS_TAKEN, $alert->status);
        $this->assertSame($this->admin->id, $alert->assigned_to);
    }

    /**
     * Se la condizione rientra, l'avviso si chiude da sé.
     */
    public function test_un_avviso_rientrato_si_chiude_da_solo(): void
    {
        $document = $this->makeDocument(10);

        $this->engine()->refreshAll();

        $alert = Alert::query()->where('type', AlertType::DocumentExpiring)->firstOrFail();
        $this->assertSame(Alert::STATUS_OPEN, $alert->status);

        // Il documento viene aggiornato: scade fra un anno.
        $document->update(['expires_at' => now()->addYear()->toDateString()]);

        $this->engine()->refreshAll();

        $this->assertSame(Alert::STATUS_RESOLVED, $alert->refresh()->status);
        $this->assertStringContainsString('rientrata', (string) $alert->resolution_note);
    }

    /**
     * Un avviso risolto e poi ripresentatosi deve poter rinascere: un
     * documento scaduto di nuovo va segnalato di nuovo.
     */
    public function test_un_avviso_puo_rinascere_dopo_essere_stato_risolto(): void
    {
        $document = $this->makeDocument(10);

        $this->engine()->refreshAll();
        $primo = Alert::query()->where('type', AlertType::DocumentExpiring)->firstOrFail();

        $document->update(['expires_at' => now()->addYear()->toDateString()]);
        $this->engine()->refreshAll();
        $this->assertSame(Alert::STATUS_RESOLVED, $primo->refresh()->status);

        // La situazione si ripresenta.
        $document->update(['expires_at' => now()->addDays(10)->toDateString()]);
        $this->engine()->refreshAll();

        $aperti = Alert::query()
            ->where('type', AlertType::DocumentExpiring)
            ->open()
            ->count();

        $this->assertSame(1, $aperti, 'L\'avviso deve poter rinascere dopo essere stato risolto.');
    }

    /**
     * Gli avvisi a evento non si rigenerano: l'evento non si ripete, e
     * rigenerarli li duplicherebbe.
     */
    public function test_la_chiusura_automatica_non_tocca_gli_avvisi_a_evento(): void
    {
        $alert = $this->engine()->raise(
            AlertType::DocumentRejected,
            'document_rejected:1',
            (int) $this->client->id,
            'Documento rifiutato.'
        );

        $this->engine()->refreshAll();

        $this->assertSame(Alert::STATUS_OPEN, $alert->refresh()->status);
    }

    // ------------------------------------------------------------------
    // Documenti
    // ------------------------------------------------------------------

    public function test_un_documento_in_scadenza_genera_un_avviso_con_testo_per_il_cliente(): void
    {
        config(['finanza.alerts.lead_days.document_expiry' => 30]);

        $this->makeDocument(15);
        $this->engine()->refreshAll();

        $alert = Alert::query()->where('type', AlertType::DocumentExpiring)->firstOrFail();

        $this->assertSame(RuleSeverity::Warning, $alert->severity);
        // Il cliente può agire: il testo per lui ci va.
        $this->assertNotNull($alert->client_message);
        $this->assertTrue($alert->isVisibleToClient());
    }

    public function test_un_documento_oltre_il_preavviso_non_genera_avvisi(): void
    {
        config(['finanza.alerts.lead_days.document_expiry' => 30]);

        $this->makeDocument(60);
        $this->engine()->refreshAll();

        $this->assertSame(0, Alert::query()->where('type', AlertType::DocumentExpiring)->count());
    }

    public function test_un_documento_scaduto_e_bloccante(): void
    {
        $this->makeDocument(-5);
        $this->engine()->refreshAll();

        $alert = Alert::query()->where('type', AlertType::DocumentExpired)->firstOrFail();

        $this->assertSame(RuleSeverity::Blocking, $alert->severity);
        $this->assertTrue($alert->severity->blocksProgress());
    }

    /**
     * Il preavviso è un dato in configurazione, non una costante.
     */
    public function test_il_preavviso_arriva_dalla_configurazione(): void
    {
        $this->makeDocument(45);

        config(['finanza.alerts.lead_days.document_expiry' => 30]);
        $this->engine()->refreshAll();
        $this->assertSame(0, Alert::query()->where('type', AlertType::DocumentExpiring)->count());

        config(['finanza.alerts.lead_days.document_expiry' => 60]);
        $this->engine()->refreshAll();
        $this->assertSame(1, Alert::query()->where('type', AlertType::DocumentExpiring)->count());
    }

    // ------------------------------------------------------------------
    // Pratiche
    // ------------------------------------------------------------------

    /**
     * «La vostra pratica è ferma da 50 giorni» produce ansia senza dare nulla
     * da fare, e il motivo spesso è l'ente, non lo studio.
     */
    public function test_una_pratica_ferma_non_genera_un_messaggio_per_il_cliente(): void
    {
        config(['finanza.alerts.stale_application_days' => 30]);

        $application = $this->makeApplication();

        // Lo storico viene retrodatato: la pratica è ferma da 60 giorni.
        $application->statusHistory()->update(['changed_at' => now()->subDays(60)]);

        $this->engine()->refreshAll();

        $alert = Alert::query()->where('type', AlertType::StaleApplication)->firstOrFail();

        $this->assertNull($alert->client_message);
        $this->assertFalse($alert->isVisibleToClient());
        // All'operatore invece serve, con il numero di giorni.
        $this->assertStringContainsString('60 giorni', $alert->staff_message);
    }

    public function test_una_pratica_ferma_viene_assegnata_al_responsabile(): void
    {
        config(['finanza.alerts.stale_application_days' => 30]);

        $application = $this->makeApplication();
        $application->statusHistory()->update(['changed_at' => now()->subDays(60)]);

        $this->engine()->refreshAll();

        $this->assertSame(
            $this->admin->id,
            Alert::query()->where('type', AlertType::StaleApplication)->value('assigned_to')
        );
    }

    /**
     * Una pratica chiusa non genera avvisi: non c'è niente da fare.
     */
    public function test_una_pratica_terminale_non_genera_avvisi(): void
    {
        config(['finanza.alerts.stale_application_days' => 10]);

        $application = $this->makeApplication();
        $application->forceFill(['status' => Status::Chiusa->value])->save();
        $application->statusHistory()->update(['changed_at' => now()->subDays(200)]);

        $this->engine()->refreshAll();

        $this->assertSame(0, Alert::query()->where('type', AlertType::StaleApplication)->count());
    }

    public function test_una_scadenza_di_pratica_vicina_genera_un_avviso(): void
    {
        config(['finanza.alerts.lead_days.application_deadline' => 30]);

        $this->makeApplication([
            'final_reporting_due_date' => now()->addDays(10)->toDateString(),
        ]);

        $this->engine()->refreshAll();

        $alert = Alert::query()->where('type', AlertType::ApplicationDeadline)->firstOrFail();

        $this->assertSame(RuleSeverity::Warning, $alert->severity);
        $this->assertNotNull($alert->due_date);
    }

    /**
     * Una scadenza già passata non è un avviso informativo.
     */
    public function test_una_scadenza_passata_e_bloccante(): void
    {
        $this->makeApplication([
            'final_reporting_due_date' => now()->subDays(5)->toDateString(),
        ]);

        $this->engine()->refreshAll();

        $alert = Alert::query()->where('type', AlertType::ApplicationDeadline)->firstOrFail();

        $this->assertSame(RuleSeverity::Blocking, $alert->severity);
        $this->assertTrue($alert->isOverdue());
    }

    /**
     * I documenti obbligatori mancanti il cliente li può procurare: il testo
     * per lui ci va, con l'elenco.
     */
    public function test_i_documenti_mancanti_generano_un_messaggio_per_il_cliente(): void
    {
        $type = DocumentType::query()->create([
            'code' => 'preventivo',
            'name' => 'Preventivo',
        ]);

        $this->program->documentRequirements()->create([
            'document_type_id' => $type->id,
            'phase' => GrantPhase::Application->value,
            'is_mandatory' => true,
            'scope' => GrantDocumentRequirement::SCOPE_SPECIFIC,
            'is_active' => true,
        ]);

        $application = $this->makeApplication();
        $application->forceFill(['status' => Status::InPreparazione->value])->save();

        $this->engine()->refreshAll();

        $alert = Alert::query()
            ->where('type', AlertType::MissingMandatoryDocuments)
            ->firstOrFail();

        $this->assertNotNull($alert->client_message);
        $this->assertStringContainsString('Preventivo', $alert->client_message);
    }

    // ------------------------------------------------------------------
    // Regole e bussola
    // ------------------------------------------------------------------

    /**
     * Prima della concessione il piano è un'ipotesi: segnalare una quota non
     * rispettata su un'ipotesi è rumore.
     */
    public function test_le_regole_non_generano_avvisi_prima_della_concessione(): void
    {
        $this->addMinShareRule();

        $application = $this->makeApplication();
        $application->forceFill(['status' => Status::InPreparazione->value])->save();

        $this->makeUnbalancedPlan($application);

        $this->engine()->refreshAll();

        $this->assertSame(0, Alert::query()->where('type', AlertType::GrantRuleViolated)->count());
    }

    public function test_dopo_la_concessione_una_regola_violata_genera_un_avviso(): void
    {
        $this->addMinShareRule();

        $application = $this->makeApplication();
        $application->forceFill(['status' => Status::InRealizzazione->value])->save();

        $this->makeUnbalancedPlan($application);

        $this->engine()->refreshAll();

        $alert = Alert::query()->where('type', AlertType::GrantRuleViolated)->firstOrFail();

        $this->assertSame(RuleSeverity::Blocking, $alert->severity);
        // Il messaggio porta il numero: «mancano circa ... euro».
        $this->assertStringContainsString('mancano circa', $alert->staff_message);
    }

    public function test_una_fattura_non_pagata_genera_un_avviso(): void
    {
        $application = $this->makeApplication();
        $application->forceFill(['status' => Status::InRealizzazione->value])->save();

        $categoria = $this->program->expenseCategories()->create([
            'code' => 'PROD',
            'name' => 'Produttivo',
            'is_active' => true,
        ]);

        $expense = app(ExpenseService::class)->create(
            application: $application,
            data: [
                'grant_expense_category_id' => $categoria->id,
                'invoice_number' => 'F001',
                'invoice_date' => now()->subDays(10)->toDateString(),
                'taxable_amount' => 10000,
                'vat_amount' => 2200,
                'total_amount' => 12200,
            ],
            actor: $this->admin,
        );

        $expense->forceFill(['status' => ExpenseStatus::Confermata->value])->save();

        $this->engine()->refreshAll();

        $alert = Alert::query()->where('type', AlertType::UnpaidInvoice)->firstOrFail();

        $this->assertStringContainsString('non risulta saldata', $alert->staff_message);
    }

    public function test_le_spese_senza_capitolo_generano_un_avviso(): void
    {
        $application = $this->makeApplication();
        $application->forceFill(['status' => Status::InRealizzazione->value])->save();

        app(ExpenseService::class)->create(
            application: $application,
            data: [
                'invoice_number' => 'F001',
                'invoice_date' => now()->toDateString(),
                'taxable_amount' => 5000,
            ],
            actor: $this->admin,
        );

        $this->engine()->refreshAll();

        $alert = Alert::query()->where('type', AlertType::ExpenseWithoutCategory)->firstOrFail();

        $this->assertStringContainsString('Non entrano nei totali', $alert->staff_message);
    }

    // ------------------------------------------------------------------
    // Plafond
    // ------------------------------------------------------------------

    public function test_il_plafond_superato_genera_un_avviso_bloccante(): void
    {
        config(['finanza.de_minimis.ceilings.general' => 300000]);

        app(CompanyProfileService::class)->recordStateAid($this->client, [
            'authority' => 'Regione',
            'measure_name' => 'Misura',
            'aid_scheme' => AidScheme::DeMinimis->value,
            'granted_at' => now()->subMonths(6)->toDateString(),
            'amount' => 350000,
        ], $this->admin);

        $this->engine()->refreshAll();

        $alert = Alert::query()->where('type', AlertType::DeMinimisExceeded)->firstOrFail();

        $this->assertSame(RuleSeverity::Blocking, $alert->severity);
    }

    public function test_il_plafond_quasi_esaurito_avvisa_prima(): void
    {
        config([
            'finanza.de_minimis.ceilings.general' => 300000,
            'finanza.de_minimis.warning_threshold_percent' => 80,
        ]);

        app(CompanyProfileService::class)->recordStateAid($this->client, [
            'authority' => 'Regione',
            'measure_name' => 'Misura',
            'aid_scheme' => AidScheme::DeMinimis->value,
            'granted_at' => now()->subMonths(6)->toDateString(),
            'amount' => 260000,
        ], $this->admin);

        $this->engine()->refreshAll();

        $this->assertSame(
            1,
            Alert::query()->where('type', AlertType::DeMinimisNearCeiling)->count()
        );
    }

    // ------------------------------------------------------------------
    // Visibilità e gestione
    // ------------------------------------------------------------------

    public function test_un_operatore_vede_solo_gli_avvisi_dei_clienti_assegnati(): void
    {
        $altroCliente = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Azienda B',
            'company_size' => 'micro',
        ]);

        $this->engine()->raise(AlertType::StaleApplication, 'a:1', (int) $this->client->id, 'Avviso A');
        $this->engine()->raise(AlertType::StaleApplication, 'b:1', (int) $altroCliente->id, 'Avviso B');

        $editor = User::factory()->editor()->create(['must_change_password' => false]);

        ClientUserAssignment::query()->create([
            'user_id' => $editor->id,
            'client_id' => $this->client->id,
            'assigned_by' => $this->admin->id,
        ]);

        $visibili = Alert::query()->visibleTo($editor)->pluck('client_id')->unique()->values()->all();

        $this->assertSame([$this->client->id], $visibili);
    }

    /**
     * Il cliente vede solo i propri avvisi, e solo quelli con un testo per
     * lui.
     */
    public function test_il_cliente_vede_solo_gli_avvisi_con_un_messaggio_per_lui(): void
    {
        $this->engine()->raise(
            AlertType::StaleApplication,
            'interno:1',
            (int) $this->client->id,
            'Pratica ferma da 50 giorni.'
        );

        $perIlCliente = $this->engine()->raise(
            AlertType::MissingMandatoryDocuments,
            'documenti:1',
            (int) $this->client->id,
            'Mancano documenti.',
            ['client_message' => 'Ci serve la visura aggiornata.']
        );

        $clientUser = User::factory()->clientUser($this->client->id)->create([
            'must_change_password' => false,
        ]);

        $visibili = Alert::query()->visibleTo($clientUser)->pluck('id')->all();

        $this->assertSame([$perIlCliente->id], $visibili);
    }

    /**
     * Un avviso risolto non deve restare nell'Area Cliente a ricordare un
     * problema che non c'è più.
     */
    public function test_un_avviso_risolto_sparisce_dalla_vista_del_cliente(): void
    {
        $alert = $this->engine()->raise(
            AlertType::MissingMandatoryDocuments,
            'documenti:1',
            (int) $this->client->id,
            'Mancano documenti.',
            ['client_message' => 'Ci serve la visura.']
        );

        $clientUser = User::factory()->clientUser($this->client->id)->create([
            'must_change_password' => false,
        ]);

        $this->assertCount(1, Alert::query()->visibleTo($clientUser)->get());

        $this->engine()->resolve($alert, $this->admin);

        $this->assertCount(0, Alert::query()->visibleTo($clientUser)->get());
    }

    /**
     * Un avviso ignorato senza spiegazione ricomparirebbe domani con la
     * stessa faccia, e chi lo trova non saprebbe che era già stato valutato.
     */
    public function test_ignorare_un_avviso_pretende_una_motivazione(): void
    {
        $alert = $this->engine()->raise(
            AlertType::StaleApplication,
            'x:1',
            (int) $this->client->id,
            'Avviso'
        );

        $this->expectException(RuntimeException::class);
        $this->engine()->ignore($alert, $this->admin, '   ');
    }

    public function test_un_operatore_non_gestisce_gli_avvisi_di_un_altro_cliente(): void
    {
        $altroCliente = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Azienda B',
            'company_size' => 'micro',
        ]);

        $alert = $this->engine()->raise(
            AlertType::StaleApplication,
            'b:1',
            (int) $altroCliente->id,
            'Avviso di B'
        );

        $editor = User::factory()->editor()->create(['must_change_password' => false]);

        ClientUserAssignment::query()->create([
            'user_id' => $editor->id,
            'client_id' => $this->client->id,
            'assigned_by' => $this->admin->id,
        ]);

        $this->actingAs($editor)
            ->post(route('alerts.resolve', $alert))
            ->assertForbidden();
    }

    public function test_il_viewer_non_gestisce_gli_avvisi(): void
    {
        $alert = $this->engine()->raise(
            AlertType::StaleApplication,
            'x:1',
            (int) $this->client->id,
            'Avviso'
        );

        $viewer = User::factory()->viewer()->create(['must_change_password' => false]);

        ClientUserAssignment::query()->create([
            'user_id' => $viewer->id,
            'client_id' => $this->client->id,
            'assigned_by' => $this->admin->id,
        ]);

        $this->actingAs($viewer)->get(route('alerts.index'))->assertOk();
        $this->actingAs($viewer)->post(route('alerts.resolve', $alert))->assertForbidden();
    }

    public function test_la_pagina_mostra_i_contatori(): void
    {
        $this->makeDocument(-5);
        $this->engine()->refreshAll();

        $this->actingAs($this->admin)
            ->get(route('alerts.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Alerts/Index')
                ->where('counts.blocking', 1)
                ->has('alerts.data', 1)
            );
    }

    // ------------------------------------------------------------------
    // Riepilogo email
    // ------------------------------------------------------------------

    public function test_il_riepilogo_arriva_a_chi_ha_avvisi(): void
    {
        Mail::fake();

        $this->makeDocument(10);
        $this->engine()->refreshAll();

        $this->artisan('fianca:send-alert-digest')->assertSuccessful();

        Mail::assertSent(AlertDigestMail::class, 1);
    }

    /**
     * Una mail «nessun avviso» ogni mattina insegna a ignorare il mittente
     * proprio nei giorni in cui conta.
     */
    public function test_chi_non_ha_avvisi_non_riceve_nulla(): void
    {
        Mail::fake();

        $this->artisan('fianca:send-alert-digest')->assertSuccessful();

        Mail::assertNothingSent();
    }

    public function test_il_riepilogo_contiene_solo_i_clienti_del_destinatario(): void
    {
        Mail::fake();

        $altroCliente = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Azienda B',
            'company_size' => 'micro',
        ]);

        $this->engine()->raise(AlertType::StaleApplication, 'b:1', (int) $altroCliente->id, 'Avviso di B');

        $editor = User::factory()->editor()->create(['must_change_password' => false]);

        ClientUserAssignment::query()->create([
            'user_id' => $editor->id,
            'client_id' => $this->client->id,
            'assigned_by' => $this->admin->id,
        ]);

        $this->artisan('fianca:send-alert-digest')->assertSuccessful();

        // L'admin riceve (vede tutto), l'editor no: l'unico avviso è di
        // un'azienda che non segue.
        Mail::assertSent(
            AlertDigestMail::class,
            fn (AlertDigestMail $mail): bool => $mail->recipient->id === $this->admin->id
        );

        Mail::assertNotSent(
            AlertDigestMail::class,
            fn (AlertDigestMail $mail): bool => $mail->recipient->id === $editor->id
        );
    }

    /**
     * Gli avvisi di lavoro restano in-app: in questo giro niente email, e
     * comunque andrebbero al solo incaricato, non a tutti quelli che vedono il
     * cliente come fa il riepilogo.
     */
    public function test_gli_avvisi_di_lavoro_non_entrano_nel_riepilogo_email(): void
    {
        Mail::fake();

        $this->engine()->raise(
            AlertType::WorkAssigned,
            'wa:1',
            (int) $this->client->id,
            'Hai una lavorazione da seguire.',
            ['assigned_to' => $this->admin->id],
        );

        $this->artisan('fianca:send-alert-digest')->assertSuccessful();

        // È l'unico avviso aperto: resta in-app, nessuna mail parte.
        Mail::assertNothingSent();
    }

    public function test_il_comando_di_ricalcolo_e_eseguibile(): void
    {
        $this->makeDocument(10);

        $this->artisan('fianca:refresh-grant-alerts')->assertSuccessful();

        $this->assertGreaterThan(0, Alert::query()->count());
    }

    // ------------------------------------------------------------------
    // Supporto
    // ------------------------------------------------------------------

    private function addMinShareRule(): void
    {
        $prod = $this->program->expenseCategories()->create([
            'code' => 'PROD',
            'name' => 'Produttivo',
            'is_active' => true,
        ]);

        $inn = $this->program->expenseCategories()->create([
            'code' => 'INN',
            'name' => 'Innovazione',
            'counts_toward_threshold' => true,
            'threshold_group' => 'innovazione_marketing',
            'is_active' => true,
        ]);

        $this->program->rules()->create([
            'type' => GrantRuleType::MinShare->value,
            'scope' => ['threshold_group' => 'innovazione_marketing'],
            'params' => ['percent' => 10],
            'message' => 'Innovazione almeno il 10% del totale.',
            'severity' => RuleSeverity::Blocking->value,
            'is_active' => true,
        ]);

        $this->prodCategoryId = $prod->id;
        $this->innCategoryId = $inn->id;
    }

    private int $prodCategoryId = 0;

    private int $innCategoryId = 0;

    private function makeUnbalancedPlan(GrantApplication $application): void
    {
        app(InvestmentPlanService::class)->createVersion(
            application: $application,
            kind: InvestmentPlanVersion::KIND_SUBMITTED,
            items: [
                [
                    'grant_expense_category_id' => $this->prodCategoryId,
                    'description' => 'Macchinario',
                    'planned_amount' => 98000,
                ],
                [
                    'grant_expense_category_id' => $this->innCategoryId,
                    'description' => 'Software',
                    'planned_amount' => 2000,
                ],
            ],
            actor: $this->admin,
        );
    }
}
