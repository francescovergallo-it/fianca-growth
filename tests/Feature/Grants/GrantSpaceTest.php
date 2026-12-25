<?php

namespace Tests\Feature\Grants;

use App\Jobs\AnswerGrantQuestion;
use App\Models\AiInteraction;
use App\Models\GrantProgram;
use App\Models\GrantProgramDocument;
use App\Models\GrantSpaceFile;
use App\Models\GrantSpaceQuestion;
use App\Models\GrantTextPage;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Grants\Space\DocumentPages;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Lo Spazio AI del bando, con PDF veri e risposte del modello simulate.
 */
class GrantSpaceTest extends TestCase
{
    use RefreshDatabase;

    private const PASSAGE = 'Le consulenze sono ammesse entro il 4% dell\'investimento';

    private static ?string $pdf = null;

    /** @var array<string, mixed> */
    private array $answer;

    private ?string $sent = null;

    private User $editor;

    private GrantProgram $program;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['services.gemini.api_key' => 'chiave-di-prova', 'fianca.ai.provider' => 'gemini_api']);
        Storage::fake('local');

        $this->editor = User::factory()->editor()->create(['must_change_password' => false]);
        $this->program = GrantProgram::factory()->create(['name' => 'Bando di prova']);
        $this->answer = $this->reply('Sì, entro il 4% [1].', [['numero' => 1, 'documento' => 'D1', 'pagina' => 2, 'passaggio' => self::PASSAGE]]);

        Http::preventStrayRequests();
        Http::fake(function (ClientRequest $request) {
            $this->sent = $request->body();

            return Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode($this->answer)]]]]]]);
        });
    }

    /**
     * @param  array<int, array<string, mixed>>  $fonti
     * @return array<string, mixed>
     */
    private function reply(string $risposta, array $fonti, bool $trovato = true): array
    {
        return ['trovato' => $trovato, 'risposta' => $risposta, 'fonti' => $fonti];
    }

    private function pdf(): string
    {
        return self::$pdf ??= Pdf::loadHTML('<p>Avviso pubblico di prova per gli investimenti delle imprese del territorio.</p>'
            .'<p style="page-break-before: always">Articolo 7. '.self::PASSAGE.', se documentate.</p>')->output();
    }

    private function ufficiale(string $status = GrantProgramDocument::TEXT_READABLE): GrantProgramDocument
    {
        Storage::disk('local')->put('grant-documents/avviso.pdf', $this->pdf());

        return $this->program->officialDocuments()->create([
            'tenant_id' => 'default', 'kind' => GrantProgramDocument::AVVISO, 'title' => 'Avviso', 'sha256' => hash('sha256', $status), 'version' => 1,
            'is_current' => true, 'acquired_at' => now(), 'disk' => 'local', 'path' => 'grant-documents/avviso.pdf', 'original_filename' => 'avviso.pdf',
            'mime_type' => 'application/pdf', 'size' => 1000, 'text_status' => $status, 'pages' => 2,
        ]);
    }

    /** @param  array<string, mixed>  $extra */
    private function chiedi(array $extra = [], ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->editor)->post(route('grant-programs.space.ask', $this->program), $extra + [
            'question' => 'Le consulenze sono ammesse?', 'scope' => GrantSpaceQuestion::QUICK,
        ]);
    }

    public function test_la_risposta_cita_documento_e_pagina_ritrovati_nel_pdf(): void
    {
        $document = $this->ufficiale();
        // Il modello sbaglia pagina: vale quella dove il passaggio c'è davvero.
        $this->answer['fonti'][0]['pagina'] = 1;

        $this->chiedi()->assertSessionHasNoErrors();

        $question = GrantSpaceQuestion::query()->sole();
        $this->assertSame(GrantSpaceQuestion::READY, $question->status, (string) $question->error);
        $this->assertTrue($question->found);
        $this->assertSame([$document->id, 2, true, 'ufficiale'], [
            $question->citations[0]['document_id'], $question->citations[0]['page'], $question->citations[0]['verified'], $question->citations[0]['kind'],
        ]);
        $this->assertSame(['pages' => 2, 'total' => 2, 'left' => [], 'blank' => []], $question->consulted);
        $this->assertSame($this->editor->id, AiInteraction::query()->sole()->user_id);

        $this->actingAs($this->editor)->get(route('grant-programs.space', $this->program))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Grants/Programs/Space')->has('questions', 1)->where('questions.0.running', false)
                ->has('documents', 1)->where('costs.mirata', fn ($cost) => $cost > 0));
    }

    /** Una risposta vera, con tutte le fonti giuste, aveva saltato due lettere dello stesso articolo. */
    public function test_si_chiede_di_scorrere_tutti_i_casi_e_di_non_dire_che_non_c_e_altro(): void
    {
        $this->ufficiale();
        $this->chiedi();

        $sent = json_encode(json_decode((string) $this->sent), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('scorri TUTTI i commi e tutte le lettere', (string) $sent);
        $this->assertStringContainsString('Non scrivere mai che non c\'è altro', (string) $sent);
        $this->assertStringContainsString('esaminati', (string) $sent);
    }

    public function test_un_passaggio_inventato_si_vede(): void
    {
        $this->ufficiale();
        $this->answer = $this->reply('Sì, senza limiti [1].', [
            ['numero' => 1, 'documento' => 'D1', 'pagina' => 1, 'passaggio' => 'Le consulenze sono sempre ammesse senza alcun limite'],
            ['numero' => 2, 'documento' => 'D9', 'pagina' => 1, 'passaggio' => 'Da un documento che non esiste'],
        ]);

        $this->chiedi();

        $citations = GrantSpaceQuestion::query()->sole()->citations;
        $this->assertCount(1, $citations);
        $this->assertFalse($citations[0]['verified']);
    }

    public function test_se_il_dato_non_c_e_lo_dice(): void
    {
        $this->ufficiale();
        $this->answer = $this->reply('Nelle pagine lette non si parla di questo.', [], trovato: false);

        $this->chiedi();

        $this->assertFalse(GrantSpaceQuestion::query()->sole()->found);
    }

    public function test_le_pagine_illeggibili_si_dicono(): void
    {
        $document = $this->ufficiale();
        // Conservata prima della pulizia: caratteri di controllo e parole senza senso.
        foreach ([1 => 'Ar\x00t\x01icolo 7. '.self::PASSAGE, 2 => str_repeat('3XEEOLFD GHOOD UHJLRQH ', 20)] as $page => $text) {
            GrantTextPage::query()->create(['tenant_id' => 'default', 'grant_program_document_id' => $document->id, 'page' => $page, 'text' => stripcslashes($text)]);
        }

        $this->chiedi();

        $question = GrantSpaceQuestion::query()->sole();
        $this->assertSame(['pages' => 1, 'total' => 1, 'left' => [], 'blank' => ['Avviso: 2']], $question->consulted);
        $this->assertSame(1, $question->citations[0]['page']);
        $this->assertStringNotContainsString('3XEEOLFD', (string) $this->sent);
    }

    public function test_senza_documenti_leggibili_non_si_spende(): void
    {
        $this->ufficiale(GrantProgramDocument::TEXT_SCAN);

        $this->chiedi()->assertSessionHas('error');

        $this->assertSame(0, GrantSpaceQuestion::query()->count());
        Http::assertNothingSent();
    }

    public function test_il_testo_dei_pdf_si_estrae_una_volta_sola(): void
    {
        $document = $this->ufficiale();
        $this->artisan('bandi:estrai-testi')->assertSuccessful();
        $this->assertSame([1, 2], GrantTextPage::query()->orderBy('page')->pluck('page')->all());

        // Senza più il file, il testo c'è ancora.
        Storage::disk('local')->delete($document->path);
        $this->assertStringContainsString('consulenze', app(DocumentPages::class)->texts($document)[2]);

        $this->artisan('bandi:estrai-testi')->assertSuccessful();
        $this->assertSame(2, GrantTextPage::query()->count());
    }

    public function test_un_documento_dello_studio_entra_nelle_risposte_ma_non_fra_gli_ufficiali(): void
    {
        $this->actingAs($this->editor)->post(route('grant-programs.space.files.store', $this->program), [
            'file' => UploadedFile::fake()->createWithContent('appunti.pdf', $this->pdf()), 'no_client_data' => true,
        ])->assertSessionHas('success');

        $file = GrantSpaceFile::query()->sole();
        $this->assertSame(0, $this->program->officialDocuments()->count());

        $this->chiedi();
        $this->assertSame('studio', GrantSpaceQuestion::query()->sole()->citations[0]['kind']);
        // Viaggia nel testo che il gateway maschera e registra, non come documento pubblico.
        $this->assertStringContainsString('PAGINE DEI DOCUMENTI DELLO STUDIO', AiInteraction::query()->sole()->prompt_sent);

        $this->actingAs($this->editor)->get(route('grant-programs.space.file', [$this->program, $file]))->assertOk();
        $this->actingAs($this->editor)->delete(route('grant-programs.space.files.destroy', [$this->program, $file]))->assertSessionHas('success');
        Storage::disk('local')->assertMissing($file->path);
        $this->assertSame(0, GrantTextPage::query()->count());
    }

    public function test_il_codice_fiscale_in_un_documento_dello_studio_non_esce(): void
    {
        $this->actingAs($this->editor)->post(route('grant-programs.space.files.store', $this->program), [
            'file' => UploadedFile::fake()->createWithContent('nota.pdf', Pdf::loadHTML('<p>Nota sul bando di prova, referente RSSMRA80A01H501U, sulle consulenze ammesse.</p>')->output()),
            'no_client_data' => true,
        ]);
        $this->chiedi();

        $this->assertNotNull($this->sent);
        $this->assertStringNotContainsString('RSSMRA80A01H501U', $this->sent);
    }

    public function test_un_file_si_aggiunge_solo_confermando_che_non_ha_dati_di_clienti(): void
    {
        $file = UploadedFile::fake()->createWithContent('appunti.pdf', $this->pdf());

        $this->actingAs($this->editor)->post(route('grant-programs.space.files.store', $this->program), ['file' => $file])
            ->assertSessionHasErrors('no_client_data');
        $this->assertSame(0, GrantSpaceFile::query()->count());
    }

    public function test_il_seguito_porta_la_domanda_di_prima(): void
    {
        $this->ufficiale();
        $this->chiedi();
        $first = GrantSpaceQuestion::query()->sole();

        $this->chiedi(['question' => 'E con quali documenti?', 'follows_id' => $first->id]);

        $this->assertStringContainsString('DOMANDE PRECEDENTI', (string) $this->sent);

        $altro = GrantSpaceQuestion::query()->create([
            'tenant_id' => 'default', 'grant_program_id' => GrantProgram::factory()->create()->id, 'scope' => 'mirata', 'question' => 'Altrove', 'status' => 'pronta', 'estimated_cost' => 0,
        ]);
        $this->chiedi(['follows_id' => $altro->id])->assertNotFound();
    }

    public function test_il_doppio_clic_non_paga_due_volte(): void
    {
        Queue::fake([AnswerGrantQuestion::class]);
        $this->ufficiale();

        $this->chiedi();
        $this->chiedi()->assertSessionHas('error');

        Queue::assertPushed(AnswerGrantQuestion::class, 1);
        $this->assertInstanceOf(ShouldBeEncrypted::class, new AnswerGrantQuestion(1));

        // Una risposta persa non blocca per sempre.
        $this->travel(GrantSpaceQuestion::STALE_MINUTES + 1)->minutes();
        $this->chiedi();
        Queue::assertPushed(AnswerGrantQuestion::class, 2);
    }

    public function test_un_guasto_del_modello_si_legge_e_si_puo_richiedere(): void
    {
        $this->ufficiale();
        $this->answer = ['altro' => 'formato'];

        $this->chiedi();

        $question = GrantSpaceQuestion::query()->sole();
        $this->assertSame(GrantSpaceQuestion::FAILED, $question->status);
        $this->assertStringContainsString('Riprova', (string) $question->error);
    }

    public function test_chi_legge_soltanto_vede_e_non_chiede_il_cliente_non_entra(): void
    {
        $this->ufficiale();
        $viewer = User::factory()->viewer()->create(['must_change_password' => false]);
        $cliente = User::factory()->create(['role' => 'client', 'must_change_password' => false]);

        $this->actingAs($viewer)->get(route('grant-programs.space', $this->program))->assertOk()->assertInertia(fn ($page) => $page->where('can.write', false));
        $this->chiedi(as: $viewer)->assertForbidden();
        $this->actingAs($cliente)->get(route('grant-programs.space', $this->program))->assertForbidden();
        $this->chiedi(as: $cliente)->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_domande_e_documenti_si_eliminano_solo_dal_loro_bando_e_da_chi_puo(): void
    {
        $this->ufficiale();
        $this->chiedi();
        $question = GrantSpaceQuestion::query()->sole();
        $altro = GrantProgram::factory()->create();
        $collega = User::factory()->editor()->create(['must_change_password' => false]);

        $this->actingAs($this->editor)->delete(route('grant-programs.space.questions.destroy', [$altro, $question]))->assertNotFound();
        $this->actingAs($collega)->delete(route('grant-programs.space.questions.destroy', [$this->program, $question]))->assertForbidden();
        $this->actingAs($this->editor)->delete(route('grant-programs.space.questions.destroy', [$this->program, $question]))->assertSessionHas('success');
        $this->assertSame(0, GrantSpaceQuestion::query()->count());
    }

    public function test_le_domande_di_un_altro_studio_non_esistono(): void
    {
        Tenant::query()->firstOrCreate(['id' => 'altro'], ['name' => 'Altro studio']);
        $question = GrantSpaceQuestion::query()->create([
            'grant_program_id' => $this->program->id, 'scope' => 'mirata', 'question' => 'Privata', 'status' => 'pronta', 'estimated_cost' => 0,
        ]);
        GrantSpaceQuestion::query()->whereKey($question->id)->toBase()->update(['tenant_id' => 'altro']);

        $this->actingAs($this->editor)->get(route('grant-programs.space', $this->program))->assertInertia(fn ($page) => $page->has('questions', 0));
        $this->actingAs($this->editor)->delete(route('grant-programs.space.questions.destroy', [$this->program, $question->id]))->assertNotFound();
    }

    public function test_spento_non_accetta_domande(): void
    {
        config(['fianca.grant_space.enabled' => false]);
        $this->ufficiale();

        $this->chiedi()->assertNotFound();
        $this->actingAs($this->editor)->get(route('grant-programs.space', $this->program))->assertOk()->assertInertia(fn ($page) => $page->where('can.write', false));
    }
}
