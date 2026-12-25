<?php

namespace Tests\Feature\Grants;

use App\Models\AuditLog;
use App\Models\GrantFaq;
use App\Models\GrantProgram;
use App\Models\GrantProgramDocument;
use App\Models\GrantSpaceQuestion;
use App\Models\GrantTextPage;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Grants\Space\GrantFaqService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Le domande frequenti del bando e le domande simili già risposte.
 */
class GrantFaqTest extends TestCase
{
    use RefreshDatabase;

    private const PASSAGE = 'Le consulenze sono ammesse entro il 4% dell\'investimento';

    private User $editor;

    private GrantProgram $program;

    private GrantProgramDocument $avviso;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        Http::preventStrayRequests();
        config(['services.gemini.api_key' => 'chiave-di-prova', 'fianca.ai.provider' => 'gemini_api']);
        Http::fake(fn () => Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode(['trovato' => true, 'risposta' => 'Nuova.', 'fonti' => []])]]]]]]));

        $this->editor = User::factory()->editor()->create(['must_change_password' => false]);
        $this->program = GrantProgram::factory()->create();
        $this->avviso = $this->documento('Avviso', GrantProgramDocument::AVVISO, 'Articolo 7. '.self::PASSAGE.', se documentate.');
    }

    private function documento(string $title, string $kind, string $text): GrantProgramDocument
    {
        $document = $this->program->officialDocuments()->create([
            'tenant_id' => 'default', 'kind' => $kind, 'title' => $title, 'sha256' => hash('sha256', $title), 'version' => 1, 'is_current' => true,
            'acquired_at' => now(), 'disk' => 'local', 'path' => 'x.pdf', 'original_filename' => 'x.pdf', 'mime_type' => 'application/pdf',
            'size' => 1, 'text_status' => GrantProgramDocument::TEXT_READABLE, 'pages' => 1,
        ]);
        GrantTextPage::query()->create(['tenant_id' => 'default', 'grant_program_document_id' => $document->id, 'page' => 1, 'text' => $text]);

        return $document;
    }

    /** @param  array<string, mixed>  $extra */
    private function risposta(array $extra = []): GrantSpaceQuestion
    {
        return GrantSpaceQuestion::query()->create($extra + [
            'tenant_id' => 'default', 'grant_program_id' => $this->program->id, 'user_id' => $this->editor->id, 'scope' => 'mirata',
            'question' => 'Quali spese di consulenza sono ammesse?', 'status' => GrantSpaceQuestion::READY, 'answer' => 'Sì, entro il 4% [1].', 'found' => true,
            'citations' => [['number' => 1, 'kind' => 'ufficiale', 'document_id' => $this->avviso->id, 'document' => 'Avviso', 'page' => 1, 'passage' => self::PASSAGE, 'verified' => true]],
            'estimated_cost' => 0.1,
        ]);
    }

    /** @param  array<string, mixed>  $extra */
    private function metti(GrantSpaceQuestion $question, array $extra = [], ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->editor)->post(route('grant-programs.faqs.store', [$this->program, $question]), $extra + [
            'question' => $question->question, 'answer' => $question->answer, 'checked' => true, 'no_client_data' => true,
        ]);
    }

    private function chiedi(string $question, array $extra = []): TestResponse
    {
        return $this->actingAs($this->editor)->post(route('grant-programs.space.ask', $this->program), $extra + ['question' => $question, 'scope' => 'mirata']);
    }

    /** @return array<string, mixed> */
    private function faq(): array
    {
        return app(GrantFaqService::class)->rows($this->program)[0];
    }

    public function test_entra_solo_con_la_conferma_di_una_persona_e_si_vede_nel_bando(): void
    {
        $question = $this->risposta();

        $this->metti($question, ['checked' => false])->assertSessionHasErrors('checked');
        $this->metti($question, ['no_client_data' => false])->assertSessionHasErrors('no_client_data');
        $this->assertSame(0, GrantFaq::query()->count());

        $this->metti($question)->assertSessionHas('success');
        $this->metti($question)->assertSessionHas('error');
        $this->assertSame(1, GrantFaq::query()->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'grant_faq.checked')->count());

        // Anche chi legge soltanto.
        $viewer = User::factory()->viewer()->create(['must_change_password' => false]);
        $this->actingAs($viewer)->get(route('grant-programs.show', $this->program))
            ->assertInertia(fn ($page) => $page->has('faqs.rows', 1)->where('faqs.rows.0.by', $this->editor->name)
                ->where('faqs.rows.0.edited', false)->where('faqs.rows.0.stale', false)->where('faqs.can_write', false));
        $this->actingAs($viewer)->get(route('grant-programs.space', $this->program))
            ->assertInertia(fn ($page) => $page->has('faqs', 1)->where('questions.0.in_faqs', true)->where('questions.0.can_faq', false));
    }

    public function test_una_risposta_senza_tutte_le_fonti_ritrovate_non_entra(): void
    {
        $senza = $this->risposta(['citations' => []]);
        $falsa = $this->risposta(['citations' => [['verified' => false] + $senza->replicate()->citations + ['number' => 1, 'kind' => 'ufficiale', 'document_id' => $this->avviso->id, 'document' => 'Avviso', 'page' => 1, 'passage' => 'inventato']]]);
        $assente = $this->risposta(['found' => false]);

        foreach ([$senza, $falsa, $assente] as $question) {
            $this->metti($question)->assertSessionHas('error');
        }

        $this->assertSame(0, GrantFaq::query()->count());
    }

    public function test_resta_senza_la_domanda_e_senza_la_persona(): void
    {
        $question = $this->risposta();
        $this->metti($question, ['answer' => 'Sì, fino al 4%, se documentate [1].']);
        $name = $this->editor->name;

        $question->delete();
        $this->editor->delete();

        $this->assertTrue($this->faq()['edited']);
        $this->assertSame($name, $this->faq()['by']);
    }

    public function test_un_documento_ufficiale_nuovo_la_mette_da_ricontrollare_finche_qualcuno_la_riconferma(): void
    {
        $this->metti($this->risposta());
        $this->documento('Rettifica', GrantProgramDocument::RETTIFICA, 'Si proroga il termine.');
        $this->assertTrue($this->faq()['stale']);

        $this->actingAs($this->editor)->put(route('grant-programs.faqs.update', [$this->program, $this->faq()['id']]), [
            'question' => 'Le consulenze sono ammesse?', 'answer' => 'Sì, entro il 4% [1].', 'checked' => true, 'no_client_data' => true,
        ])->assertSessionHas('success');

        $this->assertFalse($this->faq()['stale']);
        $this->assertFalse($this->faq()['edited']);
    }

    public function test_se_il_documento_citato_cambia_la_fonte_si_ricerca_in_quello_nuovo(): void
    {
        $this->metti($this->risposta());
        $this->avviso->update(['is_current' => false]);
        $this->assertTrue($this->faq()['stale']);
        $dati = ['question' => 'Le consulenze sono ammesse?', 'answer' => 'Sì [1].', 'checked' => true, 'no_client_data' => true];
        $url = route('grant-programs.faqs.update', [$this->program, $this->faq()['id']]);

        // Il passaggio non c'è più da nessuna parte: non si può confermare.
        $this->documento('Allegato', GrantProgramDocument::ALLEGATO, 'Modello di domanda.');
        $this->actingAs($this->editor)->put($url, $dati)->assertSessionHas('error');
        $this->assertTrue($this->faq()['stale']);

        $nuovo = $this->documento('Avviso nuovo', GrantProgramDocument::AVVISO, 'Art. 7. '.self::PASSAGE.'.');
        $this->actingAs($this->editor)->put($url, $dati)->assertSessionHas('success');
        $this->assertFalse($this->faq()['stale']);
        $this->assertSame($nuovo->id, $this->faq()['citations'][0]['document_id']);
    }

    public function test_una_domanda_simile_si_mostra_prima_di_spendere(): void
    {
        $this->risposta();

        $this->chiedi('Le consulenze sono ammesse?')->assertSessionHas('grant_space_similar', fn (array $rows): bool => count($rows) === 1 && $rows[0]['checked'] === false && $rows[0]['claims_complete'] === false);
        $this->assertSame(1, GrantSpaceQuestion::query()->count());
        Http::assertNothingSent();

        // La persona vuole chiedere lo stesso.
        $this->chiedi('Le consulenze sono ammesse?', ['anyway' => true])->assertSessionMissing('grant_space_similar');
        $this->assertSame(2, GrantSpaceQuestion::query()->count());
    }

    public function test_le_faq_vengono_prima_e_una_domanda_diversa_parte_subito(): void
    {
        $this->metti($this->risposta());
        $this->risposta(['question' => 'Le consulenze sono ammesse?']);

        $this->chiedi('Le consulenze sono ammesse?')->assertSessionHas('grant_space_similar', fn (array $rows): bool => count($rows) === 2 && $rows[0]['checked'] === true);

        $this->chiedi('Entro quando si presenta la domanda di contributo?')->assertSessionMissing('grant_space_similar');
        Http::assertSentCount(1);
    }

    public function test_un_seguito_non_si_propone_e_non_si_ferma(): void
    {
        $prima = $this->risposta();
        $this->risposta(['question' => 'E con quali documenti giustificativi?', 'follows_id' => $prima->id]);

        $this->chiedi('Con quali documenti giustificativi?')->assertSessionMissing('grant_space_similar');
        $this->chiedi('Quali spese di consulenza sono ammesse?', ['follows_id' => $prima->id])->assertSessionMissing('grant_space_similar');
    }

    public function test_solo_chi_scrive_e_solo_nel_suo_bando_e_nel_suo_studio(): void
    {
        $question = $this->risposta();
        $viewer = User::factory()->viewer()->create(['must_change_password' => false]);
        $cliente = User::factory()->create(['role' => 'client', 'must_change_password' => false]);
        $this->metti($question, as: $viewer)->assertForbidden();
        $this->metti($question, as: $cliente)->assertForbidden();
        $this->metti($question);

        $faq = GrantFaq::query()->sole();
        $altro = GrantProgram::factory()->create();
        $dati = ['question' => 'Domanda', 'answer' => 'Risposta', 'checked' => true, 'no_client_data' => true];
        $this->actingAs($this->editor)->put(route('grant-programs.faqs.update', [$altro, $faq]), $dati)->assertNotFound();
        $this->actingAs($this->editor)->delete(route('grant-programs.faqs.destroy', [$altro, $faq]))->assertNotFound();
        $this->actingAs($this->editor)->post(route('grant-programs.faqs.store', [$altro, $question]), $dati)->assertNotFound();
        $this->actingAs($viewer)->delete(route('grant-programs.faqs.destroy', [$this->program, $faq]))->assertForbidden();

        Tenant::query()->firstOrCreate(['id' => 'altro'], ['name' => 'Altro studio']);
        GrantFaq::query()->whereKey($faq->id)->toBase()->update(['tenant_id' => 'altro']);
        $this->assertSame([], app(GrantFaqService::class)->rows($this->program));
        $this->actingAs($this->editor)->delete(route('grant-programs.faqs.destroy', [$this->program, $faq->id]))->assertNotFound();

        GrantFaq::query()->withoutGlobalScopes()->toBase()->update(['tenant_id' => 'default']);
        $this->actingAs($this->editor)->delete(route('grant-programs.faqs.destroy', [$this->program, $faq->id]))->assertSessionHas('success');
        $this->assertSame(0, GrantFaq::query()->count());
    }

    #[DataProvider('chiusure')]
    public function test_una_risposta_che_dice_che_non_c_e_altro_si_segnala(string $answer, bool $expected): void
    {
        $this->assertSame($expected, (new GrantSpaceQuestion(['answer' => $answer]))->claimsComplete());
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function chiusure(): array
    {
        return [
            'altre vie' => ['Non ho trovato altre vie nel testo.', true],
            'prevede solo' => ['Il testo prevede solo l\'adesione a un programma altrui [1].', true],
            'unico' => ['È l\'unico caso ammesso.', true],
            'nessun altro' => ['Nessun altro soggetto può partecipare.', true],
            'elenco prudente' => ['Nelle pagine lette ho trovato questi casi: - le imprese innovative [1].', false],
            'altre spese' => ['Sono ammesse anche altre spese [2].', false],
        ];
    }
}
