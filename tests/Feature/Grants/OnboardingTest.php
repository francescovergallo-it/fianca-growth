<?php

namespace Tests\Feature\Grants;

use App\Enums\OnboardingStatus;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\ClientOnboarding;
use App\Models\ClientOnboardingDocument;
use App\Models\ClientUserAssignment;
use App\Models\DocumentType;
use App\Models\GrantApplication;
use App\Models\User;
use App\Services\Grants\OnboardingService;
use App\Services\Invoices\Contracts\InvoiceSourceConnector;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use RuntimeException;
use Tests\TestCase;

/**
 * Onboarding del nuovo cliente, e predisposizioni per le integrazioni.
 *
 * Le due proprietà che riguardano come il cliente vive questo tratto:
 *
 * - l'appuntamento ha DUE date, perché una proposta non è un appuntamento
 *   preso e confonderle farebbe mancare qualcuno all'incontro;
 * - i documenti base già in archivio si collegano da soli, perché un cliente
 *   che ha già caricato la visura non se la deve vedere chiedere al primo
 *   incontro.
 */
class OnboardingTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private User $admin;

    private DocumentType $visura;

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

        $this->visura = DocumentType::query()->create([
            'code' => 'visura_camerale',
            'name' => 'Visura camerale',
            'default_validity_days' => 180,
            'is_base_document' => true,
            'description' => 'Visura ordinaria della Camera di Commercio.',
            'sort_order' => 0,
        ]);

        // Un tipo NON base: non deve finire nella checklist di avvio.
        DocumentType::query()->create([
            'code' => 'fattura',
            'name' => 'Fattura',
            'is_base_document' => false,
            'sort_order' => 1,
        ]);
    }

    private function service(): OnboardingService
    {
        return app(OnboardingService::class);
    }

    // ------------------------------------------------------------------
    // Avvio e checklist
    // ------------------------------------------------------------------

    public function test_l_avvio_prepara_la_checklist_dei_soli_documenti_base(): void
    {
        $onboarding = $this->service()->start($this->client, $this->admin);

        $this->assertSame(OnboardingStatus::Richiesta, $onboarding->status);

        $titles = $onboarding->documents()->with('documentType')->get()
            ->map(fn (ClientOnboardingDocument $d): string => $d->displayTitle())
            ->all();

        $this->assertSame(['Visura camerale'], $titles);
    }

    /**
     * Due percorsi sulla stessa azienda renderebbero ambiguo lo stato
     * mostrato al cliente.
     */
    public function test_l_avvio_non_si_duplica(): void
    {
        $primo = $this->service()->start($this->client, $this->admin);
        $secondo = $this->service()->start($this->client, $this->admin);

        $this->assertSame($primo->id, $secondo->id);
        $this->assertSame(1, ClientOnboarding::query()->count());
    }

    /**
     * Un cliente che ha già caricato la visura non se la deve vedere chiedere
     * al primo incontro.
     */
    public function test_un_documento_gia_in_archivio_si_collega_da_solo(): void
    {
        ClientDocument::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'document_type_id' => $this->visura->id,
            'title' => 'Visura 2026',
            'document_date' => now()->subDays(10)->toDateString(),
            'expires_at' => now()->addDays(170)->toDateString(),
            'path' => 'private/clients/1/visura.pdf',
            'original_filename' => 'visura.pdf',
            'verification_status' => ClientDocument::VERIFICATION_VERIFIED,
        ]);

        $onboarding = $this->service()->start($this->client, $this->admin);

        $document = $onboarding->documents()->firstOrFail();

        $this->assertNotNull($document->client_document_id);
        $this->assertTrue($document->isSatisfied());
        $this->assertSame([], $onboarding->load('documents.documentType')->missingMandatoryDocuments());
    }

    /**
     * Un documento scaduto non si collega: la checklist deve chiederlo.
     */
    public function test_un_documento_scaduto_non_soddisfa_la_checklist(): void
    {
        ClientDocument::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'document_type_id' => $this->visura->id,
            'title' => 'Visura vecchia',
            'document_date' => now()->subDays(300)->toDateString(),
            'expires_at' => now()->subDays(120)->toDateString(),
            'path' => 'private/clients/1/visura.pdf',
            'original_filename' => 'visura.pdf',
            'verification_status' => ClientDocument::VERIFICATION_VERIFIED,
        ]);

        $onboarding = $this->service()->start($this->client, $this->admin);

        $this->assertFalse($onboarding->documents()->firstOrFail()->isSatisfied());
    }

    /**
     * Il documento può arrivare dopo l'apertura del percorso: rileggere
     * l'archivio deve trovarlo.
     */
    public function test_rileggere_l_archivio_collega_i_documenti_arrivati_dopo(): void
    {
        $onboarding = $this->service()->start($this->client, $this->admin);

        $this->assertFalse($onboarding->documents()->firstOrFail()->isSatisfied());

        ClientDocument::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'document_type_id' => $this->visura->id,
            'title' => 'Visura arrivata dopo',
            'document_date' => now()->subDay()->toDateString(),
            'expires_at' => now()->addDays(179)->toDateString(),
            'path' => 'private/clients/1/visura2.pdf',
            'original_filename' => 'visura2.pdf',
            'verification_status' => ClientDocument::VERIFICATION_VERIFIED,
        ]);

        $updated = $this->service()->refreshDocuments($onboarding);

        $this->assertSame(1, $updated);
        $this->assertTrue($onboarding->fresh()->documents()->firstOrFail()->isSatisfied());
    }

    /**
     * Un documento rifiutato torna «da caricare»: la checklist non deve
     * dichiararlo a posto.
     */
    public function test_un_documento_rifiutato_non_soddisfa_la_checklist(): void
    {
        $document = ClientDocument::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'document_type_id' => $this->visura->id,
            'title' => 'Visura',
            'document_date' => now()->subDay()->toDateString(),
            'expires_at' => now()->addDays(179)->toDateString(),
            'path' => 'private/clients/1/visura.pdf',
            'original_filename' => 'visura.pdf',
            'verification_status' => ClientDocument::VERIFICATION_VERIFIED,
        ]);

        $onboarding = $this->service()->start($this->client, $this->admin);
        $this->assertTrue($onboarding->documents()->firstOrFail()->isSatisfied());

        $document->update([
            'verification_status' => ClientDocument::VERIFICATION_REJECTED,
            'verification_note' => 'Visura troppo vecchia.',
        ]);

        $this->service()->refreshDocuments($onboarding->fresh());

        $this->assertFalse($onboarding->fresh()->documents()->firstOrFail()->isSatisfied());
    }

    // ------------------------------------------------------------------
    // Appuntamento: due date
    // ------------------------------------------------------------------

    /**
     * Il controllo centrale: una proposta del cliente NON è un appuntamento
     * preso.
     */
    public function test_la_proposta_del_cliente_non_fissa_l_appuntamento(): void
    {
        $onboarding = $this->service()->start($this->client, $this->admin);

        $proposta = Carbon::now()->addWeek()->setTime(10, 0);

        $onboarding = $this->service()->proposeAppointment(
            $onboarding,
            $proposta,
            'Preferiamo la mattina.'
        );

        $this->assertSame(OnboardingStatus::AppuntamentoDaConfermare, $onboarding->status);
        $this->assertNotNull($onboarding->appointment_proposed_at);
        $this->assertNull(
            $onboarding->appointment_at,
            'Una proposta non è un appuntamento: con un solo campo qualcuno non si presenterebbe.'
        );
        $this->assertTrue($onboarding->hasPendingProposal());
        $this->assertFalse($onboarding->hasConfirmedAppointment());
    }

    public function test_lo_studio_conferma_la_data_proposta(): void
    {
        $onboarding = $this->service()->start($this->client, $this->admin);
        $proposta = Carbon::now()->addWeek()->setTime(10, 0);

        $onboarding = $this->service()->proposeAppointment($onboarding, $proposta);
        $onboarding = $this->service()->confirmAppointment($onboarding, $this->admin);

        $this->assertSame(OnboardingStatus::AppuntamentoFissato, $onboarding->status);
        $this->assertTrue($onboarding->hasConfirmedAppointment());
        $this->assertFalse($onboarding->hasPendingProposal());
        $this->assertSame($this->admin->id, $onboarding->appointment_confirmed_by);
        $this->assertSame(
            $proposta->toDateTimeString(),
            $onboarding->appointment_at?->toDateTimeString()
        );
    }

    /**
     * Lo studio può confermare una data diversa da quella proposta: capita, e
     * il cliente vede quella confermata.
     */
    public function test_lo_studio_puo_confermare_una_data_diversa(): void
    {
        $onboarding = $this->service()->start($this->client, $this->admin);

        $this->service()->proposeAppointment(
            $onboarding,
            Carbon::now()->addWeek()->setTime(10, 0)
        );

        $altra = Carbon::now()->addWeeks(2)->setTime(15, 30);

        $onboarding = $this->service()->confirmAppointment(
            $onboarding->fresh(),
            $this->admin,
            $altra
        );

        $this->assertSame($altra->toDateTimeString(), $onboarding->appointment_at?->toDateTimeString());
    }

    /**
     * Una nuova proposta rimette in discussione la conferma precedente:
     * altrimenti resterebbero due date valide insieme.
     */
    public function test_una_nuova_proposta_azzera_la_conferma(): void
    {
        $onboarding = $this->service()->start($this->client, $this->admin);

        $this->service()->proposeAppointment($onboarding, Carbon::now()->addWeek());
        $onboarding = $this->service()->confirmAppointment($onboarding->fresh(), $this->admin);

        $this->assertTrue($onboarding->hasConfirmedAppointment());

        $onboarding = $this->service()->proposeAppointment(
            $onboarding,
            Carbon::now()->addWeeks(3)
        );

        $this->assertNull($onboarding->appointment_at);
        $this->assertTrue($onboarding->hasPendingProposal());
    }

    public function test_una_data_passata_non_si_propone(): void
    {
        $onboarding = $this->service()->start($this->client, $this->admin);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/già passata/i');

        $this->service()->proposeAppointment($onboarding, Carbon::now()->subDay());
    }

    public function test_senza_data_non_si_conferma_nulla(): void
    {
        $onboarding = $this->service()->start($this->client, $this->admin);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/data da confermare/i');

        $this->service()->confirmAppointment($onboarding, $this->admin);
    }

    // ------------------------------------------------------------------
    // Avanzamento
    // ------------------------------------------------------------------

    /**
     * Chiudere l'analisi iniziale con documenti mancanti significa che da lì
     * in poi nessuno li chiederebbe più.
     */
    public function test_l_analisi_non_si_chiude_con_documenti_base_mancanti(): void
    {
        $onboarding = $this->service()->start($this->client, $this->admin);

        $this->service()->advance($onboarding, OnboardingStatus::AnalisiIniziale, $this->admin);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/Mancano documenti base/i');

        $this->service()->advance(
            $onboarding->fresh(),
            OnboardingStatus::SchedaCompletata,
            $this->admin
        );
    }

    public function test_con_i_documenti_a_posto_l_analisi_si_chiude(): void
    {
        ClientDocument::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'document_type_id' => $this->visura->id,
            'title' => 'Visura',
            'document_date' => now()->subDay()->toDateString(),
            'expires_at' => now()->addDays(179)->toDateString(),
            'path' => 'private/clients/1/visura.pdf',
            'original_filename' => 'visura.pdf',
            'verification_status' => ClientDocument::VERIFICATION_VERIFIED,
        ]);

        $onboarding = $this->service()->start($this->client, $this->admin);

        $this->service()->advance($onboarding, OnboardingStatus::AnalisiIniziale, $this->admin);

        $onboarding = $this->service()->advance(
            $onboarding->fresh(),
            OnboardingStatus::SchedaCompletata,
            $this->admin
        );

        $this->assertSame(OnboardingStatus::SchedaCompletata, $onboarding->status);
    }

    /**
     * L'onboarding è un percorso commerciale: capita di saltare passaggi — un
     * cliente che arriva con i documenti pronti non ha bisogno di una fase di
     * raccolta. Non è una state machine rigida.
     */
    public function test_si_possono_saltare_passaggi(): void
    {
        $onboarding = $this->service()->start($this->client, $this->admin);

        $onboarding = $this->service()->advance(
            $onboarding,
            OnboardingStatus::Valutazione,
            $this->admin
        );

        $this->assertSame(OnboardingStatus::Valutazione, $onboarding->status);
    }

    public function test_il_passaggio_finale_registra_il_completamento(): void
    {
        $onboarding = $this->service()->start($this->client, $this->admin);

        $onboarding = $this->service()->advance(
            $onboarding,
            OnboardingStatus::Convertito,
            $this->admin
        );

        $this->assertNotNull($onboarding->completed_at);
        $this->assertTrue($onboarding->status->isComplete());
    }

    /**
     * Ogni stato ha un testo per il cliente: uno stato senza spiegazione è un
     * cliente che telefona.
     *
     * NON si pretende che l'etichetta cliente differisca sempre da quella
     * interna: «Appuntamento fissato» è già italiano comprensibile, e
     * riscriverlo diverso solo per soddisfare un test peggiorerebbe il
     * prodotto. Si verifica invece ciò che conta: che il valore grezzo
     * dell'enum non finisca mai sotto gli occhi del cliente, e che la
     * descrizione sia una frase.
     */
    public function test_ogni_stato_ha_un_testo_per_il_cliente(): void
    {
        foreach (OnboardingStatus::cases() as $status) {
            $label = trim($status->clientLabel());
            $description = trim($status->clientDescription());

            $this->assertNotSame('', $label, $status->value);
            $this->assertNotSame('', $description, $status->value);

            // Nessuno snake_case nell'interfaccia del cliente.
            $this->assertStringNotContainsString('_', $label, $status->value);

            // Il valore grezzo dell'enum non deve comparire nel testo, ma il
            // controllo vale solo per i valori composti: «richiesta» e'
            // anche una parola italiana normale, e «Abbiamo ricevuto la
            // vostra richiesta» e' il testo giusto.
            if (str_contains($status->value, '_')) {
                $this->assertStringNotContainsString(
                    $status->value,
                    $label,
                    "Lo stato «{$status->value}» mostra al cliente il valore grezzo dell'enum."
                );
            }

            // La descrizione è una frase, non una parola: deve dire cosa sta
            // accadendo e cosa aspettarsi.
            $this->assertGreaterThan(
                20,
                mb_strlen($description),
                "La descrizione dello stato «{$status->value}» è troppo breve per spiegare qualcosa."
            );
        }
    }

    // ------------------------------------------------------------------
    // Rotte e isolamento
    // ------------------------------------------------------------------

    public function test_la_pagina_mostra_il_percorso_e_i_testi_per_il_cliente(): void
    {
        $this->service()->start($this->client, $this->admin);

        $this->actingAs($this->admin)
            ->get(route('clients.onboarding.show', $this->client))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Clients/Onboarding/Show')
                ->where('onboarding.status', 'richiesta')
                ->has('onboarding.documents', 1)
                ->has('clientTexts')
            );
    }

    public function test_la_pagina_funziona_anche_senza_percorso_aperto(): void
    {
        $this->actingAs($this->admin)
            ->get(route('clients.onboarding.show', $this->client))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('onboarding', null));
    }

    public function test_un_operatore_non_apre_l_avvio_di_un_altro_cliente(): void
    {
        $editor = User::factory()->editor()->create(['must_change_password' => false]);

        $this->actingAs($editor)
            ->get(route('clients.onboarding.show', $this->client))
            ->assertForbidden();
    }

    public function test_un_percorso_di_un_altro_cliente_non_si_fa_avanzare(): void
    {
        $altroCliente = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Azienda B',
            'company_size' => 'micro',
        ]);

        $altrui = $this->service()->start($altroCliente, $this->admin);

        $this->actingAs($this->admin)
            ->post(route('clients.onboarding.advance', [$this->client, $altrui]), [
                'status' => OnboardingStatus::Valutazione->value,
            ])
            ->assertNotFound();
    }

    public function test_il_viewer_non_modifica_il_percorso(): void
    {
        $onboarding = $this->service()->start($this->client, $this->admin);

        $viewer = User::factory()->viewer()->create(['must_change_password' => false]);

        ClientUserAssignment::query()->create([
            'user_id' => $viewer->id,
            'client_id' => $this->client->id,
            'assigned_by' => $this->admin->id,
        ]);

        $this->actingAs($viewer)
            ->get(route('clients.onboarding.show', $this->client))
            ->assertOk();

        $this->actingAs($viewer)
            ->post(route('clients.onboarding.advance', [$this->client, $onboarding]), [
                'status' => OnboardingStatus::Valutazione->value,
            ])
            ->assertForbidden();
    }

    // ------------------------------------------------------------------
    // §3.11 Predisposizioni per le integrazioni
    // ------------------------------------------------------------------

    /**
     * L'interfaccia esiste e ha un'implementazione registrata: il giorno in
     * cui si collega il gestionale del cliente o il cassetto fiscale, il
     * resto della piattaforma non deve cambiare.
     */
    public function test_la_sorgente_fatture_predefinita_e_il_caricamento_manuale(): void
    {
        $source = app(InvoiceSourceConnector::class);

        $this->assertSame('Caricamento manuale', $source->label());
        $this->assertTrue($source->isAvailable());

        // Non elenca e non recupera nulla: i file li porta l'operatore o il
        // cliente. È la descrizione corretta di questa sorgente, non un
        // segnaposto vuoto.
        $application = new GrantApplication;

        $this->assertSame([], $source->listAvailable($application));
        $this->assertNull($source->fetch($application, 'qualunque'));
    }

    /**
     * `external_ref` sui clienti: identificativo del soggetto negli altri
     * moduli FIANCA. Nessuna logica oggi, ma unico — due clienti con lo
     * stesso riferimento esterno renderebbero ambigua la corrispondenza.
     */
    public function test_il_riferimento_esterno_del_cliente_e_unico(): void
    {
        $this->client->update(['external_ref' => 'FIANCA-001']);

        $altroCliente = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Azienda B',
            'company_size' => 'micro',
        ]);

        $this->expectException(UniqueConstraintViolationException::class);

        $altroCliente->update(['external_ref' => 'FIANCA-001']);
    }
}
