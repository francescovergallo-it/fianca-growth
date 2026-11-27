<?php

namespace Tests\Feature\Documents;

use App\Enums\AuditAction;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\Delegation;
use App\Models\DocumentType;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\InvestmentPlanVersion;
use App\Models\SignatureAsset;
use App\Models\SignatureUsage;
use App\Models\User;
use App\Services\Grants\GrantApplicationService;
use App\Services\Grants\InvestmentPlanService;
use Database\Seeders\DocumentTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Timbro e firma grafica del cliente: i due usi autorizzati il 27/11/2026.
 *
 * Ogni test difende una regola del parere:
 *
 * - **cifrati** sul disco, mai un indirizzo pubblico;
 * - **il cliente non li rivede** dopo il caricamento;
 * - **permesso dedicato**, che nemmeno l'admin ha per ruolo;
 * - **delega in vigore** che autorizzi esplicitamente l'uso e nomini
 *   l'operatore; **conferma esplicita**; **registro** di ogni uso;
 * - il modulo firmato **non arriva all'archivio del cliente**.
 */
class SignatureModuleTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $operatore;

    private User $cliente;

    private Client $azienda;

    private GrantApplication $pratica;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        $this->seed(DocumentTypeSeeder::class);

        config(['fianca.signature_module_enabled' => true, 'finanza.documents.disk' => 'local']);

        $this->admin = User::factory()->admin()->create(['must_change_password' => false]);

        $this->azienda = Client::query()->create(['tenant_id' => 'default', 'company_name' => 'Azienda Mia', 'company_size' => 'micro']);

        $this->operatore = User::factory()->editor()->create(['must_change_password' => false, 'name' => 'Operatore Autorizzato']);
        $this->operatore->assignedClients()->attach($this->azienda->id);
        $this->operatore->forceFill(['can_use_client_signatures' => true])->save();

        $this->cliente = User::factory()->clientUser($this->azienda->id)->create(['must_change_password' => false]);

        $programma = GrantProgram::factory()->create(['name' => 'MiniPIA']);
        $capitolo = $programma->expenseCategories()->create(['code' => 'MAC', 'name' => 'Macchinari', 'sort_order' => 1, 'is_active' => true]);

        $this->pratica = app(GrantApplicationService::class)->create([
            'client_id' => $this->azienda->id,
            'grant_program_id' => $programma->id,
            'code' => 'PR-1',
        ], $this->admin);

        app(InvestmentPlanService::class)->createVersion(
            $this->pratica,
            InvestmentPlanVersion::KIND_SUBMITTED,
            [['grant_expense_category_id' => $capitolo->id, 'description' => 'Tornio', 'planned_amount' => 10000]],
            $this->admin
        );
    }

    private function png(string $nome = 'timbro.png'): UploadedFile
    {
        $immagine = imagecreatetruecolor(60, 30);
        imagefill($immagine, 0, 0, imagecolorallocate($immagine, 200, 0, 0));
        ob_start();
        imagepng($immagine);
        $byte = (string) ob_get_clean();
        imagedestroy($immagine);

        return UploadedFile::fake()->createWithContent($nome, $byte);
    }

    private function caricaDalCliente(string $tipo = 'timbro'): SignatureAsset
    {
        $this->actingAs($this->cliente)
            ->post(route('client-area.signatures.store'), ['kind' => $tipo, 'file' => $this->png()])
            ->assertSessionHas('success');

        return SignatureAsset::query()->where('kind', $tipo)->whereNull('revoked_at')->latest('id')->firstOrFail();
    }

    private function delega(array $extra = []): Delegation
    {
        $atto = ClientDocument::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->azienda->id,
            'document_type_id' => DocumentType::query()->where('code', 'altro')->value('id'),
            'title' => 'Mandato firmato',
            'version' => 1,
            'is_current' => true,
            'disk' => 'local',
            'path' => 'x/mandato.pdf',
            'original_filename' => 'mandato.pdf',
            'source' => ClientDocument::SOURCE_STAFF,
            'verification_status' => ClientDocument::VERIFICATION_PENDING,
        ]);

        return Delegation::query()->create(array_merge([
            'tenant_id' => 'default',
            'client_id' => $this->azienda->id,
            'grantor_name' => 'Mario Rossi',
            'grantor_role' => 'Legale rappresentante',
            'agent_user_id' => $this->operatore->id,
            'agent_name' => $this->operatore->name,
            'scope' => 'Uso di timbro e firma sui moduli della pratica',
            'covers_signature_use' => true,
            'valid_from' => now()->subMonth()->toDateString(),
            'valid_to' => now()->addYear()->toDateString(),
            'signed_document_id' => $atto->id,
        ], $extra));
    }

    private function applica(Delegation $delega, User $chi, array $extra = [])
    {
        return $this->actingAs($chi)->post(route('clients.signatures.apply', $this->azienda), array_merge([
            'grant_application_id' => $this->pratica->id,
            'module' => 'piano_investimenti',
            'delegation_id' => $delega->id,
            'kinds' => ['timbro'],
            'confirm' => '1',
        ], $extra));
    }

    // ------------------------------------------------------------------
    // L'interruttore
    // ------------------------------------------------------------------

    public function test_a_modulo_spento_niente_esiste(): void
    {
        config(['fianca.signature_module_enabled' => false]);

        $this->actingAs($this->operatore)->get(route('clients.signatures.index', $this->azienda))->assertNotFound();
        $this->actingAs($this->cliente)
            ->post(route('client-area.signatures.store'), ['kind' => 'timbro', 'file' => $this->png()])
            ->assertNotFound();

        $this->assertSame(0, SignatureAsset::query()->count());
    }

    // ------------------------------------------------------------------
    // Conservazione cifrata, e il cliente non rivede
    // ------------------------------------------------------------------

    public function test_il_file_sul_disco_e_cifrato(): void
    {
        $asset = $this->caricaDalCliente();

        $sulDisco = (string) Storage::disk('local')->get($asset->path);

        // Né i byte del PNG né la sua intestazione sono leggibili sul disco.
        $this->assertStringNotContainsString("\x89PNG", $sulDisco);
        $this->assertStringNotContainsString('IHDR', $sulDisco);
        $this->assertSame(SignatureAsset::VIA_CLIENT, $asset->uploaded_via);
    }

    public function test_il_cliente_vede_solo_lo_stato_mai_l_immagine(): void
    {
        $this->caricaDalCliente();

        $this->actingAs($this->cliente)
            ->get(route('client-area.documents.index'))
            ->assertInertia(function (Assert $page) {
                $page->has('signatures', 1);
                $chiavi = array_keys($page->toArray()['props']['signatures'][0]);
                $this->assertSame(['id', 'kind', 'kind_label', 'uploaded_at'], $chiavi);
            });
    }

    public function test_il_cliente_non_raggiunge_l_anteprima(): void
    {
        $asset = $this->caricaDalCliente();

        $risposta = $this->actingAs($this->cliente)->get(route('clients.signatures.preview', [$this->azienda, $asset]));

        $this->assertNotSame(200, $risposta->getStatusCode());
    }

    public function test_si_accettano_solo_immagini_png_o_jpeg(): void
    {
        $this->actingAs($this->cliente)
            ->post(route('client-area.signatures.store'), [
                'kind' => 'timbro',
                'file' => UploadedFile::fake()->createWithContent('timbro.png', '%PDF-1.4 non è un\'immagine'),
            ])
            ->assertSessionHas('error');

        $this->assertSame(0, SignatureAsset::query()->count());
    }

    public function test_un_nuovo_caricamento_revoca_il_precedente(): void
    {
        $vecchio = $this->caricaDalCliente();
        $nuovo = $this->caricaDalCliente();

        $this->assertNotNull($vecchio->fresh()->revoked_at);
        $this->assertNull($nuovo->fresh()->revoked_at);
    }

    public function test_il_cliente_revoca_solo_i_suoi(): void
    {
        $mio = $this->caricaDalCliente();

        $altra = Client::query()->create(['tenant_id' => 'default', 'company_name' => 'Altra', 'company_size' => 'micro']);
        $intruso = User::factory()->clientUser($altra->id)->create(['must_change_password' => false]);

        $this->actingAs($intruso)->post(route('client-area.signatures.revoke', $mio->id))->assertNotFound();
        $this->assertNull($mio->fresh()->revoked_at);

        $this->actingAs($this->cliente)->post(route('client-area.signatures.revoke', $mio->id))->assertSessionHas('success');
        $this->assertNotNull($mio->fresh()->revoked_at);
    }

    // ------------------------------------------------------------------
    // Il permesso dedicato
    // ------------------------------------------------------------------

    public function test_l_anteprima_vuole_il_permesso_dedicato_anche_per_l_admin(): void
    {
        $asset = $this->caricaDalCliente();

        $senza = User::factory()->editor()->create(['must_change_password' => false]);
        $senza->assignedClients()->attach($this->azienda->id);

        $this->actingAs($senza)->get(route('clients.signatures.preview', [$this->azienda, $asset]))->assertForbidden();

        // Nemmeno l'admin lo ha per ruolo.
        $this->actingAs($this->admin)->get(route('clients.signatures.preview', [$this->azienda, $asset]))->assertForbidden();
    }

    public function test_con_il_permesso_l_anteprima_si_vede_e_si_registra(): void
    {
        $asset = $this->caricaDalCliente();

        $risposta = $this->actingAs($this->operatore)
            ->get(route('clients.signatures.preview', [$this->azienda, $asset]))
            ->assertOk();

        $this->assertStringStartsWith("\x89PNG", $risposta->getContent());
        $this->assertStringContainsString('no-store', (string) $risposta->headers->get('Cache-Control'));
        $this->assertSame(1, AuditLog::query()->where('action', AuditAction::SignatureAssetViewed->value)->count());
    }

    public function test_il_permesso_lo_da_l_amministrazione_e_si_registra(): void
    {
        $collega = User::factory()->editor()->create(['must_change_password' => false]);

        $this->actingAs($this->operatore)->post(route('users.signature-permission', $collega))->assertForbidden();
        $this->assertFalse((bool) $collega->fresh()->can_use_client_signatures);

        $this->actingAs($this->admin)->post(route('users.signature-permission', $collega))->assertSessionHas('success');
        $this->assertTrue((bool) $collega->fresh()->can_use_client_signatures);
        $this->assertSame(1, AuditLog::query()->where('action', AuditAction::SignaturePermissionChanged->value)->count());

        // Mai a un utente dell'impresa.
        $this->actingAs($this->admin)->post(route('users.signature-permission', $this->cliente))->assertSessionHas('error');
        $this->assertFalse((bool) $this->cliente->fresh()->can_use_client_signatures);
    }

    // ------------------------------------------------------------------
    // L'applicazione
    // ------------------------------------------------------------------

    public function test_l_applicazione_produce_il_modulo_e_registra_l_uso(): void
    {
        $asset = $this->caricaDalCliente();
        $delega = $this->delega();

        $this->applica($delega, $this->operatore)->assertSessionHas('success');

        $documento = ClientDocument::query()->where('source', ClientDocument::SOURCE_SIGNED_MODULE)->firstOrFail();
        $this->assertStringStartsWith('%PDF', (string) Storage::disk('local')->get($documento->path));

        $uso = SignatureUsage::query()->firstOrFail();
        $this->assertSame($asset->id, $uso->signature_asset_id);
        $this->assertSame($delega->id, $uso->delegation_id);
        $this->assertSame($this->operatore->id, $uso->used_by);
        $this->assertSame($documento->id, $uso->output_document_id);
        $this->assertStringContainsString('ha confermato', $uso->confirmation);

        $this->assertSame(1, AuditLog::query()->where('action', AuditAction::SignatureApplied->value)->count());
    }

    public function test_senza_conferma_non_si_applica(): void
    {
        $this->caricaDalCliente();

        $this->applica($this->delega(), $this->operatore, ['confirm' => '0'])->assertSessionHasErrors('confirm');

        $this->assertSame(0, SignatureUsage::query()->count());
    }

    public function test_senza_il_permesso_non_si_applica(): void
    {
        $this->caricaDalCliente();
        $this->operatore->forceFill(['can_use_client_signatures' => false])->save();

        $this->applica($this->delega(), $this->operatore)
            ->assertSessionHas('error', fn (string $m): bool => str_contains($m, 'permesso dedicato'));

        $this->assertSame(0, SignatureUsage::query()->count());
    }

    public function test_una_delega_che_non_autorizza_l_uso_non_basta(): void
    {
        $this->caricaDalCliente();

        $this->applica($this->delega(['covers_signature_use' => false]), $this->operatore)
            ->assertSessionHas('error', fn (string $m): bool => str_contains($m, 'non autorizza'));
    }

    public function test_la_delega_deve_nominare_chi_applica(): void
    {
        $this->caricaDalCliente();
        $collega = User::factory()->editor()->create(['must_change_password' => false]);
        $collega->assignedClients()->attach($this->azienda->id);
        $collega->forceFill(['can_use_client_signatures' => true])->save();

        // La delega nomina l'operatore, non il collega.
        $this->applica($this->delega(), $collega)
            ->assertSessionHas('error', fn (string $m): bool => str_contains($m, 'non è intestata a te'));
    }

    public function test_una_delega_scaduta_o_senza_atto_non_basta(): void
    {
        $this->caricaDalCliente();

        $this->applica($this->delega(['valid_to' => now()->subDay()->toDateString()]), $this->operatore)
            ->assertSessionHas('error', fn (string $m): bool => str_contains($m, 'Delega non utilizzabile'));

        $this->applica($this->delega(['signed_document_id' => null]), $this->operatore)
            ->assertSessionHas('error', fn (string $m): bool => str_contains($m, 'Delega non utilizzabile'));

        $this->assertSame(0, SignatureUsage::query()->count());
    }

    public function test_un_timbro_revocato_non_si_applica(): void
    {
        $asset = $this->caricaDalCliente();
        $this->actingAs($this->cliente)->post(route('client-area.signatures.revoke', $asset->id));

        $this->applica($this->delega(), $this->operatore)
            ->assertSessionHas('error', fn (string $m): bool => str_contains($m, 'non ha un timbro attivo'));
    }

    public function test_il_modulo_firmato_non_arriva_all_archivio_del_cliente(): void
    {
        $this->caricaDalCliente();
        $this->applica($this->delega(), $this->operatore)->assertSessionHas('success');

        $documento = ClientDocument::query()->where('source', ClientDocument::SOURCE_SIGNED_MODULE)->firstOrFail();

        $this->actingAs($this->cliente)
            ->get(route('client-area.documents.index'))
            ->assertInertia(fn (Assert $page) => $page->where(
                'documents',
                fn ($docs) => collect($docs)->doesntContain(fn ($d) => $d['id'] === $documento->id)
            ));

        $this->actingAs($this->cliente)
            ->get(route('client-area.documents.download', $documento->id))
            ->assertNotFound();
    }
}
