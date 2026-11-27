<?php

namespace Tests\Feature\Grants;

use App\Enums\ExpenseNature;
use App\Enums\ExpenseStatus;
use App\Mail\SupplierReleaseRequestMail;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\DocumentType;
use App\Models\Expense;
use App\Models\ExpensePayment;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\Procurement;
use App\Models\Supplier;
use App\Models\SupplierRelease;
use App\Models\User;
use App\Services\Grants\ProcurementService;
use App\Services\Grants\SupplierReleaseService;
use Database\Seeders\DocumentTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\TestCase;

/**
 * La liberatoria del fornitore, dalla pagina dell'acquisto al link pubblico.
 *
 * Quello che si difende:
 *
 * - **il facsimile si apre e dice che è un facsimile**, con i dati giusti e
 *   senza i pagamenti respinti (la liberatoria dichiara di aver INCASSATO);
 * - **«inviata» solo se l'email è partita**: al contrario, un guasto della
 *   posta lascerebbe la liberatoria inviata a un fornitore che non ha niente;
 * - **il link pubblico mostra solo a chi è rivolto**, si usa una volta, e
 *   quando non funziona dice perché;
 * - **il token non arriva alla pagina dello studio**: chi lo vede potrebbe
 *   caricare al posto del fornitore.
 */
class SupplierReleasePageTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private GrantApplication $pratica;

    private Procurement $acquisto;

    private Expense $fattura;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        $this->seed(DocumentTypeSeeder::class);

        $this->admin = User::factory()->admin()->create();

        $cliente = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Alfa S.r.l.',
            'company_size' => 'micro',
        ]);

        $programma = GrantProgram::query()->create([
            'tenant_id' => 'default',
            'name' => 'MiniPIA',
            'authority' => 'Regione Puglia',
            'is_active' => true,
        ]);

        $this->pratica = GrantApplication::query()->create([
            'tenant_id' => 'default',
            'client_id' => $cliente->id,
            'grant_program_id' => $programma->id,
            'code' => 'PR-1',
            'created_by' => $this->admin->id,
        ]);

        $fornitore = Supplier::query()->create([
            'tenant_id' => 'default',
            'client_id' => $cliente->id,
            'name' => 'Officine Beta S.p.A.',
            'vat_number' => '09876543210',
        ]);

        $this->acquisto = app(ProcurementService::class)->create($this->pratica, [
            'description' => 'Tornio CNC',
            'contract_amount' => 10000,
            'nature' => ExpenseNature::BeneFisico->value,
            'supplier_id' => $fornitore->id,
        ], $this->admin);

        $this->fattura = Expense::query()->create([
            'tenant_id' => 'default',
            'grant_application_id' => $this->pratica->id,
            'procurement_id' => $this->acquisto->id,
            'invoice_number' => 'FT-77',
            'invoice_date' => '2026-11-10',
            'taxable_amount' => 10000,
            'vat_amount' => 2200,
            'total_amount' => 12200,
            'status' => ExpenseStatus::Caricata,
            'source' => 'manual',
        ]);

        ExpensePayment::query()->create([
            'expense_id' => $this->fattura->id,
            'paid_at' => '2026-11-15',
            'amount' => 12200,
            'method' => 'bonifico',
            'bank_reference' => 'CRO-BUONO',
            'verification_status' => ExpensePayment::VERIFICATION_VERIFIED,
        ]);
    }

    private function rotta(string $nome): string
    {
        return route("grant-applications.dossier.release.{$nome}", [$this->pratica, $this->acquisto]);
    }

    private function aperta(): SupplierRelease
    {
        return app(SupplierReleaseService::class)->open($this->acquisto, $this->admin);
    }

    // ------------------------------------------------------------------
    // Il facsimile
    // ------------------------------------------------------------------

    public function test_aprire_due_volte_non_duplica(): void
    {
        $this->actingAs($this->admin)->post($this->rotta('open'))->assertSessionHas('success');
        $this->actingAs($this->admin)->post($this->rotta('open'))->assertSessionHas('success');

        $this->assertSame(1, SupplierRelease::query()->count());
    }

    public function test_il_facsimile_si_scarica_ed_e_un_pdf(): void
    {
        $this->aperta();

        $risposta = $this->actingAs($this->admin)->get($this->rotta('facsimile'))->assertOk();

        $this->assertSame('application/pdf', $risposta->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $risposta->getContent());
        $this->assertStringContainsString('%%EOF', $risposta->getContent());
    }

    public function test_il_facsimile_dice_che_e_un_facsimile_e_porta_i_dati(): void
    {
        // Un pagamento respinto: non deve comparire.
        ExpensePayment::query()->create([
            'expense_id' => $this->fattura->id,
            'paid_at' => '2026-11-16',
            'amount' => 999,
            'method' => 'bonifico',
            'bank_reference' => 'CRO-RESPINTO',
            'verification_status' => ExpensePayment::VERIFICATION_REJECTED,
        ]);

        /*
         * Il PDF è compresso: si apre il contenuto da cui nasce, la stessa
         * vista con gli stessi dati.
         */
        $html = view('pdf.supplier-release', app(SupplierReleaseService::class)->facsimileData($this->aperta()))->render();

        $this->assertStringContainsString('FACSIMILE', $html);
        $this->assertStringContainsString('Officine Beta S.p.A.', $html);
        $this->assertStringContainsString('FT-77', $html);
        $this->assertStringContainsString('CRO-BUONO', $html);
        $this->assertStringNotContainsString('CRO-RESPINTO', $html);
        $this->assertStringContainsString('se l\'Avviso prevede un modello proprio', $html);
    }

    public function test_il_modello_del_bando_vince_sul_testo_di_cortesia(): void
    {
        $this->pratica->program->update(['supplier_release_template' => 'TESTO-DEL-BANDO']);

        $html = view('pdf.supplier-release', app(SupplierReleaseService::class)->facsimileData($this->aperta()))->render();

        $this->assertStringContainsString('TESTO-DEL-BANDO', $html);
        $this->assertStringNotContainsString('se l\'Avviso prevede un modello proprio', $html);
    }

    // ------------------------------------------------------------------
    // L'invio
    // ------------------------------------------------------------------

    public function test_l_invio_manda_facsimile_e_link_e_segna_inviata(): void
    {
        Mail::fake();
        $this->aperta();

        $this->actingAs($this->admin)
            ->post($this->rotta('send'), ['email' => 'amministrazione@beta.example'])
            ->assertSessionHas('success');

        $liberatoria = SupplierRelease::query()->firstOrFail();

        $this->assertSame(SupplierRelease::STATUS_SENT, $liberatoria->status);
        $this->assertNotNull($liberatoria->upload_token);

        Mail::assertSent(SupplierReleaseRequestMail::class, function (SupplierReleaseRequestMail $mail) use ($liberatoria): bool {
            return $mail->hasTo('amministrazione@beta.example')
                && str_contains($mail->uploadUrl, $liberatoria->upload_token)
                && str_starts_with($mail->pdf, '%PDF');
        });
    }

    public function test_se_l_email_non_parte_non_risulta_inviata(): void
    {
        $this->aperta();

        Mail::shouldReceive('to')->andThrow(new RuntimeException('SMTP non raggiungibile'));

        $this->actingAs($this->admin)
            ->post($this->rotta('send'), ['email' => 'amministrazione@beta.example'])
            ->assertSessionHas('error', fn (string $m): bool => str_contains($m, 'NON risulta inviata'));

        $this->assertSame(SupplierRelease::STATUS_REQUESTED, SupplierRelease::query()->firstOrFail()->status);
    }

    public function test_il_token_non_arriva_alla_pagina_dello_studio(): void
    {
        Mail::fake();
        $this->aperta();
        $this->actingAs($this->admin)->post($this->rotta('send'), ['email' => 'a@beta.example']);

        $token = SupplierRelease::query()->firstOrFail()->upload_token;

        $this->actingAs($this->admin)
            ->get(route('grant-applications.dossier.show', [$this->pratica, $this->acquisto]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('release.record.link_active', true)
                ->where('release.record.status', SupplierRelease::STATUS_SENT))
            ->assertDontSee($token);
    }

    // ------------------------------------------------------------------
    // Il link pubblico
    // ------------------------------------------------------------------

    private function link(): string
    {
        $liberatoria = app(SupplierReleaseService::class)->issueUploadLink($this->aperta());

        return $liberatoria->upload_token;
    }

    public function test_la_pagina_pubblica_mostra_solo_a_chi_e_rivolta(): void
    {
        $token = $this->link();

        $risposta = $this->get(route('supplier-release.upload', $token))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Public/SupplierRelease')
                ->where('problem', null)
                ->where('companyName', 'Alfa S.r.l.')
                ->where('procurementDescription', 'Tornio CNC'));

        // Niente importi e niente fatture: chi trova il link vede a chi è rivolto.
        $this->assertStringNotContainsString('FT-77', $risposta->getContent());
        $this->assertStringNotContainsString('12200', $risposta->getContent());
    }

    public function test_il_fornitore_carica_una_volta_sola(): void
    {
        $token = $this->link();

        $this->post(route('supplier-release.upload.store', $token), [
            'file' => UploadedFile::fake()->createWithContent('liberatoria.pdf', "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\n%%EOF\n"),
        ])->assertSessionHas('success');

        $liberatoria = SupplierRelease::query()->firstOrFail();

        $this->assertSame(SupplierRelease::STATUS_RECEIVED, $liberatoria->status);
        $this->assertNotNull($liberatoria->upload_token_used_at);

        $documento = ClientDocument::query()->findOrFail($liberatoria->signed_document_id);
        $this->assertSame(ClientDocument::SOURCE_SUPPLIER_LINK, $documento->source);

        // Il secondo tentativo dice perché non va.
        $this->post(route('supplier-release.upload.store', $token), [
            'file' => UploadedFile::fake()->createWithContent('altra.pdf', "%PDF-1.4\n%%EOF\n"),
        ])->assertSessionHas('error', fn (string $m): bool => str_contains($m, 'già stato usato'));

        $this->assertSame(1, ClientDocument::query()->where('source', ClientDocument::SOURCE_SUPPLIER_LINK)->count());
    }

    public function test_un_link_scaduto_lo_dice(): void
    {
        $token = $this->link();
        SupplierRelease::query()->update(['upload_token_expires_at' => Carbon::yesterday()]);

        $this->get(route('supplier-release.upload', $token))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('problem', fn (string $p): bool => str_contains($p, 'scaduto')));
    }

    public function test_un_token_inventato_non_apre_niente(): void
    {
        $this->get(route('supplier-release.upload', str_repeat('x', 64)))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('problem', 'Il link non è valido.')
                ->where('companyName', null));
    }

    // ------------------------------------------------------------------
    // Ricezione, verifica, rifiuto
    // ------------------------------------------------------------------

    public function test_non_si_registra_come_firmato_un_documento_di_un_altra_azienda(): void
    {
        $this->aperta();

        $altra = Client::query()->create(['tenant_id' => 'default', 'company_name' => 'Gamma', 'company_size' => 'micro']);
        $estraneo = ClientDocument::query()->create([
            'tenant_id' => 'default',
            'client_id' => $altra->id,
            'document_type_id' => DocumentType::query()->where('code', 'liberatoria_fornitore')->value('id'),
            'title' => 'Liberatoria di un altro',
            'version' => 1,
            'is_current' => true,
            'disk' => 'local',
            'path' => 'x/y.pdf',
            'original_filename' => 'y.pdf',
            'source' => ClientDocument::SOURCE_STAFF,
            'verification_status' => ClientDocument::VERIFICATION_PENDING,
        ]);

        $this->actingAs($this->admin)
            ->post($this->rotta('receive'), ['client_document_id' => $estraneo->id])
            ->assertSessionHas('error');

        $this->assertNull(SupplierRelease::query()->firstOrFail()->signed_document_id);
    }

    public function test_il_rifiuto_vuole_il_motivo(): void
    {
        $this->aperta();

        $this->actingAs($this->admin)
            ->post($this->rotta('reject'), ['reason' => ''])
            ->assertSessionHasErrors('reason');
    }

    public function test_l_acquisto_di_un_altra_pratica_non_si_tocca(): void
    {
        $altraPratica = GrantApplication::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->pratica->client_id,
            'grant_program_id' => $this->pratica->grant_program_id,
            'code' => 'PR-2',
            'created_by' => $this->admin->id,
        ]);

        $this->actingAs($this->admin)
            ->post(route('grant-applications.dossier.release.open', [$altraPratica, $this->acquisto]))
            ->assertNotFound();

        $this->assertSame(0, SupplierRelease::query()->count());
    }
}
