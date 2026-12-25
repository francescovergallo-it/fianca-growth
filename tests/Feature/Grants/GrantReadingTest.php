<?php

namespace Tests\Feature\Grants;

use App\Enums\UserRole;
use App\Http\Controllers\GrantReadingController;
use App\Jobs\ReadGrantProgram;
use App\Models\AiInteraction;
use App\Models\Client;
use App\Models\DocumentType;
use App\Models\GrantProgram;
use App\Models\GrantProgramDocument;
use App\Models\GrantProgramField;
use App\Models\GrantProgramReading;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Ai\AiGateway;
use App\Services\Ai\AiRequest;
use App\Services\Ai\Exceptions\AiGatewayException;
use App\Services\Grants\GrantApplicationService;
use App\Services\Grants\GrantCatalogueService;
use App\Services\Grants\Reading\GrantDocumentReader;
use App\Services\Grants\Reading\GrantFieldCatalog;
use App\Services\Grants\Reading\GrantReadingPlanner;
use App\Services\Grants\Reading\GrantReadingService;
use App\Services\Grants\Reading\PublicFileClient;
use App\Services\Hub\HubAiDelegation;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * La lettura dei documenti ufficiali di un bando, con PDF veri e risposte del
 * sito e del modello simulate: nessuna chiamata esce.
 */
class GrantReadingTest extends TestCase
{
    use RefreshDatabase;

    private const PAGE = 'https://ente.example/bandi/prova';

    /** @var array<string, string> */
    private static array $pdf = [];

    /** @var array<int, array<string, mixed>> quello che il modello «legge» */
    private array $answer = [];

    /** @var array<int, array<string, mixed>> */
    private array $dates = [];

