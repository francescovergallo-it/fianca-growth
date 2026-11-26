<?php

namespace Tests\Feature\Documents;

use App\Enums\GrantPhase;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\DocumentType;
use App\Models\GrantApplication;
use App\Models\GrantApplicationDocument;
use App\Models\GrantDocumentRequirement;
use App\Models\GrantProgram;
use App\Models\User;
use App\Services\Documents\ClientDocumentService;
use App\Services\Grants\GrantApplicationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Da dove viene la scadenza di un documento.
 *
 * Fino al 26/11/2026 ce n'era un modo solo: N giorni dalla data del documento.
 * Quattro documenti non ci stavano dentro, e tutti e quattro avevano
 * `default_validity_days = null`, che il sistema leggeva come «non scade mai»:
 * documento valido, requisito soddisfatto, pratica presentata con una carta
 * scaduta, e nessun errore a video.
 *
 * - il **titolo di disponibilità della sede** scade con il contratto;
 * - il **documento d'identità** alla data stampata sopra;
 * - la **dichiarazione di dimensione d'impresa** e la **dichiarazione de
 *   minimis** non scadono nel tempo: valgono per **una domanda**. Riusare
 *   quella dell'anno scorso non è usare un documento vecchio, è allegare una
 *   dichiarazione che dice il falso.
 */
class DocumentValidityTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');

        $this->admin = User::factory()->admin()->create();

        $this->client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Alfa S.r.l.',
            'company_size' => 'micro',
        ]);
    }

    private function tipo(string $code, string $source, ?int $giorni = null): DocumentType
    {
        return DocumentType::query()->create([
            'code' => $code,
            'name' => 'Tipo '.$code,
            'default_validity_days' => $giorni,
            'expiry_source' => $source,
            'is_base_document' => true,
            'requires_year' => false,
            'sort_order' => 1,
            'is_active' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function carica(DocumentType $tipo, array $data = []): ClientDocument
    {
        return app(ClientDocumentService::class)->store(
            client: $this->client,
            type: $tipo,
            file: UploadedFile::fake()->create('doc.pdf', 10, 'application/pdf'),
            data: $data + ['title' => 'Documento'],
            actor: $this->admin,
        );
    }

    // ------------------------------------------------------------------
    // La scadenza scritta sul documento
    // ------------------------------------------------------------------

    public function test_la_scadenza_scritta_sul_documento_si_trascrive(): void
    {
        $tipo = $this->tipo('carta_identita', DocumentType::EXPIRY_ON_DOCUMENT);

        $documento = $this->carica($tipo, [
            'document_date' => '2020-01-15',
            'expires_at' => '2030-01-14',
        ]);

        /*
         * Non si deduce dalla data di emissione: una carta d'identità emessa
         * nel 2020 può scadere nel 2030, e nessuna formula lo sa.
         */
        $this->assertSame('2030-01-14', $documento->expires_at?->toDateString());
        $this->assertFalse($documento->isExpired());
    }

    public function test_il_tipo_con_scadenza_sul_documento_non_la_calcola(): void
    {
        $tipo = $this->tipo('titolo_sede', DocumentType::EXPIRY_ON_DOCUMENT, 180);

        // Anche con i giorni valorizzati: la data sul documento vince, e
        // sommare 180 giorni alla firma di una locazione darebbe una scadenza
        // inventata.
        $this->assertNull($tipo->expiryFor(Carbon::parse('2024-01-01')));
        $this->assertTrue($tipo->expiresOnDocument());
        $this->assertTrue($tipo->expires());
    }

    public function test_la_scadenza_e_obbligatoria_per_questi_tipi(): void
    {
        $tipo = $this->tipo('carta_identita', DocumentType::EXPIRY_ON_DOCUMENT);

        $risposta = $this->actingAs($this->admin)->post(
            route('clients.documents.store', $this->client->id),
            [
                'document_type_id' => $tipo->id,
                'file' => UploadedFile::fake()->create('doc.pdf', 10, 'application/pdf'),
                'document_date' => '2020-01-15',
            ]
        );

        /*
         * Senza questo errore il documento entrava in archivio come eterno.
         * È il controllo che trasforma una svista in una domanda.
         */
        $risposta->assertSessionHasErrors('expires_at');
        $this->assertSame(0, ClientDocument::query()->count());
    }

    public function test_il_documento_scaduto_risulta_scaduto(): void
    {
        $tipo = $this->tipo('carta_identita', DocumentType::EXPIRY_ON_DOCUMENT);

        $documento = $this->carica($tipo, [
            'document_date' => '2015-01-15',
            'expires_at' => Carbon::today()->subDay()->toDateString(),
        ]);

        $this->assertTrue($documento->isExpired());
    }

    // ------------------------------------------------------------------
    // I giorni restano dove servono
    // ------------------------------------------------------------------

    public function test_i_giorni_continuano_a_funzionare(): void
    {
        $tipo = $this->tipo('visura', DocumentType::EXPIRY_FIXED_DAYS, 180);

        $documento = $this->carica($tipo, ['document_date' => '2026-01-01']);

        $this->assertSame('2026-06-30', $documento->expires_at?->toDateString());
    }

    public function test_il_tipo_senza_scadenza_resta_senza_scadenza(): void
    {
        $tipo = $this->tipo('statuto', DocumentType::EXPIRY_NONE);

        $documento = $this->carica($tipo, ['document_date' => '2010-01-01']);

        /*
         * «Non scade» e «non si sa quando scade» sono cose diverse, e
         * confonderle renderebbe eterno il documento d'identità o perennemente
         * in scadenza lo statuto.
         */
        $this->assertNull($documento->expires_at);
        $this->assertFalse($tipo->expires());
    }

    public function test_una_riga_senza_fonte_dichiarata_si_comporta_come_prima(): void
    {
        // Una riga nata prima della colonna: con i giorni vale fixed_days,
        // senza vale none. Nessun cambio di semantica di nascosto.
        $conGiorni = DocumentType::query()->create([
            'code' => 'vecchio_con_giorni',
            'name' => 'Vecchio con giorni',
            'default_validity_days' => 120,
            'expiry_source' => '',
            'is_base_document' => true,
            'requires_year' => false,
        ]);

        $senzaGiorni = DocumentType::query()->create([
            'code' => 'vecchio_senza_giorni',
            'name' => 'Vecchio senza giorni',
            'default_validity_days' => null,
            'expiry_source' => '',
            'is_base_document' => true,
            'requires_year' => false,
        ]);

        $this->assertSame(
            '2026-05-01',
            $conGiorni->expiryFor(Carbon::parse('2026-01-01'))?->toDateString()
        );
        $this->assertTrue($conGiorni->expires());
        $this->assertFalse($senzaGiorni->expires());
        $this->assertFalse($senzaGiorni->expiresOnDocument());
    }

    // ------------------------------------------------------------------
    // Le dichiarazioni valide per una domanda sola
    // ------------------------------------------------------------------

    public function test_una_dichiarazione_per_domanda_non_si_riusa_dall_archivio(): void
    {
        $tipo = $this->tipo('dichiarazione_de_minimis', DocumentType::EXPIRY_PER_APPLICATION);

        // In archivio c'è quella dell'anno scorso, verificata.
        $vecchia = $this->carica($tipo, ['document_date' => '2025-03-01']);
        $vecchia->update([
            'verification_status' => ClientDocument::VERIFICATION_VERIFIED,
            'verified_at' => Carbon::now(),
        ]);

        $pratica = $this->pratica();

        $requisito = GrantDocumentRequirement::query()->create([
            'grant_program_id' => $pratica->grant_program_id,
            'document_type_id' => $tipo->id,
            'phase' => GrantPhase::Application->value,
            'scope' => GrantDocumentRequirement::SCOPE_BASE,
            'is_mandatory' => true,
            'sort_order' => 1,
            'is_active' => true,
        ]);

        app(GrantApplicationService::class)->syncRequiredDocuments($pratica, $this->admin);

        $documento = GrantApplicationDocument::query()
            ->where('grant_application_id', $pratica->id)
            ->where('grant_document_requirement_id', $requisito->id)
            ->first();

        /*
         * Prima di questa correzione il requisito risultava «verificato» con
         * la dichiarazione di un'altra domanda: la pratica partiva con una
         * dichiarazione che dice il falso, e nessuno la rifaceva perché il
         * sistema la dava per fatta.
         */
        $this->assertNotNull($documento);
        $this->assertNull($documento->client_document_id);
        $this->assertSame(GrantApplicationDocument::STATUS_MISSING, $documento->status);
        $this->assertFalse($requisito->fresh()->isReusableFromArchive());
    }

    public function test_il_collegamento_manuale_rifiuta_lo_stesso(): void
    {
        $tipo = $this->tipo('dichiarazione_dimensione', DocumentType::EXPIRY_PER_APPLICATION);

        $vecchia = $this->carica($tipo, ['document_date' => '2025-03-01']);
        $vecchia->update([
            'verification_status' => ClientDocument::VERIFICATION_VERIFIED,
            'verified_at' => Carbon::now(),
        ]);

        $pratica = $this->pratica();

        $documento = GrantApplicationDocument::query()->create([
            'grant_application_id' => $pratica->id,
            'document_type_id' => $tipo->id,
            'phase' => GrantPhase::Application->value,
            'is_mandatory' => true,
            'status' => GrantApplicationDocument::STATUS_MISSING,
            'title' => 'Dichiarazione',
            'sort_order' => 1,
        ]);

        /*
         * `linkFromArchive()` è pubblico e l'operatore lo richiama a mano: il
         * rifiuto sul requisito non basta, perché le porte sono due.
         */
        $esito = app(GrantApplicationService::class)->linkFromArchive($documento, $this->admin);

        $this->assertFalse($esito);
        $this->assertNull($documento->fresh()->client_document_id);
    }

    public function test_un_documento_aziendale_normale_si_riusa_ancora(): void
    {
        $tipo = $this->tipo('visura', DocumentType::EXPIRY_FIXED_DAYS, 180);

        $visura = $this->carica($tipo, ['document_date' => Carbon::today()->toDateString()]);
        $visura->update([
            'verification_status' => ClientDocument::VERIFICATION_VERIFIED,
            'verified_at' => Carbon::now(),
        ]);

        $pratica = $this->pratica();

        $documento = GrantApplicationDocument::query()->create([
            'grant_application_id' => $pratica->id,
            'document_type_id' => $tipo->id,
            'phase' => GrantPhase::Application->value,
            'is_mandatory' => true,
            'status' => GrantApplicationDocument::STATUS_MISSING,
            'title' => 'Visura',
            'sort_order' => 1,
        ]);

        // Il riuso resta: la correzione riguarda le dichiarazioni per domanda,
        // non l'archivio aziendale in generale.
        $this->assertTrue(
            app(GrantApplicationService::class)->linkFromArchive($documento, $this->admin)
        );
    }

    private function pratica(): GrantApplication
    {
        $programma = GrantProgram::query()->create([
            'tenant_id' => 'default',
            'name' => 'Bando di prova',
            'authority' => 'Ente',
            'is_active' => true,
        ]);

        return GrantApplication::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'grant_program_id' => $programma->id,
            'title' => 'Pratica di prova',
            'created_by' => $this->admin->id,
        ]);
    }
}
