<?php

namespace Tests\Feature\Grants;

use App\Models\Client;
use App\Models\GrantApplication;
use App\Models\GrantExpenseCategory;
use App\Models\GrantProgram;
use App\Models\InvestmentPlanVersion;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Grants\InvestmentPlanExporter;
use App\Services\Grants\InvestmentPlanImporter;
use App\Services\Grants\InvestmentPlanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/**
 * Il piano investimenti: dentro da Excel, fuori su carta intestata.
 *
 * I due versi dello stesso documento. Quello che viene presidiato più di
 * tutto è **cosa succede alle righe che non si riescono a importare**: un
 * import che ne scarta tre su trenta e dice «importate 27» ha tolto decine di
 * migliaia di euro dal piano senza che nessuno veda sparire niente.
 */
class InvestmentPlanDocumentTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private GrantApplication $application;

    private GrantExpenseCategory $prod;

    private GrantExpenseCategory $inn;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->admin = User::factory()->admin()->create();

        $client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Alfa S.r.l.',
            'company_size' => 'micro',
        ]);

        $program = GrantProgram::query()->create([
            'name' => 'Bando di prova',
            'funding_entity' => 'Regione',
        ]);

        $this->prod = GrantExpenseCategory::query()->create([
            'grant_program_id' => $program->id,
            'code' => 'PROD',
            'name' => 'Attivi produttivi',
            'is_active' => true,
        ]);

        $this->inn = GrantExpenseCategory::query()->create([
            'grant_program_id' => $program->id,
            'code' => 'INN',
            'name' => 'Innovazione',
            'is_active' => true,
        ]);

        $this->application = GrantApplication::query()->create([
            'tenant_id' => 'default',
            'client_id' => $client->id,
            'grant_program_id' => $program->id,
            'code' => 'PRT-0001',
            'status' => 'in_preparazione',
            'requested_aid_amount' => 45000,
        ]);
    }

    // ------------------------------------------------------------------
    // Export
    // ------------------------------------------------------------------

    public function test_il_piano_si_esporta_in_pdf_valido(): void
    {
        $version = $this->makeVersion();

        $risposta = $this->actingAs($this->admin)
            ->get(route('grant-applications.plan.pdf', [$this->application, $version]));

        $risposta->assertOk();
        $risposta->assertHeader('content-type', 'application/pdf');

        $binario = $risposta->getContent();

        /*
         * Il file si verifica aprendolo, non fidandosi del 200.
         *
         * Un PDF troncato risponde 200 identico a uno buono: la differenza si
         * vede solo guardando l'inizio, la fine e il fatto che contenga
         * almeno una pagina.
         */
        $this->assertStringStartsWith('%PDF-', $binario);
        $this->assertStringContainsString('%%EOF', $binario);
        $this->assertGreaterThan(3000, strlen($binario), 'Il PDF è troppo piccolo per contenere il piano.');
        $this->assertMatchesRegularExpression('#/Type\s*/Page[^s]#', $binario);
    }

    public function test_il_documento_raggruppa_per_capitolo_e_quadra(): void
    {
        $version = $this->makeVersion();

        $payload = app(InvestmentPlanExporter::class)->payload($version, $this->admin);

        $this->assertCount(2, $payload['chapters']);

        $totaleCapitoli = array_sum(array_column($payload['chapters'], 'total'));

        // Il totale del documento deve tornare con la somma dei capitoli:
        // se non torna, è il documento a essere sbagliato, non la somma.
        $this->assertEqualsWithDelta($totaleCapitoli, $payload['totals']['investment'], 0.001);
        $this->assertSame('30.000,00 €', $payload['chapters'][0]['total_formatted']);
        $this->assertSame('45.000,00 €', $payload['totals']['requested_aid_formatted']);
    }

    public function test_una_voce_senza_capitolo_non_sparisce(): void
    {
        $version = $this->makeVersion();

        /*
         * Una voce la cui categoria non si risolve.
         *
         * A database la colonna e' NOT NULL e la chiave esterna regge, quindi
         * il caso si costruisce in memoria: e' una difesa contro un database
         * gia' incoerente - un import andato male, una pulizia a mano. Senza
         * il gruppo «senza capitolo» quella voce uscirebbe da ogni
         * raggruppamento e il totale del documento non tornerebbe con la somma
         * delle righe, cioe' sarebbe il documento a essere sbagliato.
         */
        $version->loadMissing('items.category');

        $orfana = $version->items->first();
        $orfana->setRelation('category', null);

        $payload = app(InvestmentPlanExporter::class)->payload($version);

        $nomi = array_column($payload['chapters'], 'name');

        $this->assertContains('Senza capitolo', $nomi);
        $this->assertEqualsWithDelta(50000.0, $payload['totals']['investment'], 0.001);
    }

    public function test_la_bozza_lo_dice_nel_documento(): void
    {
        $version = $this->makeVersion(draft: true);

        $payload = app(InvestmentPlanExporter::class)->payload($version);

        $this->assertTrue($payload['version']['is_draft']);

        $html = view('pdf.investment-plan', $payload)->render();

        $this->assertStringContainsString('bozza', mb_strtolower($html));
    }

    public function test_il_documento_porta_l_intestazione_dello_studio(): void
    {
        config([
            'owner_company.display_name' => 'Studio Bianchi S.r.l.',
            'owner_company.vat_number' => '01234567890',
            'owner_company.subtitle' => 'Consulenza in finanza agevolata',
        ]);

        $version = $this->makeVersion();

        $html = view('pdf.investment-plan', app(InvestmentPlanExporter::class)->payload($version))->render();

        $this->assertStringContainsString('Studio Bianchi S.r.l.', $html);
        $this->assertStringContainsString('P.IVA 01234567890', $html);

        /*
         * Il sottotitolo arriva dalla configurazione dello studio.
         *
         * Era scritto dentro il partial: su una piattaforma con più studi, i
         * documenti di chiunque avrebbero portato le diciture di P.A.N. — e
         * nessuno se ne sarebbe accorto prima di vederne uno stampato.
         */
        $this->assertStringContainsString('Consulenza in finanza agevolata', $html);
        $this->assertStringNotContainsString('Direzione Aziendale |', $html);
    }

    // ------------------------------------------------------------------
    // Modello e import
    // ------------------------------------------------------------------

    public function test_il_modello_excel_elenca_i_capitoli_del_bando(): void
    {
        $percorso = tempnam(sys_get_temp_dir(), 'modello').'.xlsx';

        app(InvestmentPlanImporter::class)->writeTemplate($this->application, $percorso);

        // Si verifica riaprendolo: un writer che fallisce a metà lascia un
        // file che esiste e non si apre.
        $spreadsheet = IOFactory::load($percorso);

        $this->assertSame('Piano investimenti', $spreadsheet->getSheet(0)->getTitle());
        $this->assertSame('Capitolo', $spreadsheet->getSheet(0)->getCell('A1')->getValue());

        $capitoli = $spreadsheet->getSheetByName('Capitoli ammessi');

        $this->assertNotNull($capitoli);
        $this->assertSame('PROD', $capitoli->getCell('A2')->getValue());

        @unlink($percorso);
    }

    public function test_il_modello_si_scarica_dalla_rotta(): void
    {
        $risposta = $this->actingAs($this->admin)
            ->get(route('grant-applications.plan.template', $this->application));

        $risposta->assertOk();
        $risposta->assertHeader(
            'content-type',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
        );

        /*
         * Il file arriva davvero, non solo un 200.
         *
         * Un download che passa da un file temporaneo e' il posto dove si
         * rompono le cose: percorso con spazi, cancellazione anticipata,
         * permessi. Un xlsx valido comincia per «PK».
         */
        $contenuto = $risposta->streamedContent();

        $this->assertStringStartsWith('PK', $contenuto);
        $this->assertGreaterThan(1000, strlen($contenuto));
    }

    public function test_l_import_crea_una_bozza_e_legge_gli_importi_italiani(): void
    {
        $percorso = $this->makeSheet([
            ['Capitolo', 'Descrizione', 'Importo', 'Fornitore'],
            ['PROD', 'Tornio a controllo numerico', '1.234,56', 'Meccanica Rossi'],
            ['INN', 'Software gestionale', '2000', ''],
        ]);

        $this->actingAs($this->admin)
            ->post(route('grant-applications.plan.import', $this->application), [
                'file' => new UploadedFile($percorso, 'piano.xlsx', null, null, true),
            ])
            ->assertRedirect();

        $version = InvestmentPlanVersion::query()->latest('id')->firstOrFail();

        // Sempre bozza: un foglio sbagliato non deve poter sostituire il
        // piano su cui si sta lavorando.
        $this->assertTrue($version->is_draft);
        $this->assertFalse($version->is_current);
        $this->assertSame(InvestmentPlanVersion::SOURCE_EXCEL, $version->source);

        $this->assertCount(2, $version->items);

        // «1.234,56» è come lo scrive un foglio italiano: 1234.56, non 1.23.
        $this->assertEqualsWithDelta(1234.56, (float) $version->items->first()->planned_amount, 0.001);

        // Il fornitore resta nelle note e NON crea un'anagrafica: da una
        // stringa di un foglio nascerebbero duplicati con nomi scritti in
        // quattro modi diversi.
        $this->assertStringContainsString('Meccanica Rossi', (string) $version->items->first()->notes);
        $this->assertSame(0, Supplier::query()->count());
    }

    public function test_mille_e_cinquecento_non_diventa_uno_e_mezzo(): void
    {
        $percorso = $this->makeSheet([
            ['Capitolo', 'Descrizione', 'Importo'],
            ['PROD', 'Scritto con il punto delle migliaia', '1.500'],
            ['INN', 'Scritto con decimali veri', '2,50'],
        ], comeTesto: true);

        $this->actingAs($this->admin)
            ->post(route('grant-applications.plan.import', $this->application), [
                'file' => new UploadedFile($percorso, 'piano.xlsx', null, null, true),
            ])
            ->assertRedirect();

        $version = InvestmentPlanVersion::query()->latest('id')->firstOrFail();
        $importi = $version->items->pluck('planned_amount')->map(fn ($v): float => (float) $v)->all();

        /*
         * «1.500» su un foglio italiano e' millecinquecento.
         *
         * Con la sola regola dell'ultimo separatore sarebbe uno virgola
         * cinque: un piano investimenti mille volte piu' piccolo, e un
         * documento che nessuno riconoscerebbe come proprio.
         */
        $this->assertContains(1500.0, $importi);
        $this->assertContains(2.5, $importi);
    }

    /**
     * Tutto o niente: un piano importato a metà non torna, e nessuno sa quali
     * righe mancano. Le righe sbagliate si correggono o si escludono a mano.
     */
    public function test_un_foglio_con_righe_sbagliate_le_indica_e_non_salva_niente(): void
    {
        $send = fn (string $route, array $extra = []) => $this->actingAs($this->admin)->post(route($route, $this->application), [
            'file' => new UploadedFile($this->makeSheet([
                ['Capitolo', 'Descrizione', 'Importo'],
                ['PROD', 'Macchinario buono', '10000'],
                ['SCONOSCIUTO', 'Voce con capitolo inventato', '5000'],
                ['INN', 'Voce con importo illeggibile', 'da definire'],
            ]), 'piano.xlsx', null, null, true),
            ...$extra,
        ]);

        $rows = array_column($send('grant-applications.plan.import.preview')->assertOk()->json('rows'), 'error', 'row');
        $this->assertNull($rows[2]);
        $this->assertStringContainsString('capitolo', $rows[3]);
        $this->assertStringContainsString('non è un numero', $rows[4]);

        $send('grant-applications.plan.import')->assertSessionHas('error', fn (string $text): bool => str_contains($text, 'Non è stato salvato niente'));
        $send('grant-applications.plan.import', ['excluded' => [3]])->assertSessionHas('error');
        $this->assertSame(0, InvestmentPlanVersion::query()->count());

        $send('grant-applications.plan.import', ['excluded' => [3, 4]])->assertSessionHas('success');
        $this->assertSame(['Macchinario buono'], InvestmentPlanVersion::query()->sole()->items->pluck('description')->all());
    }

    public function test_anche_un_csv_con_il_punto_e_virgola_si_legge(): void
    {
        $file = UploadedFile::fake()->createWithContent('piano.csv', "Capitolo;Descrizione;Importo\nPROD;Fresa;50000\nXXX;Altro;1000\n");

        $rows = $this->actingAs($this->admin)->postJson(route('grant-applications.plan.import.preview', $this->application), ['file' => $file])->assertOk()->json('rows');

        $this->assertNull($rows[0]['error']);
        $this->assertNotNull($rows[1]['error']);
        $this->postJson(route('grant-applications.plan.import.preview', $this->application), ['file' => UploadedFile::fake()->create('piano.pdf', 1, 'application/pdf')])
            ->assertJsonValidationErrors(['file' => 'Excel, ODS o CSV']);
    }

    public function test_le_colonne_si_possono_abbinare_a_mano(): void
    {
        $send = fn (string $route, array $extra = []) => $this->actingAs($this->admin)->post(route($route, $this->application), [
            'file' => new UploadedFile($this->makeSheet([
                ['Che cosa', 'Dove', 'Quanto'],
                ['Tornio', 'PROD', '1.500,00'],
            ], comeTesto: true), 'piano.xlsx', null, null, true),
            ...$extra,
        ]);

        $send('grant-applications.plan.import.preview')->assertOk()
            ->assertJsonPath('columns.1.label', 'Dove')->assertJsonPath('columns.1.sample', 'PROD')->assertJsonPath('rows', []);
        $mapping = ['mapping' => ['description' => 0, 'category' => 1, 'amount' => 2]];
        $send('grant-applications.plan.import.preview', $mapping)->assertJsonPath('total', 1500)->assertJsonPath('missing', []);
        $this->assertSame(0, InvestmentPlanVersion::query()->count());

        $send('grant-applications.plan.import', $mapping)->assertSessionHas('success');
        $this->assertSame(1500.0, InvestmentPlanVersion::query()->sole()->totalPlanned());
    }

    public function test_un_capitolo_sconosciuto_non_viene_indovinato(): void
    {
        $percorso = $this->makeSheet([
            ['Capitolo', 'Descrizione', 'Importo'],
            ['PRODUZIONE', 'Quasi uguale a PROD', '1000'],
        ]);

        $risposta = $this->actingAs($this->admin)
            ->post(route('grant-applications.plan.import', $this->application), [
                'file' => new UploadedFile($percorso, 'piano.xlsx', null, null, true),
            ]);

        /*
         * «PRODUZIONE» somiglia a «PROD» e al capitolo «Attivi produttivi».
         *
         * Assegnarla al più simile metterebbe una spesa nel capitolo
         * sbagliato, e una spesa nel capitolo sbagliato non si scopre fino
         * alla rendicontazione — quando cambiarla non si può più.
         */
        $risposta->assertSessionHas('error');
        $this->assertSame(0, InvestmentPlanVersion::query()->count());
    }

    public function test_un_foglio_senza_intestazioni_riconoscibili_viene_rifiutato(): void
    {
        $percorso = $this->makeSheet([
            ['Pippo', 'Pluto', 'Paperino'],
            ['a', 'b', 'c'],
        ]);

        $this->actingAs($this->admin)
            ->post(route('grant-applications.plan.import', $this->application), [
                'file' => new UploadedFile($percorso, 'piano.xlsx', null, null, true),
            ])
            ->assertSessionHas('error');
    }

    public function test_un_visualizzatore_non_importa(): void
    {
        $percorso = $this->makeSheet([
            ['Capitolo', 'Descrizione', 'Importo'],
            ['PROD', 'Macchinario', '1000'],
        ]);

        $viewer = User::factory()->viewer()->create();

        $this->actingAs($viewer)
            ->post(route('grant-applications.plan.import', $this->application), [
                'file' => new UploadedFile($percorso, 'piano.xlsx', null, null, true),
            ])
            ->assertForbidden();
    }

    // ------------------------------------------------------------------
    // Supporto
    // ------------------------------------------------------------------

    private function makeVersion(bool $draft = false): InvestmentPlanVersion
    {
        return app(InvestmentPlanService::class)->createVersion(
            application: $this->application,
            kind: InvestmentPlanVersion::KIND_SUBMITTED,
            items: [
                [
                    'grant_expense_category_id' => $this->prod->id,
                    'description' => 'Tornio',
                    'planned_amount' => 30000,
                ],
                [
                    'grant_expense_category_id' => $this->inn->id,
                    'description' => 'Software',
                    'planned_amount' => 20000,
                ],
            ],
            actor: $this->admin,
            isDraft: $draft,
        );
    }

    /**
     * @param  array<int, array<int, string>>  $righe
     */
    private function makeSheet(array $righe, bool $comeTesto = false): string
    {
        $spreadsheet = new Spreadsheet;
        $foglio = $spreadsheet->getActiveSheet();

        if (! $comeTesto) {
            $foglio->fromArray($righe, null, 'A1');
        } else {
            /*
             * Celle di testo, non numeri.
             *
             * E' il caso che mette alla prova il parser: una cella numerica
             * l'ha gia' interpretata Excel, mentre «1.500» scritto come testo
             * - da un export, da un CSV, da un foglio formattato male -
             * arriva fino a noi cosi' com'e'.
             */
            foreach ($righe as $r => $riga) {
                foreach (array_values($riga) as $c => $valore) {
                    $foglio->setCellValueExplicit(
                        [$c + 1, $r + 1],
                        (string) $valore,
                        DataType::TYPE_STRING
                    );
                }
            }
        }

        $percorso = tempnam(sys_get_temp_dir(), 'piano').'.xlsx';
        (new Xlsx($spreadsheet))->save($percorso);

        return $percorso;
    }
}
