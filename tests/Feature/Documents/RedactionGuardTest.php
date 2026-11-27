<?php

namespace Tests\Feature\Documents;

use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\DocumentType;
use App\Models\User;
use App\Services\Documents\ClientDocumentService;
use App\Services\Documents\RedactionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * L'oscuramento dell'estratto conto: che tenga davvero.
 *
 * Il guasto da intercettare
 * -------------------------
 * Oscurare un PDF **disegnandoci sopra dei rettangoli neri** non nasconde
 * niente: il testo resta sotto, si seleziona, si copia, si estrae. È il modo in
 * cui i documenti «oscurati» finiscono per pubblicare esattamente quello che
 * volevano coprire — e chi li ha preparati è convinto del contrario, perché a
 * schermo i rettangoli si vedono.
 *
 * L'unico oscuramento che tiene è **rasterizzare**: la pagina diventa
 * un'immagine, e sotto l'immagine non c'è niente.
 *
 * Il verso dell'errore non è simmetrico
 * -------------------------------------
 * Un falso allarme costa un caricamento rifatto. Un silenzio costa i movimenti
 * bancari di un cliente in mano a chiunque legga la pratica. Per questo in
 * dubbio si **rifiuta**, e un controllo non eseguibile conta come dubbio.
 */
class RedactionGuardTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Client $client;

    private string $cartella;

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

        $this->cartella = sys_get_temp_dir().'/redazione-'.uniqid();
        mkdir($this->cartella, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->cartella.'/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($this->cartella);

        parent::tearDown();
    }

    /**
     * Un PDF con un livello di testo: dichiara un font.
     *
     * È la forma di un PDF «oscurato» con rettangoli neri sopra il testo: i
     * rettangoli sono grafica, il testo è rimasto.
     */
    private function pdfConTesto(): string
    {
        $percorso = $this->cartella.'/con-testo.pdf';

        $contenuto = "%PDF-1.4\n"
            ."1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n"
            ."2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n"
            ."3 0 obj\n<< /Type /Page /Parent 2 0 R /Resources << /Font << /F1 4 0 R >> >> "
            .">>\nendobj\n"
            ."4 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>\nendobj\n"
            ."trailer\n<< /Root 1 0 R >>\n%%EOF\n";

        file_put_contents($percorso, $contenuto);

        return $percorso;
    }

    /**
     * Un PDF di sole immagini: nessun font dichiarato.
     *
     * È la forma che produce la rasterizzazione.
     */
    private function pdfRasterizzato(): string
    {
        $percorso = $this->cartella.'/rasterizzato.pdf';

        $contenuto = "%PDF-1.4\n"
            ."1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n"
            ."2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n"
            ."3 0 obj\n<< /Type /Page /Parent 2 0 R /Resources << /XObject << /Im1 4 0 R >> >> "
            .">>\nendobj\n"
            ."4 0 obj\n<< /Type /XObject /Subtype /Image /Width 600 /Height 800 >>\nendobj\n"
            ."trailer\n<< /Root 1 0 R >>\n%%EOF\n";

        file_put_contents($percorso, $contenuto);

        return $percorso;
    }

    private function tipoEstrattoConto(): DocumentType
    {
        return DocumentType::query()->firstOrCreate(
            ['code' => 'estratto_conto'],
            ['name' => 'Estratto conto', 'is_base_document' => false]
        );
    }

    // ------------------------------------------------------------------
    // Il controllo
    // ------------------------------------------------------------------

    public function test_un_pdf_con_testo_viene_riconosciuto(): void
    {
        $guard = app(RedactionGuard::class);

        $this->assertTrue($guard->hasTextLayer($this->pdfConTesto()));
        $this->assertFalse($guard->isAcceptable($this->pdfConTesto()));
    }

    public function test_un_pdf_rasterizzato_passa(): void
    {
        $guard = app(RedactionGuard::class);

        $this->assertFalse($guard->hasTextLayer($this->pdfRasterizzato()));
        $this->assertTrue($guard->isAcceptable($this->pdfRasterizzato()));
    }

    public function test_il_messaggio_spiega_che_i_rettangoli_neri_non_bastano(): void
    {
        $esito = app(RedactionGuard::class)->inspect($this->pdfConTesto());

        /*
         * Il messaggio deve dire PERCHÉ: «formato non valido» manderebbe a
         * ricaricare lo stesso file in un formato diverso, lasciando il testo
         * sotto i rettangoli.
         */
        $this->assertStringContainsString('livello di TESTO', $esito['message']);
        $this->assertStringContainsString('selezionare e copiare', $esito['message']);
    }

    public function test_un_file_che_non_e_un_pdf_non_si_dichiara_a_posto(): void
    {
        $percorso = $this->cartella.'/non-pdf.txt';
        file_put_contents($percorso, 'questo non e un pdf');

        $guard = app(RedactionGuard::class);

        /*
         * `null` non è `false`: non si può dire. E non si accetta, perché in
         * dubbio si rifiuta.
         */
        $this->assertNull($guard->hasTextLayer($percorso));
        $this->assertFalse($guard->isAcceptable($percorso));
    }

    public function test_un_pdf_cifrato_non_si_dichiara_a_posto(): void
    {
        $percorso = $this->cartella.'/cifrato.pdf';
        file_put_contents($percorso, "%PDF-1.4\ntrailer\n<< /Encrypt 9 0 R >>\n%%EOF\n");

        /*
         * Dire «non ha testo» su un file che non si riesce a ispezionare
         * sarebbe la risposta peggiore possibile.
         */
        $this->assertNull(app(RedactionGuard::class)->hasTextLayer($percorso));
        $this->assertFalse(app(RedactionGuard::class)->isAcceptable($percorso));
    }

    public function test_un_file_inesistente_non_si_dichiara_a_posto(): void
    {
        $this->assertNull(app(RedactionGuard::class)->hasTextLayer($this->cartella.'/niente.pdf'));
    }

    // ------------------------------------------------------------------
    // La porta unica del caricamento
    // ------------------------------------------------------------------

    public function test_un_estratto_conto_con_testo_viene_rifiutato_al_caricamento(): void
    {
        $this->expectExceptionMessage('livello di TESTO');

        app(ClientDocumentService::class)->store(
            client: $this->client,
            type: $this->tipoEstrattoConto(),
            file: new UploadedFile($this->pdfConTesto(), 'estratto.pdf', 'application/pdf', null, true),
            data: ['title' => 'Estratto conto novembre'],
            actor: $this->admin,
        );
    }

    public function test_un_estratto_conto_rasterizzato_entra(): void
    {
        $documento = app(ClientDocumentService::class)->store(
            client: $this->client,
            type: $this->tipoEstrattoConto(),
            file: new UploadedFile(
                $this->pdfRasterizzato(),
                'estratto.pdf',
                'application/pdf',
                null,
                true
            ),
            data: ['title' => 'Estratto conto novembre'],
            actor: $this->admin,
        );

        $this->assertNotNull($documento->id);
        $this->assertSame(1, ClientDocument::query()->count());
    }

    public function test_il_controllo_vale_solo_per_gli_estratti_conto(): void
    {
        $tipo = DocumentType::query()->firstOrCreate(
            ['code' => 'contratto'],
            ['name' => 'Contratto', 'is_base_document' => false]
        );

        /*
         * Un contratto con un livello di testo è normale e desiderabile:
         * applicare il controllo a tutti i documenti bloccherebbe quasi ogni
         * caricamento, e l'interruttore verrebbe spento il primo giorno.
         */
        $documento = app(ClientDocumentService::class)->store(
            client: $this->client,
            type: $tipo,
            file: new UploadedFile($this->pdfConTesto(), 'contratto.pdf', 'application/pdf', null, true),
            data: ['title' => 'Contratto di fornitura'],
            actor: $this->admin,
        );

        $this->assertNotNull($documento->id);
    }

    public function test_l_interruttore_spegne_il_controllo(): void
    {
        config(['finanza.documents.enforce_bank_statement_redaction' => false]);

        /*
         * L'interruttore esiste perché un controllo che rifiuta documenti va
         * potuto spegnere se si rivela troppo severo su qualche PDF. Il
         * default resta acceso: il verso dell'errore non è simmetrico.
         */
        $documento = app(ClientDocumentService::class)->store(
            client: $this->client,
            type: $this->tipoEstrattoConto(),
            file: new UploadedFile($this->pdfConTesto(), 'estratto.pdf', 'application/pdf', null, true),
            data: ['title' => 'Estratto conto'],
            actor: $this->admin,
        );

        $this->assertNotNull($documento->id);
    }

    public function test_il_controllo_e_acceso_per_impostazione_predefinita(): void
    {
        $this->assertTrue(
            (bool) config('finanza.documents.enforce_bank_statement_redaction')
        );
    }

    // ------------------------------------------------------------------
    // Lo strumento del browser: il suo PDF entra, il testo no
    // ------------------------------------------------------------------

    /**
     * Il PDF prodotto dal generatore VERO dello strumento di oscuramento.
     *
     * L'immagine è sintetica (GD): una pagina con un rettangolo nero, come
     * quella che lo strumento ricava dall'estratto conto. Il generatore è lo
     * stesso file che gira nel browser, eseguito con Node.
     */
    private function pdfDalloStrumento(): string
    {
        $node = trim((string) shell_exec(PHP_OS_FAMILY === 'Windows' ? 'where node 2>NUL' : 'command -v node 2>/dev/null'));

        if ($node === '' || ! function_exists('imagejpeg')) {
            $this->markTestSkipped('Servono Node e GD per eseguire il generatore dello strumento.');
        }

        $immagine = imagecreatetruecolor(200, 280);
        imagefill($immagine, 0, 0, imagecolorallocate($immagine, 255, 255, 255));
        imagefilledrectangle($immagine, 20, 40, 180, 60, imagecolorallocate($immagine, 0, 0, 0));
        imagestring($immagine, 3, 20, 100, 'MOVIMENTO EVIDENZIATO', imagecolorallocate($immagine, 0, 0, 0));

        $jpeg = $this->cartella.'/pagina.jpg';
        imagejpeg($immagine, $jpeg, 85);
        imagedestroy($immagine);

        $pdf = $this->cartella.'/oscurato.pdf';
        $comando = sprintf(
            'node %s %s %s 200 280',
            escapeshellarg(base_path('tests/js/make-raster-pdf.mjs')),
            escapeshellarg($jpeg),
            escapeshellarg($pdf)
        );
        exec($comando, $uscita, $codice);

        $this->assertSame(0, $codice, 'Il generatore non è partito: '.implode("\n", $uscita));

        return $pdf;
    }

    public function test_il_pdf_dello_strumento_di_oscuramento_entra_come_estratto_conto(): void
    {
        $percorso = $this->pdfDalloStrumento();

        /*
         * È il test del §13: «il testo oscurato non è presente nel PDF
         * risultante». Il PDF dello strumento non ha nessun font e nessun
         * operatore di testo: il contenuto delle pagine è solo un'immagine,
         * e quello che il rettangolo copriva non esiste più come testo.
         */
        $contenuto = (string) file_get_contents($percorso);
        $this->assertStringNotContainsString('/Font', $contenuto);
        $this->assertDoesNotMatchRegularExpression('/\bBT\b|\bTj\b|\bTJ\b/', $contenuto);
        $this->assertStringNotContainsString('MOVIMENTO EVIDENZIATO', $contenuto);

        $documento = app(ClientDocumentService::class)->store(
            client: $this->client,
            type: $this->tipoEstrattoConto(),
            file: new UploadedFile($percorso, 'estratto-conto-oscurato.pdf', 'application/pdf', null, true),
            data: ['title' => 'Estratto conto oscurato'],
            actor: $this->admin,
        );

        $this->assertNotNull($documento->id);
        $this->assertSame('application/pdf', $documento->mime_type);
    }

    public function test_il_cliente_trova_l_estratto_conto_fra_i_tipi_da_caricare(): void
    {
        $this->tipoEstrattoConto();
        $cliente = User::factory()->clientUser($this->client->id)->create(['must_change_password' => false]);

        /*
         * Prima l'archivio proponeva solo i documenti di base: l'Area Cliente
         * chiedeva l'estratto conto e l'impresa non poteva caricarlo.
         */
        $this->actingAs($cliente)
            ->get(route('client-area.documents.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where(
                'documentTypes',
                fn ($tipi) => collect($tipi)->contains(fn ($t) => $t['code'] === 'estratto_conto')
            ));
    }
}
