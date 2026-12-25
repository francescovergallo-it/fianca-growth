<?php

namespace Tests\Feature\ClientArea;

use App\Enums\GrantApplicationStatus;
use App\Models\Alert;
use App\Models\Client;
use App\Models\ClientNotification;
use App\Models\Expense;
use App\Models\ExpenseOpinion;
use App\Models\GrantApplication;
use App\Models\GrantExpenseCategory;
use App\Models\GrantProgram;
use App\Models\GrantProgramDocument;
use App\Models\InvestmentPlanVersion;
use App\Models\MessageThread;
use App\Models\User;
use App\Services\Grants\GrantApplicationService;
use App\Services\Grants\InvestmentPlanService;
use App\Services\Grants\Opinions\ExpenseOpinionService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Le spese viste dal cliente: il capitolo, l'avviso sui limiti e la domanda
 * «Questa spesa è ammissibile?» con la risposta dello studio.
 */
class ExpenseQuestionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $person;

    private Client $client;

    private GrantProgram $program;

    private GrantApplication $application;

    private GrantExpenseCategory $chapter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        Http::preventStrayRequests();
        config(['services.gemini.api_key' => 'chiave-di-prova', 'fianca.ai.provider' => 'gemini_api']);

        $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
        $this->client = Client::query()->create(['tenant_id' => 'default', 'company_name' => 'Azienda Riconoscibile', 'vat_number' => '01234567890', 'company_size' => 'micro']);
        $this->person = User::factory()->clientUser($this->client->id)->create(['must_change_password' => false]);
        $this->program = GrantProgram::factory()->create(['excluded_expenses' => 'Non sono ammessi i beni usati.', 'notes' => null]);
        $this->chapter = $this->program->expenseCategories()->create(['code' => 'MAC', 'name' => 'Macchinari', 'sort_order' => 0, 'is_active' => true]);
        $this->application = app(GrantApplicationService::class)->create(
            ['client_id' => $this->client->id, 'grant_program_id' => $this->program->id, 'code' => 'PRA-77'], $this->admin
        );
        app(InvestmentPlanService::class)->createVersion($this->application, InvestmentPlanVersion::KIND_SUBMITTED, [
            ['grant_expense_category_id' => $this->chapter->id, 'description' => 'Tornio', 'planned_amount' => 1000],
        ], $this->admin);
        $this->application->forceFill(['status' => GrantApplicationStatus::Ammessa])->save();
    }

    private function xml(float $amount = 100): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('fattura.xml', <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<FatturaElettronica><FatturaElettronicaHeader><CedentePrestatore><DatiAnagrafici>
<IdFiscaleIVA><IdPaese>IT</IdPaese><IdCodice>11111111111</IdCodice></IdFiscaleIVA>
<Anagrafica><Denominazione>Officine Esempio</Denominazione></Anagrafica></DatiAnagrafici></CedentePrestatore></FatturaElettronicaHeader>
<FatturaElettronicaBody><DatiGenerali><DatiGeneraliDocumento><TipoDocumento>TD01</TipoDocumento><Divisa>EUR</Divisa><Data>2026-11-10</Data><Numero>FT-2026-12</Numero></DatiGeneraliDocumento></DatiGenerali>
<DatiBeniServizi><DettaglioLinee><NumeroLinea>1</NumeroLinea><Descrizione>Tornio a controllo numerico</Descrizione><PrezzoTotale>{$amount}</PrezzoTotale></DettaglioLinee>
<DatiRiepilogo><ImponibileImporto>{$amount}</ImponibileImporto><Imposta>22.00</Imposta></DatiRiepilogo></DatiBeniServizi></FatturaElettronicaBody></FatturaElettronica>
XML);
    }

    private function upload(array $data): TestResponse
    {
        return $this->actingAs($this->person)->post(route('client-area.applications.expenses.store', $this->application->id), $data);
    }

    private function expense(): Expense
    {
        $this->upload(['files' => [$this->xml()], 'grant_expense_category_id' => $this->chapter->id])->assertSessionHas('success');

        return Expense::query()->latest('id')->firstOrFail();
    }

    private function officialPdf(string $text): GrantProgramDocument
    {
        $content = Pdf::loadHTML('<p>'.e($text).'</p>')->output();
        Storage::disk('local')->put('bandi/avviso.pdf', $content);

        return $this->program->officialDocuments()->create([
            'tenant_id' => 'default', 'kind' => GrantProgramDocument::AVVISO, 'title' => 'Avviso pubblico', 'sha256' => hash('sha256', $content),
            'version' => 1, 'is_current' => true, 'acquired_at' => now(), 'disk' => 'local', 'path' => 'bandi/avviso.pdf',
            'original_filename' => 'avviso.pdf', 'mime_type' => 'application/pdf', 'size' => strlen($content),
        ]);
    }

    private function ask(?Expense $expense = null, ?string $message = null): ExpenseOpinion
    {
        $this->actingAs($this->person)
            ->post(route('client-area.applications.expenses.opinion', [$this->application->id, ($expense ?? $this->expense())->id]), ['message' => $message])
            ->assertSessionHas('success');

        return ExpenseOpinion::query()->latest('id')->firstOrFail();
    }

    private function reply(ExpenseOpinion $opinion, array $data): TestResponse
    {
        return $this->actingAs($this->admin)->post(route('threads.reply', $opinion->message_thread_id), $data);
    }

    // --- Il capitolo ---

    public function test_il_capitolo_scelto_dal_cliente_resta_una_proposta(): void
    {
        $expense = $this->expense();

        $this->assertNull($expense->grant_expense_category_id);
        $this->assertSame($this->chapter->id, $expense->suggested_category_id);
        $this->assertSame('client', $expense->suggestion_source);

        // Ricalcolare i suggerimenti non cancella quello che ha detto il cliente.
        $this->actingAs($this->admin)->post(route('grant-applications.expenses.suggestions', $this->application));
        $this->assertSame('client', $expense->refresh()->suggestion_source);

        $this->actingAs($this->person)->get(route('client-area.applications.show', $this->application->id))
            ->assertInertia(fn ($page) => $page
                ->where('chapters.0.name', 'Macchinari')
                ->where('expenses.0.chapter_name', 'Macchinari')
                ->where('expenses.0.chapter_confirmed', false));
    }

    public function test_non_lo_so_va_bene_e_il_capitolo_di_un_altro_bando_no(): void
    {
        $this->upload(['files' => [$this->xml()], 'grant_expense_category_id' => ''])->assertSessionHas('success');

        $foreign = GrantProgram::factory()->create()->expenseCategories()->create(['code' => 'X', 'name' => 'Altro', 'sort_order' => 0, 'is_active' => true]);
        $this->upload(['files' => [$this->xml(200)], 'grant_expense_category_id' => $foreign->id])->assertSessionHasErrors('grant_expense_category_id');
        $this->assertSame(1, Expense::query()->count());
    }

    public function test_il_limite_superato_avvisa_prima_di_inviare_e_non_e_un_rifiuto(): void
    {
        $data = ['files' => [$this->xml(1500)], 'grant_expense_category_id' => $this->chapter->id];

        $this->upload($data)->assertSessionHas('spending_notices');
        $this->assertStringContainsString('Macchinari', implode(' ', session('spending_notices')));
        $this->assertSame(0, Expense::query()->count());

        $this->upload($data + ['accept_notices' => true])->assertSessionHas('success');
        $this->assertSame('caricata', Expense::query()->firstOrFail()->status->value);
    }

    public function test_di_un_pdf_vale_l_importo_scritto_dal_cliente(): void
    {
        $pdf = fn (): UploadedFile => UploadedFile::fake()->createWithContent('fattura.pdf', Pdf::loadHTML('<p>Fattura</p>')->output());

        $this->upload(['files' => [$pdf()], 'grant_expense_category_id' => $this->chapter->id, 'amount' => '1.500,00'])->assertSessionHas('spending_notices');
        $this->upload(['files' => [$pdf()], 'grant_expense_category_id' => $this->chapter->id, 'amount' => '500,00'])->assertSessionMissing('spending_notices');
        $this->assertSame($this->chapter->id, Expense::query()->firstOrFail()->suggested_category_id);
    }

    // --- La domanda ---

    public function test_la_domanda_porta_con_se_pratica_spesa_capitolo_e_allegato(): void
    {
        $opinion = $this->ask(message: 'È un modello esposto in fiera.');
        $thread = $opinion->thread;
        $body = $thread->messages()->value('body');

        foreach (['PRA-77', 'FT-2026-12', 'Officine Esempio', 'Macchinari', 'fattura.xml', 'esposto in fiera'] as $piece) {
            $this->assertStringContainsString($piece, $body);
        }

        $this->assertSame($this->client->id, $thread->client_id);
        $this->assertSame(1, Alert::query()->where('type', 'client_request')->count());

        // Chiederlo di nuovo riporta alla stessa conversazione.
        $this->ask($opinion->expense);
        $this->assertSame(1, MessageThread::query()->count());

        $this->actingAs($this->admin)->get(route('threads.show', $thread))->assertInertia(fn ($page) => $page
            ->where('opinion.application_code', 'PRA-77')
            ->where('opinion.expense.chapter', $this->chapter->label())
            ->where('opinion.expense.has_file', true));
    }

    public function test_non_si_chiede_sulla_spesa_di_un_altra_azienda(): void
    {
        $expense = $this->expense();
        $other = Client::query()->create(['tenant_id' => 'default', 'company_name' => 'Altra', 'company_size' => 'micro']);
        $stranger = User::factory()->clientUser($other->id)->create(['must_change_password' => false]);

        $this->actingAs($stranger)->post(route('client-area.applications.expenses.opinion', [$this->application->id, $expense->id]))->assertNotFound();
        $this->assertSame(0, ExpenseOpinion::query()->count());
    }

    public function test_la_bozza_cita_regole_e_pdf_e_il_cliente_non_la_vede(): void
    {
        $document = $this->officialPdf('Sono ammissibili le spese per tornio e altri macchinari nuovi di fabbrica acquistati dopo la domanda.');
        $opinion = $this->ask()->refresh();

        $sources = collect($opinion->sources);
        $this->assertTrue($sources->contains(fn (array $s): bool => str_contains($s['text'], 'beni usati')));
        $fromPdf = $sources->firstWhere('document_id', $document->id);
        $this->assertSame(1, $fromPdf['page']);
        $this->assertStringContainsString('nuovi di fabbrica', $fromPdf['text']);
        $this->assertStringContainsString(ExpenseOpinionService::TO_COMPLETE, $opinion->draft);
        Http::assertNothingSent();

        $page = $this->actingAs($this->person)->get(route('client-area.threads.show', $opinion->message_thread_id))->assertOk()
            ->assertInertia(fn ($page) => $page->missing('opinion'))->getContent();
        $this->assertStringNotContainsString('DA COMPLETARE', $page);
        $this->assertStringNotContainsString('beni usati', $page);
    }

    public function test_la_risposta_parte_solo_se_completa_e_confermata(): void
    {
        $opinion = $this->ask()->refresh();
        $thread = $opinion->thread;

        $this->assertSame(1, $thread->messages()->count(), 'la bozza da sola non parte');
        $this->reply($opinion, ['body' => $opinion->draft, 'confirmed' => true])->assertSessionHasErrors('body');
        $this->reply($opinion, ['body' => 'Sì, è ammissibile.'])->assertSessionHasErrors('confirmed');
        $this->assertSame(1, $thread->messages()->count());

        $this->reply($opinion, ['body' => 'Sì, è ammissibile.', 'confirmed' => true, 'notice' => 'platform'])->assertSessionHas('success');
        $this->assertSame(2, $thread->messages()->count());
        $this->assertSame($this->admin->id, $opinion->refresh()->answered_by);
        $this->assertNotNull(ClientNotification::query()->latest('id')->firstOrFail()->digested_at, 'solo piattaforma: fuori dal riepilogo');

        $this->reply($opinion, ['body' => 'Aggiungo una cosa.'])->assertSessionHas('success');
        $this->assertNull(ClientNotification::query()->latest('id')->firstOrFail()->digested_at);
    }

    public function test_la_bozza_con_l_ai_serve_il_consenso_e_una_fonte_vera(): void
    {
        $opinion = $this->ask()->refresh();
        $before = $opinion->draft;
        $draft = fn (): TestResponse => $this->actingAs($this->admin)->post(route('threads.opinion.draft', $opinion->message_thread_id), ['with' => 'ai']);
        $answer = fn (array $json) => Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode($json)]]]]]]);

        $draft()->assertSessionHas('error');
        Http::assertNothingSent();

        $this->client->update(['ai_processing_consent' => true]);
        Http::fake(['*generativelanguage*' => Http::sequence()
            ->pushResponse($answer(['risposta' => 'Certo che sì.', 'fonti' => [99]]))
            ->pushResponse($answer(['risposta' => 'Sì, se il tornio è nuovo.', 'fonti' => [1]]))]);

        $draft()->assertSessionHas('error');
        $this->assertSame($before, $opinion->refresh()->draft);

        $draft()->assertSessionHas('success');
        $this->assertSame('Sì, se il tornio è nuovo.', $opinion->refresh()->draft);
        $this->assertSame(1, $opinion->thread->messages()->count(), 'neanche questa parte da sola');
    }

    public function test_la_nota_per_il_bando_non_porta_dati_del_cliente(): void
    {
        $opinion = $this->ask()->refresh();
        $this->reply($opinion, ['body' => 'Buongiorno, per Azienda Riconoscibile il tornio è ammissibile se nuovo.', 'confirmed' => true]);

        $this->actingAs($this->admin)->get(route('threads.show', $opinion->message_thread_id))
            ->assertInertia(fn ($page) => $page->where('opinion.note.text', fn (string $text): bool => ! str_contains($text, 'Azienda Riconoscibile')));

        $editor = User::factory()->editor()->create(['must_change_password' => false]);
        $editor->assignedClients()->attach($this->client);
        $propose = fn (User $user, string $note): TestResponse => $this->actingAs($user)->post(route('threads.opinion.note', $opinion->message_thread_id), ['note' => $note]);

        $propose($editor, 'Per Azienda Riconoscibile il tornio va bene.')->assertSessionHasErrors('note');
        $propose($editor, 'Il fornitore con partita IVA 98765432109 va bene.')->assertSessionHasErrors('note');
        $this->assertNull($this->program->refresh()->notes);

        // L'operatore propone, l'amministratore aggiunge.
        $propose($editor, 'I torni sono ammissibili solo se nuovi.')->assertSessionHas('success');
        $this->assertNull($this->program->refresh()->notes);
        $this->actingAs($editor)->post(route('grant-programs.notes.add', [$this->program, $opinion]))->assertForbidden();

        $this->actingAs($this->admin)->get(route('grant-programs.show', $this->program))->assertInertia(fn ($page) => $page->has('proposedNotes', 1));
        $this->post(route('grant-programs.notes.add', [$this->program, $opinion]))->assertSessionHas('success');
        $this->assertStringContainsString('solo se nuovi', $this->program->refresh()->notes);
        $this->post(route('grant-programs.notes.add', [$this->program, $opinion]))->assertNotFound();
    }

    public function test_un_operatore_di_altre_aziende_non_vede_il_parere(): void
    {
        $opinion = $this->ask();
        $outsider = User::factory()->editor()->create(['must_change_password' => false]);

        $this->actingAs($outsider)->post(route('threads.opinion.draft', $opinion->message_thread_id), ['with' => 'regole'])->assertNotFound();
        $this->post(route('threads.opinion.note', $opinion->message_thread_id), ['note' => 'Una nota abbastanza lunga.'])->assertNotFound();
    }
}
