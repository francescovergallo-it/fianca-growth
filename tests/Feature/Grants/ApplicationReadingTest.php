<?php

namespace Tests\Feature\Grants;

use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\DocumentType;
use App\Models\GrantApplication;
use App\Models\GrantApplicationTechnicalRequirement;
use App\Models\GrantProgram;
use App\Models\InvestmentPlanVersion;
use App\Models\User;
use App\Services\Grants\GrantApplicationService;
use Database\Seeders\DocumentTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * La lettura assistita della domanda proponente (§11.1).
 *
 * Quello che si difende: niente di vigente cambia. Le voci diventano una BOZZA
 * del piano, i titoli SUGGERIMENTI, il cronoprogramma una PROPOSTA scritta
 * nella motivazione. Una voce con un capitolo che il bando non ha non si
 * inventa. E senza consenso — dell'impresa o di chi lancia — non parte niente.
 */
class ApplicationReadingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Client $client;

    private GrantApplication $pratica;

    private array $risposta = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        config([
            'services.gemini.api_key' => 'chiave-di-prova',
            'services.gemini.model' => 'gemini-2.5-flash',
            'fianca.ai.provider' => 'gemini_api',
            'fianca.ai.rate_limit_per_minute' => 60,
        ]);

        Storage::fake('local');
        $this->seed(DocumentTypeSeeder::class);

        $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
        RateLimiter::clear('ai:'.$this->admin->id);

        $this->client = Client::query()->create(['tenant_id' => 'default', 'company_name' => 'Rossi S.r.l.', 'company_size' => 'micro']);
        $this->client->grantAiConsent($this->admin, 'Consenso per i test.');

        $programma = GrantProgram::factory()->create(['name' => 'MiniPIA']);
        $programma->expenseCategories()->create(['code' => 'MAC', 'name' => 'Macchinari', 'sort_order' => 1, 'is_active' => true]);
        $programma->expenseCategories()->create(['code' => 'OPE', 'name' => 'Opere murarie', 'sort_order' => 2, 'is_active' => true]);

        $this->pratica = app(GrantApplicationService::class)->create([
            'client_id' => $this->client->id,
            'grant_program_id' => $programma->id,
            'code' => 'PR-1',
        ], $this->admin);

        Http::fake([
            'generativelanguage.googleapis.com/*' => fn () => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => (string) json_encode($this->risposta)]]]]],
                'usageMetadata' => ['promptTokenCount' => 100, 'candidatesTokenCount' => 50],
            ]),
        ]);
    }

    private function domanda(): ClientDocument
    {
        Storage::disk('local')->put('private/clients/1/domanda.pdf', '%PDF-1.4 domanda di prova');

        return ClientDocument::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'document_type_id' => DocumentType::query()->where('code', 'domanda_presentata')->value('id'),
            'title' => 'Domanda MiniPIA',
            'version' => 1,
            'is_current' => true,
            'disk' => 'local',
            'path' => 'private/clients/1/domanda.pdf',
            'original_filename' => 'domanda.pdf',
            'mime_type' => 'application/pdf',
            'source' => ClientDocument::SOURCE_STAFF,
            'verification_status' => ClientDocument::VERIFICATION_PENDING,
        ]);
    }

    private function leggi(bool $consenso = true)
    {
        return $this->actingAs($this->admin)->post(
            route('grant-applications.dossier.import.read-application', $this->pratica),
            ['consent' => $consenso ? '1' : '0']
        );
    }

    private function rispostaTipo(): array
    {
        return [
            'items' => [
                ['chapter_code' => 'MAC', 'description' => 'Tornio CNC', 'amount' => '80000.00', 'supplier_name' => 'Officine Beta'],
                ['chapter_code' => 'OPE', 'description' => 'Pavimentazione', 'amount' => 15000, 'supplier_name' => ''],
                // Un capitolo che il bando non ha: non si inventa.
                ['chapter_code' => 'XYZ', 'description' => 'Consulenza marketing', 'amount' => 5000],
            ],
            'investment_start_date' => '2026-01-10',
            'investment_end_date' => '2027-01-09',
            'schedule' => [['phase' => 'Acquisto macchinari', 'start_date' => '2026-02-01', 'end_date' => '2026-06-30']],
            'technical_titles' => ['SCIA', 'Agibilità'],
        ];
    }

    public function test_le_voci_diventano_una_bozza_che_non_e_vigente(): void
    {
        $this->domanda();
        $this->risposta = $this->rispostaTipo();

        $this->leggi()->assertSessionHas('success', fn (string $m): bool => str_contains($m, '2 voci nella bozza'));

        $bozza = InvestmentPlanVersion::query()->firstOrFail();

        $this->assertTrue($bozza->is_draft);
        $this->assertFalse($bozza->is_current);
        $this->assertSame(InvestmentPlanVersion::SOURCE_AI, $bozza->source);
        $this->assertSame(2, $bozza->items()->count());
        $this->assertSame(80000.0, (float) $bozza->items()->where('description', 'Tornio CNC')->value('planned_amount'));
    }

    public function test_una_voce_con_un_capitolo_sconosciuto_si_dichiara_e_non_si_inventa(): void
    {
        $this->domanda();
        $this->risposta = $this->rispostaTipo();

        $this->leggi()->assertSessionHas('success', fn (string $m): bool => str_contains($m, '1 voci da aggiungere a mano'));

        $bozza = InvestmentPlanVersion::query()->firstOrFail();

        $this->assertSame(0, $bozza->items()->where('description', 'Consulenza marketing')->count());
        $this->assertStringContainsString('Consulenza marketing', (string) $bozza->reason);
    }

    public function test_il_cronoprogramma_e_una_proposta_e_non_tocca_la_pratica(): void
    {
        $this->domanda();
        $this->risposta = $this->rispostaTipo();

        $this->leggi();

        $this->pratica->refresh();
        $this->assertNull($this->pratica->investment_start_date);
        $this->assertNull($this->pratica->investment_end_date);

        $motivo = (string) InvestmentPlanVersion::query()->firstOrFail()->reason;
        $this->assertStringContainsString('2026-01-10 → 2027-01-09', $motivo);
        $this->assertStringContainsString('Acquisto macchinari', $motivo);
        $this->assertStringContainsString('DA CONTROLLARE', $motivo);
    }

    public function test_i_titoli_diventano_suggerimenti(): void
    {
        $this->domanda();
        $this->risposta = $this->rispostaTipo();

        $this->leggi();

        $titoli = GrantApplicationTechnicalRequirement::query()->where('grant_application_id', $this->pratica->id)->get();

        $this->assertCount(2, $titoli);
        $this->assertTrue($titoli->every(fn ($t): bool => $t->isSuggestion()));
    }

    public function test_senza_la_conferma_di_chi_lancia_non_parte(): void
    {
        $this->domanda();
        $this->risposta = $this->rispostaTipo();

        $this->leggi(false)->assertSessionHasErrors('consent');

        Http::assertNothingSent();
        $this->assertSame(0, InvestmentPlanVersion::query()->count());
    }

    public function test_senza_il_consenso_dell_impresa_non_parte(): void
    {
        $this->client->revokeAiConsent($this->admin, 'Revocato per il test.');
        $this->domanda();
        $this->risposta = $this->rispostaTipo();

        $this->leggi()->assertSessionHas('error', fn (string $m): bool => str_contains($m, 'La lettura non è partita'));

        Http::assertNothingSent();
        $this->assertSame(0, InvestmentPlanVersion::query()->count());
    }

    public function test_senza_domanda_in_archivio_lo_dice(): void
    {
        $this->leggi()->assertSessionHas('error', fn (string $m): bool => str_contains($m, 'domanda presentata'));
    }

    public function test_date_assurde_e_importi_non_numerici_si_scartano(): void
    {
        $this->domanda();
        $this->risposta = [
            'items' => [['chapter_code' => 'MAC', 'description' => 'Tornio', 'amount' => 'ottantamila']],
            'investment_start_date' => '1850-01-01',
            'investment_end_date' => 'domani',
            'schedule' => [],
            'technical_titles' => [],
        ];

        /*
         * Un importo illeggibile non diventa una voce da 0 €: senza nessuna
         * voce valida non nasce nemmeno la bozza, e il messaggio lo dice.
         */
        $this->leggi()->assertSessionHas('success', fn (string $m): bool => str_contains($m, '0 voci nella bozza')
            && str_contains($m, '1 voci da aggiungere a mano'));

        $this->assertSame(0, InvestmentPlanVersion::query()->count());
    }

    public function test_chi_legge_non_lancia_la_lettura(): void
    {
        $this->domanda();
        $lettore = User::factory()->viewer()->create();
        $lettore->assignedClients()->attach($this->client->id);

        $this->actingAs($lettore)
            ->post(route('grant-applications.dossier.import.read-application', $this->pratica), ['consent' => '1'])
            ->assertForbidden();

        Http::assertNothingSent();
    }
}