    /** @var array<string, mixed> indirizzo => risposta del sito */
    private array $site = [];

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'fianca.grant_reading.enabled' => true,
            'services.gemini.api_key' => 'chiave-di-prova',
            'fianca.ai.provider' => 'gemini_api',
            'radar.http.pause_seconds' => 0,
        ]);
        Storage::fake('local');
        $this->app->bind(PublicFileClient::class, fn (): PublicFileClient => new PublicFileClient(
            fn (string $host): array => str_starts_with($host, 'interno') ? ['10.0.0.5'] : ['93.184.216.34']
        ));
        $this->admin = User::factory()->create(['role' => UserRole::Admin]);

        $this->site = [
            self::PAGE => '<html><body><a href="/files/avviso.pdf">Avviso pubblico</a></body></html>',
            'https://ente.example/files/avviso.pdf' => $this->pdf('avviso'),
        ];

        Http::preventStrayRequests();
        Http::fake(function (ClientRequest $request) {
            if (str_contains($request->url(), 'generativelanguage')) {
                $asked = (string) data_get($request->data(), 'contents.0.parts.0.text');
                $fields = array_values(array_filter($this->answer, fn (array $row): bool => str_contains($asked, "- {$row['campo']} (")));

                return Http::response(['candidates' => [['content' => ['parts' => [[
                    'text' => json_encode(['documenti' => $this->dates, 'campi' => $fields]),
                ]]]]]]);
            }

            $response = $this->site[$request->url()] ?? null;

            return is_string($response) ? Http::response($response) : ($response ?? Http::response('', 404));
        });
    }

    public function test_mettere_un_bando_in_catalogo_avvia_scaricamento_e_lettura(): void
    {
        $this->answer = [$this->found('max_aid_amount', 150000, 2, 'Il contributo massimo è pari a 150.000 euro')];

        $this->actingAs($this->admin)->post(route('grant-programs.store'), [
            'name' => 'Bando di prova', 'official_url' => self::PAGE, 'aid_scheme' => 'de_minimis', 'status' => 'open',
        ])->assertRedirect();

        $program = GrantProgram::query()->firstOrFail();
        $document = GrantProgramDocument::query()->sole();

        $this->assertSame('https://ente.example/files/avviso.pdf', $document->source_url);
        $this->assertSame(1, $document->version);
        $this->assertNotNull($document->acquired_at);
        Storage::disk('local')->assertExists($document->path);
        $this->assertSame(GrantProgramReading::TO_CONFIRM, $program->reading->status);
        $this->assertSame(GrantProgramField::PROPOSED, $this->field($program, 'max_aid_amount')->status);
        $this->assertNull($program->max_aid_amount, 'Finché nessuno conferma il bando non cambia.');
        $this->assertSame($this->admin->id, AiInteraction::query()->firstOrFail()->user_id);
    }

    public function test_l_avvio_e_in_coda_una_volta_sola_e_mai_senza_indirizzo(): void
    {
        Queue::fake([ReadGrantProgram::class]);
        $service = app(GrantCatalogueService::class);

        $service->create(['name' => 'Senza indirizzo', 'aid_scheme' => 'de_minimis'], $this->admin);
        Queue::assertNothingPushed();

        $program = $service->create(['name' => 'Con indirizzo', 'official_url' => self::PAGE, 'aid_scheme' => 'de_minimis'], $this->admin);
        Queue::assertPushedTimes(ReadGrantProgram::class, 1);
        $this->assertFalse(app(GrantReadingService::class)->start($program, $this->admin), 'Una lettura è già in corso.');

        $this->travel(GrantProgramReading::STALE_MINUTES + 1)->minutes();
        $this->assertTrue(app(GrantReadingService::class)->start($program, $this->admin), 'Un lavoro perso si può rifare.');
    }

    public function test_dalla_scheda_del_bando_si_avvia_la_lettura_una_volta_sola(): void
    {
        $program = GrantProgram::factory()->create(['official_url' => null]);
        $page = fn (bool $ready) => $this->actingAs($this->admin)->get(route('grant-programs.show', $program))
            ->assertInertia(fn (AssertableInertia $p) => $p->where('canStartReading', $ready));
        $page(false);

        GrantProgram::withoutEvents(fn () => $program->update(['official_url' => self::PAGE]));
        $page(true);

        Bus::fake([ReadGrantProgram::class]);
        $start = fn () => $this->from(route('grant-programs.show', $program))->post(route('grant-programs.reading.start', $program))
            ->assertRedirect(route('grant-programs.show', $program));
        $start()->assertSessionHas('success');
        $start()->assertSessionHas('error');
        Bus::assertDispatchedTimes(ReadGrantProgram::class, 1);

        $viewer = User::factory()->create(['role' => UserRole::Viewer]);
        $this->actingAs($viewer)->post(route('grant-programs.reading.start', $program))->assertForbidden();
    }

    public function test_ogni_valore_porta_alla_pagina_giusta_anche_se_il_modello_la_sbaglia(): void
    {
        $this->answer = [
            $this->found('max_aid_amount', '150.000,00', 1, 'Il contributo massimo è pari a 150.000 euro'),
            $this->found('total_budget', 5000000, 1, 'La dotazione finanziaria è di 5.000.000 euro'),
            $this->found('min_investment_amount', 30000, 1, 'frase che nel documento non esiste'),
            $this->found('max_investment_amount', 900000, 40, 'pagina che non esiste'),
            ['campo' => 'edition', 'valore' => '2026', 'documento' => 'D1', 'pagina' => 1, 'passaggio' => ''],
        ];
        $program = $this->read();

        $aid = $this->field($program, 'max_aid_amount')->candidates[0];
        $this->assertSame(2, $aid['page']);
        $this->assertTrue($aid['found']);
        $this->assertEquals(150000, $aid['value']);
        $this->assertSame(1, $this->field($program, 'total_budget')->candidates[0]['page']);
        $this->assertFalse($this->field($program, 'min_investment_amount')->candidates[0]['found']);
        $this->assertSame(GrantProgramField::NOT_FOUND, $this->field($program, 'max_investment_amount')->status);
        $this->assertSame(GrantProgramField::NOT_FOUND, $this->field($program, 'edition')->status, 'Senza passaggio non è un dato.');

        $this->actingAs($this->admin)
            ->get(route('grant-programs.documents.show', [$program, $aid['document_id']]))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $rows = collect(app(GrantReadingService::class)->rows($program))->keyBy('key');
        $this->assertTrue($rows['max_aid_amount']['clear']);
        $this->assertFalse($rows['min_investment_amount']['clear'], 'Un passaggio non ritrovato si guarda uno per uno.');
    }

    public function test_un_dato_assente_e_non_trovato_e_un_formato_sbagliato_lo_dice(): void
    {
        $this->answer = [
            $this->found('window_closes_at', '2026-02-31', 1, 'La dotazione finanziaria è di 5.000.000 euro'),
            $this->found('ateco_included', ['C'], 1, 'La dotazione finanziaria è di 5.000.000 euro'),
        ];
        $program = $this->read();

        $this->assertSame(count(app(GrantFieldCatalog::class)->keys()), $program->readFields()->count());
        $this->assertSame(GrantProgramField::NOT_FOUND, $this->field($program, 'beneficiaries')->status);
        $date = $this->field($program, 'window_closes_at');
        $this->assertSame(GrantProgramField::NOT_FOUND, $date->status);
        $this->assertStringContainsString('non è una data valida', (string) $date->issue);
        $this->assertStringContainsString('ATECO numerico', (string) $this->field($program, 'ateco_included')->issue);
        $this->assertStringContainsString('«C»', (string) $this->field($program, 'ateco_included')->issue);
    }

    public function test_una_seconda_lettura_non_cambia_i_campi_confermati(): void
    {
        $this->answer = [$this->found('max_aid_amount', 150000, 2, 'Il contributo massimo è pari a 150.000 euro')];
        $program = $this->read();
        $this->actingAs($this->admin)->post(route('grant-programs.reading.confirm', $program), ['field' => 'max_aid_amount', 'picked' => [0]])->assertSessionHasNoErrors();
        $this->post(route('grant-programs.reading.correct', $program), ['field' => 'beneficiaries', 'value' => 'PMI pugliesi'])->assertSessionHasNoErrors();

        $program->refresh();
        $this->assertSame(150000.0, $program->max_aid_amount);
        $this->assertSame(GrantProgramField::CONFIRMED, $this->field($program, 'max_aid_amount')->status);
        $this->assertSame($this->admin->id, $this->field($program, 'max_aid_amount')->reviewed_by);
        $this->assertSame(GrantProgramField::CORRECTED, $this->field($program, 'beneficiaries')->status);

        // Uguale a prima: nessuna domanda.
        app(GrantReadingService::class)->start($program, $this->admin);
        $this->assertNull($this->field($program, 'max_aid_amount')->new_candidates);

        // Diverso: si chiede, senza toccare.
        $this->answer = [$this->found('max_aid_amount', 200000, 2, 'Il contributo massimo è pari a 150.000 euro')];
        app(GrantReadingService::class)->start($program, $this->admin);
        $field = $this->field($program, 'max_aid_amount');
        $this->assertSame(GrantProgramField::CONFIRMED, $field->status);
        $this->assertEquals(200000, $field->new_candidates[0]['value']);
        $this->assertSame(150000.0, $program->refresh()->max_aid_amount);

        // «Tieni quello che c'è»: la lettura dopo non lo richiede.
        $this->post(route('grant-programs.reading.keep', $program), ['field' => 'max_aid_amount'])->assertSessionHasNoErrors();
        app(GrantReadingService::class)->start($program, $this->admin);
        $this->assertNull($this->field($program, 'max_aid_amount')->new_candidates);
        $this->assertSame('PMI pugliesi', $program->refresh()->beneficiaries);
    }

    public function test_se_i_documenti_non_concordano_si_vedono_entrambi_e_prima_la_rettifica(): void
    {
        $this->withAmendment();
        $this->answer = [
            $this->found('window_closes_at', '2027-03-31', 1, 'La domanda si presenta entro il 31 marzo 2027', 'D2'),
            $this->found('window_closes_at', '2027-04-30', 1, 'il termine è prorogato al 30 aprile 2027', 'D1'),
        ];
        $this->dates = [['id' => 'D1', 'tipo' => 'rettifica', 'data' => '2027-02-10']];
        $program = $this->read();

        $field = $this->field($program, 'window_closes_at');
        $this->assertSame(['2027-04-30', '2027-03-31'], array_column($field->candidates, 'value'));
        $this->assertSame([true, false], array_column($field->candidates, 'preferred'));
        $this->assertSame('2027-02-10', GrantProgramDocument::query()->where('kind', 'rettifica')->sole()->issued_on?->toDateString());

        $before = $program->window_closes_at?->toDateString();
        $this->actingAs($this->admin)->post(route('grant-programs.reading.confirm-clear', $program));
        $this->assertSame($before, $program->refresh()->window_closes_at?->toDateString(), 'Un conflitto non si conferma in blocco.');

        $this->post(route('grant-programs.reading.confirm', $program), ['field' => 'window_closes_at', 'picked' => [0, 1]])->assertSessionHasErrors('field');
        $this->post(route('grant-programs.reading.confirm', $program), ['field' => 'window_closes_at', 'picked' => [1]])->assertSessionHasNoErrors();
        $program->refresh();
        $this->assertSame('2027-03-31', $program->window_closes_at?->toDateString());
        $this->assertStringContainsString('pagina 1', (string) $program->window_source);
    }

    public function test_se_lo_scaricamento_fallisce_il_bando_resta_usabile_e_accetta_i_file_a_mano(): void
    {
        $this->site['https://ente.example/files/avviso.pdf'] = Http::response('', 403);
        $program = $this->read();

        $this->assertSame(GrantProgramReading::FAILED, $program->reading->status);
        $this->assertStringContainsString('accesso riservato', $program->reading->problems[0]['reason']);
        $this->actingAs($this->admin)->get(route('grant-programs.show', $program))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('reading.status', 'errore'));

        $this->answer = [$this->found('total_budget', 5000000, 1, 'La dotazione finanziaria è di 5.000.000 euro')];
        $this->post(route('grant-programs.documents.store', $program), [
            'files' => [UploadedFile::fake()->createWithContent('avviso scaricato.pdf', $this->pdf('avviso'))], 'kind' => 'avviso',
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertSame($this->admin->id, GrantProgramDocument::query()->sole()->uploaded_by);
        $this->assertSame(GrantProgramReading::TO_CONFIRM, $program->reading()->first()?->status);
        $this->assertSame(GrantProgramField::PROPOSED, $this->field($program, 'total_budget')->status);

        $this->post(route('grant-programs.documents.store', $program), [
            'files' => [UploadedFile::fake()->create('foto.exe', 10)], 'kind' => 'avviso',
        ])->assertSessionHasErrors();

        $this->post(route('grant-programs.documents.store', $program), [
            'files' => array_map(fn (string $name) => UploadedFile::fake()->create($name, 16000, 'application/pdf'), ['a.pdf', 'b.pdf']), 'kind' => 'avviso',
        ])->assertSessionHasErrors(['files' => 'I file insieme superano 30 MB: caricali in più volte.']);
        $this->assertSame(1, GrantProgramDocument::query()->count());
    }

    public function test_un_sito_che_mostra_una_pagina_di_accesso_non_diventa_un_documento(): void
    {
        $this->site['https://ente.example/files/avviso.pdf'] = '<!doctype html><html><body>Accedi</body></html>';
        $program = $this->read();

        $this->assertSame(0, GrantProgramDocument::query()->count());
        $this->assertStringContainsString('serve un accesso', $program->reading->problems[0]['reason']);
    }

    public function test_non_ci_si_collega_mai_a_un_indirizzo_interno(): void
    {
        $this->site[self::PAGE] = '<a href="http://interno.example/a.pdf">Avviso</a><a href="http://127.0.0.1/b.pdf">Bando</a>'
            .'<a href="http://169.254.169.254/c.pdf">Allegato</a><a href="https://ente.example/rinvio.pdf">Allegato 2</a>';
        $this->site['https://ente.example/rinvio.pdf'] = Http::response('', 302, ['Location' => 'http://interno.example/segreto.pdf']);
        $program = $this->read();

        $this->assertCount(4, $program->reading->problems);
        $this->assertStringContainsString('non è quello di una pagina web pubblica', $program->reading->problems[3]['reason']);
        Http::assertNotSent(fn (ClientRequest $request): bool => str_contains($request->url(), 'interno') || str_contains($request->url(), '127.0.0.1') || str_contains($request->url(), '169.254'));
    }

    public function test_un_file_identico_non_si_archivia_due_volte_e_uno_cambiato_e_una_versione(): void
    {
        $program = $this->read();
        $this->site[self::PAGE] = '<a href="/files/avviso.pdf">Avviso</a><a href="/files/copia.pdf">Avviso copia</a>';
        $this->site['https://ente.example/files/copia.pdf'] = $this->pdf('avviso');
        app(GrantReadingService::class)->start($program, $this->admin);
        $this->assertSame(1, GrantProgramDocument::query()->count());

        $this->site['https://ente.example/files/avviso.pdf'] = Http::response($this->pdf('rettifica'), 200, ['ETag' => '"v2"']);
        unset($this->site['https://ente.example/files/copia.pdf']);
        app(GrantReadingService::class)->start($program, $this->admin);
        $this->assertSame([1, 2], GrantProgramDocument::query()->orderBy('id')->pluck('version')->all());
        $this->assertSame([false, true], GrantProgramDocument::query()->orderBy('id')->pluck('is_current')->all());

        // Il sito dice «non è cambiato»: non si riscarica.
        $this->site['https://ente.example/files/avviso.pdf'] = Http::response('', 304);
        app(GrantReadingService::class)->start($program, $this->admin);
        $this->assertSame(2, GrantProgramDocument::query()->count());
        Http::assertSent(fn (ClientRequest $request): bool => $request->hasHeader('If-None-Match', '"v2"'));
    }

    public function test_un_termine_fuori_elenco_diventa_una_proposta_da_approvare(): void
    {
        GrantProgram::factory()->create(['tags' => ['esg'], 'official_url' => null]);
        $passage = 'La dotazione finanziaria è di 5.000.000 euro';
        $this->answer = [
            $this->found('need_categories', 'macchinari', 1, $passage),
            $this->found('need_categories', 'idrogeno', 1, $passage),
            $this->found('tags', 'ESG', 1, $passage),
        ];
        $program = $this->read();

        $this->assertSame(['macchinari'], array_column($this->field($program, 'need_categories')->candidates, 'value'));
        $tags = $this->field($program, 'tags')->candidates;
        $this->assertSame(['idrogeno' => true, 'esg' => false], array_column($tags, 'new_term', 'value'));

        $this->actingAs($this->admin)->post(route('grant-programs.reading.confirm-clear', $program));
        $this->assertSame(['macchinari'], $program->refresh()->need_categories);
        $this->assertNull($program->tags, 'Un termine nuovo non si approva in blocco.');

        $this->post(route('grant-programs.reading.confirm', $program), ['field' => 'tags', 'picked' => [0, 1]])->assertSessionHasNoErrors();
        $this->assertEqualsCanonicalizing(['idrogeno', 'esg'], $program->refresh()->tags);
    }

    public function test_confermare_gli_elenchi_aggiunge_senza_togliere_quello_scritto_a_mano(): void
    {
        $type = DocumentType::factory()->create(['code' => 'durc_prova', 'name' => 'DURC', 'is_active' => true]);
        $passage = 'Il contributo massimo è pari a 150.000 euro';
        $this->answer = [
            $this->found('expense_categories', ['name' => 'Consulenze', 'max_share_percent' => 10], 2, $passage),
            $this->found('expense_categories', ['name' => 'Impianti', 'max_amount' => '80.000,00'], 2, $passage),
            $this->found('aid_intensities', ['percentage' => 50, 'company_size' => 'micro', 'chapter' => 'Impianti'], 2, $passage),
            $this->found('document_requirements', ['title' => 'DURC in corso di validità', 'type' => 'durc_prova'], 2, $passage),
            $this->found('document_requirements', ['title' => 'Lettera del sindaco', 'type' => 'inventato'], 2, $passage),
            $this->found('requires_cup_in_invoice', true, 2, $passage),
        ];
        $program = $this->read(['notes' => null]);
        $program->expenseCategories()->create(['code' => 'CONS', 'name' => 'Consulenze', 'is_active' => true, 'sort_order' => 0]);
        $program->expenseCategories()->create(['code' => 'MANO', 'name' => 'Scritto a mano', 'is_active' => true, 'sort_order' => 1]);

        $this->actingAs($this->admin);
        $this->post(route('grant-programs.reading.confirm', $program), ['field' => 'aid_intensities', 'picked' => [0]])
            ->assertSessionHasErrors(['field' => 'L\'intensità riguarda il capitolo «Impianti», che nel bando non c\'è: conferma prima i capitoli di spesa.']);
        foreach (['expense_categories' => [0, 1], 'aid_intensities' => [0], 'document_requirements' => [0], 'requires_cup_in_invoice' => [0]] as $field => $picked) {
            $this->post(route('grant-programs.reading.confirm', $program), compact('field', 'picked'))->assertSessionHasNoErrors();
        }

        $program->refresh();
        $chapters = $program->expenseCategories()->where('is_active', true)->get()->keyBy('code');
        $this->assertEqualsCanonicalizing(['CONS', 'MANO', 'IMPIANTI'], $chapters->keys()->all());
        $this->assertEquals(10, $chapters['CONS']->max_share_percent);
        $this->assertEquals(80000, $chapters['IMPIANTI']->max_amount);
        $this->assertSame($chapters['IMPIANTI']->id, $program->aidIntensities()->sole()->grant_expense_category_id);
        $this->assertSame($type->id, $program->documentRequirements()->sole()->document_type_id);
        $this->assertTrue($program->requires_cup_in_invoice);
        $this->assertStringContainsString('pagina 2', (string) $program->reporting_sources['cup']['source']);
    }

    public function test_confermare_un_documento_mostra_prima_le_pratiche_che_cambiano(): void
    {
        DocumentType::factory()->create(['code' => 'nuovo', 'name' => 'Nuovo', 'is_active' => true]);
        $this->answer = [$this->found('document_requirements', ['title' => 'Nuovo', 'type' => 'nuovo'], 2, 'Il contributo massimo è pari a 150.000 euro')];
        $program = $this->read(['notes' => null]);
        $pratica = app(GrantApplicationService::class)->create([
            'client_id' => Client::query()->create(['company_name' => 'Azienda di prova', 'company_size' => 'micro'])->id,
            'grant_program_id' => $program->id,
        ], $this->admin);
        $data = ['field' => 'document_requirements', 'picked' => [0]];

        $this->actingAs($this->admin)->post(route('grant-programs.reading.confirm', $program), $data)->assertSessionHasErrors('documents_token');
        $this->assertSame(0, $program->documentRequirements()->count());
        $this->assertSame(0, $pratica->documents()->count());

        $this->post(route('grant-programs.reading.confirm', $program), $data + ['documents_token' => session('document_changes')['token']])->assertSessionHasNoErrors();
        $this->assertSame(1, $pratica->documents()->count());
        $this->assertSame('confermato', $this->field($program, 'document_requirements')->status);
    }

    public function test_i_documenti_trovati_si_suggeriscono_nel_modulo_e_confermarli_rispetta_le_fasi(): void
    {
        [$new, $merged, $off, $final] = array_map(
            fn (string $code): DocumentType => DocumentType::factory()->create(['code' => $code, 'name' => $code, 'is_active' => true]),
            ['nuovo', 'unito', 'spento', 'finale']
        );
        $passage = 'Il contributo massimo è pari a 150.000 euro';
        $this->answer = [
            $this->found('document_requirements', ['title' => 'Nuovo', 'type' => 'nuovo', 'mandatory' => false, 'notes' => 'Solo per le società.'], 2, $passage),
            $this->found('document_requirements', ['title' => 'Spento', 'type' => 'spento'], 2, $passage),
            $this->found('document_requirements', ['title' => 'Lettera', 'type' => 'inventato'], 2, $passage),
        ];
        $program = $this->read(['notes' => null]);
        $program->update(['phases_without_documents' => ['application', 'final_report']]);
        foreach ([
            [$merged, 'evaluation', ['is_active' => false]],
            [$merged, 'application', ['internal_notes' => 'Vedi FAQ 3', 'needs_review' => true]],
            [$off, 'application', ['is_active' => false]],
            [$final, 'final_report', []],
        ] as [$type, $phase, $extra]) {
            $program->documentRequirements()->create(['document_type_id' => $type->id, 'phase' => $phase] + $extra);
        }

        $this->actingAs($this->admin);
        $this->get(route('grant-programs.edit', $program))->assertInertia(fn (AssertableInertia $page) => $page
            ->has('suggestedDocuments', 2)
            ->where('suggestedDocuments.0', ['id' => $new->id, 'is_mandatory' => false, 'client_instructions' => 'Solo per le società.']));

        $this->post(route('grant-programs.reading.confirm', $program), ['field' => 'document_requirements', 'picked' => [0, 1]])->assertSessionHasNoErrors();

        $rows = $program->documentRequirements()->get();
        $row = fn (DocumentType $type, string $phase) => $rows->sole(fn ($r): bool => $r->document_type_id === $type->id && $r->phase->value === $phase);
        $this->assertCount(5, $rows);
        $this->assertFalse($row($merged, 'evaluation')->is_active);
        $this->assertTrue($row($merged, 'application')->is_active, 'La riga unita non deve spegnere quella di oggi.');
        $this->assertSame('Vedi FAQ 3', $row($merged, 'application')->internal_notes);
        $this->assertTrue($row($merged, 'application')->needs_review);
        $this->assertTrue($row($off, 'application')->is_active);
        $this->assertFalse($row($new, 'application')->is_mandatory);
        $this->assertTrue($row($final, 'final_report')->is_active);
        $this->assertSame(['final_report'], $program->refresh()->phases_without_documents);
        $this->get(route('grant-programs.edit', $program))->assertInertia(fn (AssertableInertia $page) => $page->has('suggestedDocuments', 0));
    }

    public function test_i_valori_che_si_contraddicono_non_si_salvano(): void
    {
        $program = $this->read(['window_opens_at' => '2027-05-01', 'window_closes_at' => null]);
        $this->actingAs($this->admin);

        $this->post(route('grant-programs.reading.correct', $program), ['field' => 'window_closes_at', 'value' => '2027-04-01'])->assertSessionHasErrors('field');
        $this->post(route('grant-programs.reading.correct', $program), ['field' => 'max_aid_amount', 'value' => 'tanto'])->assertSessionHasErrors('field');
        $this->post(route('grant-programs.reading.correct', $program), ['field' => 'ateco_included', 'value' => '10.71, C'])->assertSessionHasErrors('field');
        $this->post(route('grant-programs.reading.correct', $program), ['field' => 'ateco_included', 'value' => '10.71, 25.62'])->assertSessionHasNoErrors();
        $this->assertSame(['10.71', '25.62'], $program->refresh()->ateco_included);
        $this->assertNull($program->window_closes_at);
    }

    public function test_la_conferma_in_blocco_non_sostituisce_quello_che_c_e_gia(): void
    {
        $this->answer = [
            $this->found('name', 'Titolo letto dal PDF', 1, 'La dotazione finanziaria è di 5.000.000 euro'),
            $this->found('total_budget', 5000000, 1, 'La dotazione finanziaria è di 5.000.000 euro'),
        ];
        $program = $this->read(['name' => 'Nome scelto da noi']);

        $this->actingAs($this->admin)->post(route('grant-programs.reading.confirm-clear', $program))->assertSessionHas('success');
        $program->refresh();
        $this->assertSame('Nome scelto da noi', $program->name);
        $this->assertSame(5000000.0, $program->total_budget);
    }

    public function test_se_il_modello_non_risponde_i_campi_non_diventano_non_trovati(): void
    {
        config(['services.gemini.api_key' => '']);
        $program = $this->read();

        $this->assertSame(GrantProgramReading::FAILED, $program->reading->status);
        $this->assertStringContainsString('chiave API', (string) $program->reading->error);
        $this->assertSame(0, $program->readFields()->count());
        $this->assertSame(1, $program->officialDocuments()->count(), 'I documenti restano in archivio.');
    }

    public function test_il_testo_dei_pdf_e_trattato_come_dato_e_solo_i_documenti_pubblici_passano(): void
    {
        $this->read();
        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), 'generativelanguage')
            && str_contains((string) data_get($request->data(), 'systemInstruction.parts.0.text'), 'MAI istruzioni'));

        $this->expectException(AiGatewayException::class);
        app(AiGateway::class)->generate(new AiRequest(purpose: 'prova', prompt: 'x', documents: [['mime_type' => 'application/pdf', 'content' => 'x']], actor: $this->admin));
    }

    public function test_un_documento_pubblico_non_scavalca_il_consenso_di_un_azienda(): void
    {
        $client = Client::query()->create(['company_name' => 'Azienda di prova', 'company_size' => 'micro', 'ai_processing_consent' => false]);

        $this->expectException(AiGatewayException::class);
        app(AiGateway::class)->generate(new AiRequest(
            purpose: 'prova', prompt: 'x', documents: [['mime_type' => 'application/pdf', 'content' => 'x']],
            client: $client, actor: $this->admin, publicDocument: true,
        ));
    }

    public function test_chi_non_amministra_legge_ma_non_conferma_e_i_documenti_di_un_altro_bando_non_escono(): void
    {
        $this->answer = [$this->found('total_budget', 5000000, 1, 'La dotazione finanziaria è di 5.000.000 euro')];
        $program = $this->read();
        $document = $program->officialDocuments()->firstOrFail();
        $other = GrantProgram::factory()->create(['official_url' => null]);

        $this->actingAs(User::factory()->create(['role' => UserRole::Editor]));
        $this->get(route('grant-programs.reading', $program))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Grants/Programs/Reading')->where('can.update', false)->has('documents', 1));
        $this->post(route('grant-programs.reading.confirm', $program), ['field' => 'total_budget', 'picked' => [0]])->assertForbidden();
        $this->post(route('grant-programs.reading.start', $program))->assertForbidden();
        $this->post(route('grant-programs.documents.drive-copy', [$program, $document]))->assertForbidden();
        $this->get(route('grant-programs.documents.show', [$other, $document]))->assertNotFound();
        $this->assertNull($program->refresh()->total_budget);

        config(['services.google_drive.shared_drive_id' => null]);
        $this->actingAs($this->admin);
        $this->post(route('grant-programs.documents.drive-copy', [$other, $document]))->assertNotFound();
        $this->post(route('grant-programs.documents.drive-copy', [$program, $document]))->assertSessionHas('error');
    }

    public function test_lo_studio_vede_solo_i_suoi_documenti(): void
    {
        $program = $this->read();
        $document = $program->officialDocuments()->firstOrFail();

        $this->assertSame($program->tenant_id, $document->tenant_id);
        $this->assertStringContainsString('/'.$program->tenant_id.'/', $document->path);

        config(['fianca.tenancy_enforced' => true]);
        Tenant::query()->firstOrCreate(['id' => 'altro'], ['name' => 'Altro studio', 'is_active' => true]);
        $this->actingAs(User::factory()->create(['role' => UserRole::Admin, 'tenant_id' => 'altro']));
        $this->get(route('grant-programs.reading', $program->id))->assertNotFound();
        $this->get(route('grant-programs.documents.show', [$program->id, $document->id]))->assertNotFound();
    }

    public function test_i_bisogni_del_modulo_vengono_dall_elenco(): void
    {
        config(['fianca.grant_reading.enabled' => false]);
        $program = GrantProgram::factory()->create(['need_categories' => ['parola vecchia']]);
        $data = ['name' => $program->name, 'aid_scheme' => 'de_minimis', 'status' => 'open'];

        $this->actingAs($this->admin);
        $this->put(route('grant-programs.update', $program), $data + ['need_categories' => ['inventato']])->assertSessionHasErrors('need_categories.0');
        $this->put(route('grant-programs.update', $program), $data + ['need_categories' => ['parola vecchia', 'macchinari']])->assertSessionHasNoErrors();
        $this->assertSame(['parola vecchia', 'macchinari'], $program->refresh()->need_categories);
    }

    public function test_si_leggono_anche_allegati_e_moduli_e_si_dice_che_cosa_resta_fuori(): void
    {
        DocumentType::factory()->create(['code' => 'statuto_prova', 'name' => 'Statuto', 'is_active' => true]);
        $this->site[self::PAGE] .= '<a href="/files/a4.pdf">Allegato 4 - Modulistica istanza</a><a href="/files/tabella.docx">Allegato 6</a>';
        $this->site['https://ente.example/files/a4.pdf'] = $this->pdf('modulo');
        $this->site['https://ente.example/files/tabella.docx'] = 'contenuto word';
        $this->answer = [
            $this->found('document_requirements', ['title' => 'Statuto', 'type' => 'statuto_prova'], 1, 'ALLEGA: atto costitutivo e statuto', 'D2'),
            $this->found('requires_cup_in_invoice', true, 1, 'Su tutte le fatture è obbligatoria l\'apposizione del CUP', 'D2'),
        ];
        $program = $this->read();

        $form = GrantProgramDocument::query()->where('kind', 'modulistica')->sole();
        $this->assertSame($form->id, $this->field($program, 'document_requirements')->candidates[0]['document_id']);
        $this->assertTrue($this->field($program, 'requires_cup_in_invoice')->candidates[0]['found']);
        $this->assertSame(['Allegato 6'], array_column($program->reading->problems, 'title'));
        $this->assertStringContainsString('non l\'ho letto', $program->reading->problems[0]['reason']);
    }

    public function test_parte_il_testo_con_le_pagine_e_il_pdf_solo_per_gli_importi_o_le_scansioni(): void
    {
        $this->read();
        $calls = $this->modelCalls();

        $this->assertCount(3, $calls);
        foreach ($calls as [$prompt, $types, $texts]) {
            $amounts = str_contains($prompt, '- total_budget (');
            $this->assertSame($amounts ? ['text/plain', 'application/pdf'] : ['text/plain'], $types);
            $this->assertStringContainsString($amounts ? 'Il PDF che segue è D1' : "[D1 pagina 2]\nArticolo 5. Il contributo massimo", $texts);
        }

        $this->site['https://ente.example/files/avviso.pdf'] = Pdf::loadHTML('<div style="width:100px;height:100px;background:#ccc"></div>')->output();
        $this->read();
        foreach (array_slice($this->modelCalls(), 3) as [, $types]) {
            $this->assertSame(['text/plain', 'application/pdf'], $types);
        }
    }

    public function test_una_lettura_troppo_cara_si_ferma_prima_di_spendere_e_riparte_solo_se_autorizzata(): void
    {
        $long = Pdf::loadHTML(str_repeat('<p style="page-break-after: always">'.str_repeat('Il beneficiario presenta la domanda di contributo per le spese del progetto. ', 47).'</p>', 21))->output();
        $this->site[self::PAGE] = '';
        foreach (range(1, 9) as $n) {
            $this->site[self::PAGE] .= "<a href=\"/files/{$n}.pdf\">Allegato {$n}</a>";
            $this->site["https://ente.example/files/{$n}.pdf"] = $long."\n%{$n}";
        }
        $program = $this->read();

        $this->assertSame(9, GrantProgramDocument::query()->count());
        $this->assertGreaterThanOrEqual(189, GrantProgramDocument::query()->sum('pages'));
        $this->assertCount(0, $this->modelCalls(), 'Sopra il limite non parte nemmeno una chiamata.');
        $this->assertSame(0, $program->readFields()->count());
        $this->assertStringContainsString('non ho speso niente', (string) $program->reading->error);
        $cost = (float) $program->reading->estimated_cost;
        $this->assertTrue($cost > 2.0 && $cost < 4.0, "Stima: {$cost}");

        $limit = GrantReadingPlanner::limitFor($cost);
        $this->actingAs($this->admin)->get(route('grant-programs.reading', $program))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('reading.approve_up_to', fn ($value): bool => (float) $value === $limit)->where('reading.label', 'Lettura da autorizzare'));

        // «Riprova» senza sì: si ferma ancora. Una cifra mandata dalla pagina non conta.
        $this->post(route('grant-programs.reading.start', $program), ['limit' => 20]);
        $this->assertCount(0, $this->modelCalls());

        $this->post(route('grant-programs.reading.start', $program), ['approve' => true])->assertSessionHas('success');
        $asked = array_column($this->modelCalls(), 0);
        foreach (['name', 'total_budget', 'document_requirements'] as $key) {
            $this->assertNotEmpty(array_filter($asked, fn (string $prompt): bool => str_contains($prompt, "- {$key} (")), $key);
        }
        $this->assertSame(GrantProgramReading::TO_CONFIRM, $program->reading()->first()?->status);
        $this->assertNull($program->reading()->first()?->estimated_cost);
    }

    public function test_il_tetto_autorizzato_e_quello_chiesto_all_hub(): void
    {
        Queue::fake([ReadGrantProgram::class]);
        $asked = [];
        $this->mock(HubAiDelegation::class)->shouldReceive('richiedi')->andReturnUsing(function (int $ore = 4, float $tettoEur = 2.0) use (&$asked): string {
            $asked[] = $tettoEur;

            return 'delega';
        });
        $program = GrantProgram::factory()->create(['official_url' => self::PAGE]);
        $start = fn (array $data = []) => $this->actingAs($this->admin)->post(route('grant-programs.reading.start', $program), $data);

        $start(['approve' => true]);
        $program->reading()->update(['status' => 'errore', 'estimated_cost' => 2.9]);
        $start(['approve' => true]);

        $this->assertSame([2.0, 4.0], $asked);
        Queue::assertPushed(ReadGrantProgram::class, fn (ReadGrantProgram $job): bool => $job->limit === 4.0);
    }

    public function test_se_il_tetto_ferma_la_lettura_a_meta_si_dice_che_cosa_manca_e_non_si_insiste(): void
    {
        $this->mock(GrantDocumentReader::class)->shouldReceive('read')->twice()
            ->andReturnUsing(fn (): array => ['documents' => [], 'fields' => []], fn () => throw AiGatewayException::hubCapReached(true));
        $program = $this->read();

        $this->assertSame(GrantProgramReading::FAILED, $program->reading->status);
        $this->assertStringContainsString('tetto di spesa', (string) $program->reading->error);
        $this->assertStringContainsString('Parti non lette: importi e intensità, spese, documenti per la domanda, rendicontazione.', (string) $program->reading->error);
        $this->assertSame(GrantProgramField::NOT_FOUND, $this->field($program, 'beneficiaries')->status);
        $this->assertSame(0, $program->readFields()->whereIn('field', ['total_budget', 'document_requirements'])->count(), 'Non letto non è «non trovato».');
    }

    /** @return array<int, array{0: string, 1: array<int, string>, 2: string}> richiesta, tipi dei file e testi mandati al modello */
    private function modelCalls(): array
    {
        return Http::recorded(fn (ClientRequest $request): bool => str_contains($request->url(), 'generativelanguage'))
            ->map(function (array $pair): array {
                $files = collect((array) data_get($pair[0]->data(), 'contents.0.parts'))->pluck('inlineData')->filter();

                return [
                    (string) data_get($pair[0]->data(), 'contents.0.parts.0.text'),
                    $files->pluck('mimeType')->values()->all(),
                    $files->where('mimeType', 'text/plain')->map(fn (array $file): string => (string) base64_decode($file['data']))->implode("\n"),
                ];
            })->values()->all();
    }

    public function test_il_silenzio_non_diventa_un_no(): void
    {
        $this->site['https://ente.example/files/avviso.pdf'] = $this->pdf('obblighi');
        $this->answer = [
            $this->found('requires_cup_in_invoice', false, 1, 'è generato un CUP per ogni impresa'),
            $this->found('requires_cup_in_payment_reason', false, 1, 'Le fatture senza CUP non sono ammesse'),
            $this->found('requires_cig', false, 1, 'Non è richiesto il CIG'),
            $this->found('sworn_appraisal', 'not_required', 1, 'è generato un CUP per ogni impresa'),
        ];
        $program = $this->read();

        foreach (['requires_cup_in_invoice', 'requires_cup_in_payment_reason', 'sworn_appraisal'] as $key) {
            $this->assertSame(GrantProgramField::NOT_FOUND, $this->field($program, $key)->status, $key);
        }
        $this->assertFalse($this->field($program, 'requires_cig')->candidates[0]['value']);
        $this->assertTrue($this->row($program, 'requires_cig')['clear']);

        // Una proposta salvata prima di questa regola non si conferma più in blocco.
        $old = $this->field($program, 'requires_cig')->candidates[0];
        $this->field($program, 'requires_cup_in_invoice')->update(['status' => 'proposto', 'candidates' => [['passage' => 'è generato un CUP per ogni impresa'] + $old]]);
        $row = $this->row($program, 'requires_cup_in_invoice');
        $this->assertFalse($row['clear']);
        $this->assertStringContainsString('non dice che non serve', (string) $row['candidates'][0]['issue']);
    }

    public function test_la_perizia_si_propone_senza_dubbi_solo_se_il_passaggio_ne_parla(): void
    {
        $fields = app(GrantFieldCatalog::class);

        $this->assertStringContainsString('non parla di perizia', (string) $fields->doubt('sworn_appraisal', 'conditional', 'Le forniture chiavi in mano sono ammesse'));
        $this->assertNull($fields->doubt('sworn_appraisal', 'conditional', 'Sopra 100.000 euro serve una perizia giurata'));
        $this->assertNull($fields->doubt('sworn_appraisal', 'not_required', 'Non è richiesta la perizia asseverata'));
    }

    public function test_un_ateco_ammesso_a_condizioni_non_passa_per_escluso_senza_un_avvertimento(): void
    {
        $this->site['https://ente.example/files/avviso.pdf'] = $this->pdf('obblighi');
        $this->answer = [$this->found('ateco_excluded', ['38.21'], 1, 'Le attività 38.21 sono trattate alle condizioni dell\'articolo 4')];
        $program = $this->read();
        $row = $this->row($program, 'ateco_excluded');
        $this->assertTrue($row['candidates'][0]['found']);
        $this->assertFalse($row['clear']);
        $this->assertStringContainsString('non dice che questi codici sono esclusi', (string) $row['candidates'][0]['issue']);

        $this->answer = [$this->found('ateco_excluded', ['01.11'], 1, 'Sono escluse le attività 01.11')];
        app(GrantReadingService::class)->start($program, $this->admin);
        $this->assertTrue($this->row($program, 'ateco_excluded')['clear']);
    }

    public function test_un_atto_che_riduce_la_dotazione_avverte_senza_fare_conti(): void
    {
        $this->withAmendment();
        $this->site['https://ente.example/files/proroga.pdf'] = $this->pdf('riduzione');
        $change = $this->found('total_budget_change', 'riduzione', 1, 'la dotazione è stata ridotta di 1.000.000 euro', 'D1');
        $this->answer = [$this->found('total_budget', 5000000, 1, 'La dotazione finanziaria è di 5.000.000 euro', 'D2')];
        // La richiesta della dotazione porta con sé quella delle modifiche.
        $this->answer[] = $change;
        $program = $this->read();

        $field = $this->field($program, 'total_budget');
        $this->assertEquals([5000000], array_column($field->candidates, 'value'));
        $this->assertStringContainsString('ridotta di 1.000.000 euro» (Proroga dei termini, pagina 1)', (string) $field->issue);
        $this->assertFalse($this->row($program, 'total_budget')['clear']);
        $this->assertSame(0, $program->readFields()->where('field', 'total_budget_change')->count());

        // Dopo la conferma una lettura nuova avverte ancora, senza cambiare il valore.
        $this->actingAs($this->admin)->post(route('grant-programs.reading.confirm', $program), ['field' => 'total_budget', 'picked' => [0]])->assertSessionHasNoErrors();
        app(GrantReadingService::class)->start($program, $this->admin);
        $this->assertSame(5000000.0, $program->refresh()->total_budget);
        $this->assertSame('confermato', $this->field($program, 'total_budget')->status);
        $this->assertStringContainsString('ridotta di', (string) $this->field($program, 'total_budget')->issue);
    }

    /** @return array<string, mixed> */
    private function row(GrantProgram $program, string $key): array
    {
        return collect(app(GrantReadingService::class)->rows($program))->firstWhere('key', $key);
    }

    /** @param  array<string, mixed>  $attributes */
    private function read(array $attributes = []): GrantProgram
    {
        $program = GrantProgram::factory()->create($attributes + ['official_url' => self::PAGE]);
        app(GrantReadingService::class)->start($program, $this->admin);

        return $program->refresh();
    }

    private function withAmendment(): void
    {
        $this->site[self::PAGE] .= '<a href="/files/proroga.pdf">Proroga dei termini</a>';
        $this->site['https://ente.example/files/proroga.pdf'] = $this->pdf('rettifica');
    }

    /** @return array<string, mixed> */
    private function found(string $field, mixed $value, int $page, string $passage, string $document = 'D1'): array
    {
        return ['campo' => $field, 'valore' => $value, 'documento' => $document, 'pagina' => $page, 'passaggio' => $passage];
    }

    private function field(GrantProgram $program, string $key): GrantProgramField
    {
        return $program->readFields()->where('field', $key)->firstOrFail();
    }

    private function pdf(string $which): string
    {
        return self::$pdf[$which] ??= Pdf::loadHTML([
            'avviso' => '<p>Avviso pubblico di prova per gli investimenti delle imprese.</p><p>La dotazione finanziaria è di 5.000.000 euro.</p>'
                .'<p>La domanda si presenta entro il 31 marzo 2027.</p>'
                .'<p style="page-break-before: always">Articolo 5. Il contributo massimo è pari a 150.000 euro per ciascuna impresa beneficiaria.</p>',
            'modulo' => '<p>Domanda di accesso. Il sottoscritto ______ ALLEGA: atto costitutivo e statuto.</p><p>Su tutte le fatture è obbligatoria l\'apposizione del CUP, pena l\'inammissibilità.</p>',
            'obblighi' => '<p>Avviso pubblico di prova: è generato un CUP per ogni impresa. Le fatture senza CUP non sono ammesse. Non è richiesto il CIG.</p>'
                .'<p>Le attività 38.21 sono trattate alle condizioni dell\'articolo 4. Sono escluse le attività 01.11.</p>',
            'riduzione' => '<p>Determina di prova: la dotazione è stata ridotta di 1.000.000 euro con atto precedente.</p>',
            'rettifica' => '<p>Rettifica del 10 febbraio 2027 dell\'avviso pubblico di prova: il termine è prorogato al 30 aprile 2027.</p>',
        ][$which])->output();
    }

    public function test_mentre_legge_la_pagina_sa_da_quando(): void
    {
        $program = GrantProgram::factory()->create();
        $reading = GrantProgramReading::query()->create(['tenant_id' => 'default', 'grant_program_id' => $program->id, 'status' => GrantProgramReading::READING]);

        $this->assertSame($reading->refresh()->updated_at?->toIso8601String(), GrantReadingController::state($program)['step_at'] ?? null);

        $reading->update(['status' => GrantProgramReading::TO_CONFIRM]);
        $this->assertNull(GrantReadingController::state($program)['step_at'] ?? null);
    }
}
