<?php

namespace Tests\Feature\Grants;

use App\Enums\ExpenseNature;
use App\Enums\GrantPhase;
use App\Enums\ProcurementDocumentRole;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\ClientParticipation;
use App\Models\DocumentType;
use App\Models\GrantApplication;
use App\Models\GrantDocumentRequirement;
use App\Models\GrantProgram;
use App\Models\Procurement;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Grants\GrantApplicationService;
use App\Services\Grants\ProcurementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\TestCase;

/**
 * Due requisiti che dipendono da un fatto della pratica.
 *
 * - **la soglia d'investimento** su un requisito documentale (la dichiarazione
 *   DNSH sopra una certa soglia): sotto non si chiede, sopra sì, e se
 *   l'investimento non è noto si chiede comunque, dicendo perché;
 * - **la perizia giurata** quando il fornitore è un'impresa collegata.
 *
 * In entrambi i casi la soglia o l'obbligo sono dati del bando, non costanti:
 * qui si verifica che vengano APPLICATI, non quanto valgano.
 */
class ConditionalRequirementsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Client $cliente;

    private GrantProgram $programma;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->admin = User::factory()->admin()->create();

        $this->cliente = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Alfa S.r.l.',
            'company_size' => 'micro',
            'vat_number' => '01234567890',
        ]);

        $this->programma = GrantProgram::query()->create([
            'tenant_id' => 'default',
            'name' => 'MiniPIA',
            'authority' => 'Regione Puglia',
            'is_active' => true,
        ]);
    }

    private function pratica(?float $investimento): GrantApplication
    {
        return GrantApplication::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->cliente->id,
            'grant_program_id' => $this->programma->id,
            'code' => 'PR-'.uniqid(),
            'planned_investment_amount' => $investimento,
            'created_by' => $this->admin->id,
        ]);
    }

    private function requisitoDnsh(float $soglia): GrantDocumentRequirement
    {
        $tipo = DocumentType::query()->firstOrCreate(
            ['code' => 'dichiarazione_dnsh'],
            ['name' => 'Dichiarazione DNSH']
        );

        return $this->programma->documentRequirements()->create([
            'document_type_id' => $tipo->id,
            'phase' => GrantPhase::Application->value,
            'is_mandatory' => true,
            'min_investment_amount' => $soglia,
            'scope' => GrantDocumentRequirement::SCOPE_SPECIFIC,
            'is_active' => true,
        ]);
    }

    private function richiesti(GrantApplication $pratica): Collection
    {
        app(GrantApplicationService::class)->syncRequiredDocuments($pratica, $this->admin);

        return $pratica->documents()->get();
    }

    // ------------------------------------------------------------------
    // La soglia d'investimento
    // ------------------------------------------------------------------

    public function test_sotto_soglia_la_dichiarazione_non_si_chiede(): void
    {
        $this->requisitoDnsh(250000);

        $this->assertCount(0, $this->richiesti($this->pratica(180000)));
    }

    public function test_sopra_soglia_si_chiede_e_si_dice_perche(): void
    {
        $this->requisitoDnsh(250000);

        $documenti = $this->richiesti($this->pratica(300000));

        $this->assertCount(1, $documenti);
        $this->assertStringContainsString('raggiunge la soglia', (string) $documenti->first()->note);
    }

    public function test_alla_soglia_esatta_si_chiede(): void
    {
        $this->requisitoDnsh(250000);

        $this->assertCount(1, $this->richiesti($this->pratica(250000)));
    }

    public function test_senza_investimento_noto_si_chiede_in_via_prudenziale(): void
    {
        $this->requisitoDnsh(250000);

        /*
         * Zero farebbe risultare «sotto soglia» una pratica di cui non si sa
         * ancora niente: il verso prudente è chiedere.
         */
        $documenti = $this->richiesti($this->pratica(null));

        $this->assertCount(1, $documenti);
        $this->assertStringContainsString('in via prudenziale', (string) $documenti->first()->note);
    }

    public function test_un_requisito_senza_soglia_si_chiede_sempre(): void
    {
        $tipo = DocumentType::query()->firstOrCreate(['code' => 'visura_camerale'], ['name' => 'Visura']);

        $this->programma->documentRequirements()->create([
            'document_type_id' => $tipo->id,
            'phase' => GrantPhase::Application->value,
            'is_mandatory' => true,
            'scope' => GrantDocumentRequirement::SCOPE_SPECIFIC,
            'is_active' => true,
        ]);

        $this->assertCount(1, $this->richiesti($this->pratica(1000)));
    }

    // ------------------------------------------------------------------
    // La perizia giurata
    // ------------------------------------------------------------------

    private function acquistoDa(Supplier $fornitore): Procurement
    {
        return app(ProcurementService::class)->create($this->pratica(100000), [
            'description' => 'Macchinario',
            'nature' => ExpenseNature::BeneFisico->value,
            'supplier_id' => $fornitore->id,
        ], $this->admin);
    }

    private function fornitore(string $partitaIva): Supplier
    {
        return Supplier::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->cliente->id,
            'name' => 'Fornitore '.$partitaIva,
            'vat_number' => $partitaIva,
        ]);
    }

    private function collegata(string $partitaIva): Client
    {
        $collegata = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Beta S.r.l.',
            'company_size' => 'micro',
            'vat_number' => $partitaIva,
        ]);

        ClientParticipation::query()->create([
            'tenant_id' => 'default',
            'owner_client_id' => $this->cliente->id,
            'direction' => ClientParticipation::DIRECTION_OUT,
            'participated_client_id' => $collegata->id,
            'participated_name' => $collegata->company_name,
            'ownership_percent' => 80,
            'source' => ClientParticipation::SOURCE_MANUAL,
        ]);

        return $collegata;
    }

    private function passoPerizia(Procurement $acquisto): ?array
    {
        return collect(app(ProcurementService::class)->checklist($acquisto->refresh()))
            ->firstWhere('key', 'perizia_giurata');
    }

    public function test_un_fornitore_terzo_non_chiede_la_perizia(): void
    {
        $acquisto = $this->acquistoDa($this->fornitore('09876543210'));

        // Un passo «non applicabile» su ogni acquisto da terzi sarebbe rumore.
        $this->assertNull($this->passoPerizia($acquisto));
    }

    public function test_un_fornitore_collegato_chiede_la_perizia_e_blocca(): void
    {
        $this->collegata('IT 55555555555');

        // La partita IVA si confronta normalizzata: prefisso e spazi non contano.
        $acquisto = $this->acquistoDa($this->fornitore('55555555555'));

        $passo = $this->passoPerizia($acquisto);

        $this->assertNotNull($passo);
        $this->assertSame('mancante', $passo['status']);
        $this->assertFalse($passo['optional']);
        $this->assertStringContainsString('Va verificato sull', $passo['note']);
        $this->assertFalse(app(ProcurementService::class)->mandatoryStepsSatisfied($acquisto));
    }

    public function test_con_la_perizia_il_passo_e_soddisfatto(): void
    {
        $this->collegata('55555555555');
        $acquisto = $this->acquistoDa($this->fornitore('55555555555'));

        $tipo = DocumentType::query()->firstOrCreate(['code' => 'perizia_giurata_collegate'], ['name' => 'Perizia']);
        $documento = ClientDocument::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->cliente->id,
            'document_type_id' => $tipo->id,
            'title' => 'Perizia',
            'version' => 1,
            'is_current' => true,
            'disk' => 'local',
            'path' => 'x/perizia.pdf',
            'original_filename' => 'perizia.pdf',
            'source' => 'staff_upload',
            'verification_status' => 'pending',
        ]);

        app(ProcurementService::class)->attach($acquisto, $documento, ProcurementDocumentRole::PeriziaGiurata, $this->admin);

        $this->assertSame('caricato', $this->passoPerizia($acquisto)['status']);
    }

    public function test_il_bando_puo_dire_che_la_perizia_non_serve(): void
    {
        $this->programma->update(['requires_sworn_appraisal_related' => false]);
        $this->collegata('55555555555');

        $passo = $this->passoPerizia($this->acquistoDa($this->fornitore('55555555555')));

        $this->assertTrue($passo['optional']);
        $this->assertStringContainsString('non serve', $passo['note']);
    }

    public function test_con_il_gruppo_incompleto_non_si_esclude(): void
    {
        // Una collegata conosciuta solo per nome: il gruppo non è completo.
        ClientParticipation::query()->create([
            'tenant_id' => 'default',
            'owner_client_id' => $this->cliente->id,
            'direction' => ClientParticipation::DIRECTION_OUT,
            'participated_client_id' => null,
            'participated_name' => 'Controllata Esterna S.r.l.',
            'ownership_percent' => 80,
            'source' => ClientParticipation::SOURCE_MANUAL,
        ]);

        $passo = $this->passoPerizia($this->acquistoDa($this->fornitore('09876543210')));

        /*
         * Tacere sarebbe dichiarare «non collegato» su un gruppo di cui manca
         * un pezzo. Ma non blocca: non si sa.
         */
        $this->assertNotNull($passo);
        $this->assertSame('da_verificare', $passo['status']);
        $this->assertTrue($passo['optional']);
        $this->assertStringContainsString('Controllata Esterna', $passo['note']);
    }

    public function test_la_perizia_non_conta_per_l_effetto_incentivazione(): void
    {
        // Una stima del valore, non un impegno di spesa.
        $this->assertFalse(ProcurementDocumentRole::PeriziaGiurata->mustFollowApplication());
    }
}
