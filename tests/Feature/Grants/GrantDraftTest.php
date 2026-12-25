<?php

namespace Tests\Feature\Grants;

use App\Jobs\WriteGrantDraft;
use App\Models\AiInteraction;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\ClientPerson;
use App\Models\DocumentType;
use App\Models\GrantApplication;
use App\Models\GrantDraft;
use App\Models\GrantProgram;
use App\Models\GrantProgramDocument;
use App\Models\Project;
use App\Models\Tenant;
use App\Models\User;
use App\Support\DocxText;
use App\Support\DocxWriter;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Le bozze dei documenti di progetto, con PDF veri e risposte dell'AI simulate.
 */
class GrantDraftTest extends TestCase
{
    use RefreshDatabase;

    private const PASSAGE = 'Le consulenze sono ammesse entro il 4% dell\'investimento';

    private static ?string $pdf = null;

    /** @var array<string, mixed> */
    private array $answer;

    /** @var list<string> */
    private array $sent = [];

    private User $admin;

    private GrantProgram $program;

    private Client $client;

    private GrantApplication $application;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['services.gemini.api_key' => 'chiave-di-prova', 'fianca.ai.provider' => 'gemini_api']);
        Storage::fake('local');

        $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
        $this->program = GrantProgram::factory()->create(['name' => 'Bando di prova']);
        $this->client = Client::query()->create(['tenant_id' => 'default', 'company_name' => 'Azienda di prova', 'company_size' => 'micro', 'notes' => 'NOTA SEGRETA']);
        $this->client->grantAiConsent($this->admin);
        $this->application = GrantApplication::query()->create([
            'tenant_id' => 'default', 'client_id' => $this->client->id, 'grant_program_id' => $this->program->id, 'code' => 'PRA-9',
            'planned_investment_amount' => 120000, 'internal_notes' => 'APPUNTO INTERNO',
        ]);

        Storage::disk('local')->put('avviso.pdf', $this->pdf());
        $this->program->officialDocuments()->create([
            'tenant_id' => 'default', 'kind' => GrantProgramDocument::AVVISO, 'title' => 'Avviso', 'sha256' => hash('sha256', 'a'), 'version' => 1,
            'is_current' => true, 'acquired_at' => now(), 'disk' => 'local', 'path' => 'avviso.pdf', 'original_filename' => 'avviso.pdf',
            'mime_type' => 'application/pdf', 'size' => 1000, 'text_status' => GrantProgramDocument::TEXT_READABLE, 'pages' => 1,
        ]);

        $this->answer = ['testo' => 'Si investono 120.000 €, con consulenze entro il 4%. Il contributo è di 99.000 €.',
            'fonti' => [['documento' => 'D1', 'pagina' => 1, 'passaggio' => self::PASSAGE]]];

        Http::preventStrayRequests();
        Http::fake(function (ClientRequest $request) {
            $this->sent[] = $request->body();

            return Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode($this->answer)]]]]]]);
        });
    }

    private function pdf(): string
    {
        return self::$pdf ??= Pdf::loadHTML('<p>Avviso pubblico di prova per gli investimenti delle imprese del territorio.</p><p>Articolo 7. '.self::PASSAGE.', se documentate.</p>')->output();
    }

    /** @param  array<string, mixed>  $data */
    private function crea(array $data = []): GrantDraft
    {
        $this->actingAs($this->admin)->post(route('grant-programs.drafts.store', $this->program), $data + [
            'kind' => 'lettera', 'title' => 'Lettera di prova', 'application_id' => $this->application->id,
        ])->assertSessionHasNoErrors()->assertRedirect();

        return GrantDraft::query()->latest('id')->firstOrFail();
    }

    /** @param  list<string>|null  $sections */
    private function scrivi(GrantDraft $draft, ?array $sections): GrantDraft
    {
        $this->actingAs($this->admin)->post(route('grant-programs.drafts.write', [$this->program, $draft]), ['revision' => $draft->revision, 'sections' => $sections]);

        return $draft->refresh();
    }

    private function rotta(string $name, GrantDraft $draft, mixed ...$more): string
    {
        return route("grant-programs.drafts.{$name}", [$this->program, $draft, ...$more]);
    }

    public function test_la_sezione_usa_i_dati_di_growth_e_segna_le_cifre_senza_fonte(): void
    {
        $draft = $this->crea();
        $id = $draft->sections[1]['id'];

        $this->scrivi($draft, [$id]);

        $this->assertNull($draft->ai_error);
        $this->assertNull($draft->ai_task);
        $this->assertSame('', $draft->sections[0]['body']);
        $this->assertSame('Si investono 120.000 €, con consulenze entro il 4%. Il contributo è di [DA VERIFICARE: 99.000 €].', $draft->sections[1]['body']);
        $this->assertTrue($draft->sections[1]['citations'][0]['verified']);
        $this->assertSame(1, $draft->openPoints());
        $this->assertSame($this->client->id, AiInteraction::query()->sole()->client_id);
        $this->assertStringNotContainsString('APPUNTO INTERNO', $this->sent[0]);
        $this->assertStringNotContainsString('NOTA SEGRETA', $this->sent[0]);
    }

    public function test_senza_il_consenso_dell_azienda_l_ai_non_parte_ma_si_scrive_a_mano(): void
    {
        $this->client->revokeAiConsent($this->admin);
        $draft = $this->crea();
        $id = $draft->sections[0]['id'];

        $this->scrivi($draft, [$id]);
        $this->assertNull($draft->ai_task);
        Http::assertNothingSent();

        $this->actingAs($this->admin)->put($this->rotta('section', $draft, $id), ['revision' => $draft->revision, 'body' => 'Scritta a mano'])->assertSessionHas('success');
        $this->assertSame('Scritta a mano', $draft->refresh()->sections[0]['body']);
        $this->actingAs($this->admin)->get($this->rotta('show', $draft))->assertInertia(fn ($page) => $page->component('Grants/Programs/Drafts/Show')
            ->where('blocked', fn (string $reason): bool => str_contains($reason, 'non ha autorizzato')));
    }

    public function test_il_consenso_tolto_mentre_e_in_coda_vale_lo_stesso(): void
    {
        Queue::fake([WriteGrantDraft::class]);
        $draft = $this->crea();
        $this->scrivi($draft, [$draft->sections[0]['id']]);
        $this->client->revokeAiConsent($this->admin);

        Queue::assertPushed(WriteGrantDraft::class, function (WriteGrantDraft $job): bool {
            app()->call([$job, 'handle']);

            return true;
        });

        Http::assertNothingSent();
        $this->assertNotNull($draft->refresh()->ai_error);
        $this->assertNull($draft->ai_task);
    }

    public function test_i_documenti_riservati_o_di_altri_non_si_possono_scegliere(): void
    {
        $draft = $this->crea();
        $altra = Client::query()->create(['tenant_id' => 'default', 'company_name' => 'Altra', 'company_size' => 'micro']);
        $buono = $this->documento('visura_camerale', $this->client, 'Visura di prova');

        foreach ([$this->documento('centrale_rischi', $this->client, 'CR'), $this->documento('visura_camerale', $altra, 'Di altri')] as $vietato) {
            $this->actingAs($this->admin)->put($this->rotta('update', $draft), ['title' => 'T', 'document_ids' => [$vietato->id]])->assertNotFound();
        }

        $this->actingAs($this->admin)->get($this->rotta('show', $draft))->assertInertia(fn ($page) => $page->has('companyDocuments', 1)->where('companyDocuments.0.id', $buono->id));
    }

    public function test_un_documento_diventato_riservato_dopo_la_scelta_non_parte(): void
    {
        $draft = $this->crea();
        $document = $this->documento('visura_camerale', $this->client, 'Visura di prova');
        $this->actingAs($this->admin)->put($this->rotta('update', $draft), ['title' => 'T', 'document_ids' => [$document->id]])->assertSessionHas('success');

        $this->scrivi($draft->refresh(), [$draft->sections[0]['id']]);
        $this->assertStringContainsString('PAROLA-DEL-DOCUMENTO', $this->sent[0]);

        $document->forceFill(['document_type_id' => $this->tipo('centrale_rischi')->id])->save();
        $this->scrivi($draft, [$draft->sections[1]['id']]);
        $this->assertStringNotContainsString('PAROLA-DEL-DOCUMENTO', $this->sent[1]);
    }

    public function test_i_nomi_delle_persone_non_escono_e_tornano_nel_testo(): void
    {
        ClientPerson::query()->create(['tenant_id' => 'default', 'client_id' => $this->client->id, 'full_name' => 'Persona Diprova']);
        $draft = $this->crea(['instructions' => 'Firma Persona Diprova, codice RSSMRA80A01H501U.']);

        $this->scrivi($draft, [$draft->sections[0]['id']]);

        $this->assertStringNotContainsString('Persona Diprova', $this->sent[0]);
        $this->assertStringNotContainsString('RSSMRA80A01H501U', $this->sent[0]);
    }

    public function test_ogni_modifica_conserva_la_versione_di_prima(): void
    {
        $draft = $this->crea();
        $id = $draft->sections[0]['id'];

        foreach (['Primo testo', 'Secondo testo'] as $body) {
            $this->actingAs($this->admin)->put($this->rotta('section', $draft, $id), ['revision' => $draft->refresh()->revision, 'body' => $body])->assertSessionHas('success');
        }

        $version = $draft->versions()->sole();
        $this->assertSame('Primo testo', $version->sections[0]['body']);

        $this->actingAs($this->admin)->post($this->rotta('restore', $draft, $version), ['revision' => $draft->refresh()->revision])->assertSessionHas('success');
        $this->assertSame('Primo testo', $draft->refresh()->sections[0]['body']);
        $this->assertSame('Secondo testo', $draft->versions()->first()->sections[0]['body']);
    }

    public function test_due_persone_insieme_non_si_sovrascrivono(): void
    {
        $draft = $this->crea();
        $id = $draft->sections[0]['id'];
        $revision = $draft->revision;

        $this->actingAs($this->admin)->put($this->rotta('section', $draft, $id), ['revision' => $revision, 'body' => 'Il mio testo']);
        $this->actingAs($this->admin)->put($this->rotta('section', $draft, $id), ['revision' => $revision, 'body' => 'Un altro'])->assertSessionHas('error');

        $this->assertSame('Il mio testo', $draft->refresh()->sections[0]['body']);
    }

    public function test_mentre_scrive_e_bloccata_e_un_lavoro_vecchio_non_vale_piu(): void
    {
        Queue::fake([WriteGrantDraft::class]);
        $draft = $this->crea();
        $id = $draft->sections[0]['id'];
        $this->scrivi($draft, [$id]);
        $this->assertTrue($draft->isWorking());

        $url = $this->rotta('section', $draft, $id);
        $this->actingAs($this->admin)->put($url, ['revision' => $draft->revision, 'body' => 'Mio'])->assertSessionHas('error');

        // Rimasto in coda troppo: la persona scrive, e il lavoro che arriva dopo non tocca niente.
        $this->travel(GrantDraft::STALE_MINUTES + 1)->minutes();
        $this->actingAs($this->admin)->put($url, ['revision' => $draft->revision, 'body' => 'Mio'])->assertSessionHas('success');

        app()->call([Queue::pushed(WriteGrantDraft::class)->first(), 'handle']);
        $this->assertSame('Mio', $draft->refresh()->sections[0]['body']);
        Http::assertNothingSent();
    }

    public function test_l_indice_si_propone_solo_prima_di_scrivere(): void
    {
        $draft = $this->crea();
        $this->answer = ['sezioni' => [['titolo' => 'Premessa', 'guida' => 'Articolo 7'], ['titolo' => ''], ['titolo' => 'Costi']]];

        $this->scrivi($draft, null);
        $this->assertSame(['Premessa', 'Costi'], array_column($draft->sections, 'heading'));

        $this->actingAs($this->admin)->put($this->rotta('section', $draft, $draft->sections[0]['id']), ['revision' => $draft->revision, 'body' => 'Testo']);
        $this->scrivi($draft->refresh(), null);
        $this->assertCount(1, $this->sent);
    }

    public function test_cambiare_l_indice_tiene_il_testo_delle_sezioni(): void
    {
        $draft = $this->crea();
        [$a, $b] = $draft->sections;
        $this->actingAs($this->admin)->put($this->rotta('section', $draft, $b['id']), ['revision' => 1, 'body' => 'Resto']);

        $this->actingAs($this->admin)->put($this->rotta('outline', $draft), ['revision' => $draft->refresh()->revision, 'sections' => [
            ['id' => $b['id'], 'heading' => 'Rinominata'], ['id' => null, 'heading' => 'Nuova', 'guide' => 'G'],
        ]])->assertSessionHas('success');

        $this->assertSame([['Rinominata', 'Resto'], ['Nuova', '']], array_map(fn (array $row): array => [$row['heading'], $row['body']], $draft->refresh()->sections));
        $this->assertNotContains($a['id'], array_column($draft->sections, 'id'));
    }

    public function test_un_errore_a_meta_tiene_le_sezioni_gia_scritte(): void
    {
        $draft = $this->crea();
        $calls = 0;
        Http::swap(new Factory);
        Http::fake(function () use (&$calls) {
            $text = json_encode(++$calls === 1 ? $this->answer : ['altro' => 1]);

            return Http::response(['candidates' => [['content' => ['parts' => [['text' => $text]]]]]]);
        });

        $this->scrivi($draft, array_column($draft->sections, 'id'));

        $this->assertNotSame('', $draft->sections[0]['body']);
        $this->assertSame('', $draft->sections[1]['body']);
        $this->assertStringContainsString('riprova', (string) $draft->ai_error);
        $this->assertFalse($draft->isWorking());
    }

    public function test_la_vede_solo_chi_vede_l_azienda(): void
    {
        $draft = $this->crea();
        $generale = $this->crea(['application_id' => null]);
        $editor = User::factory()->editor()->create(['must_change_password' => false]);
        $cliente = User::factory()->clientUser($this->client->id)->create(['must_change_password' => false]);
        $viewer = User::factory()->viewer()->create(['must_change_password' => false]);
        $this->client->assignedUsers()->attach($viewer->id);

        $this->actingAs($editor)->get($this->rotta('show', $draft))->assertForbidden();
        $this->actingAs($editor)->get($this->rotta('word', $draft))->assertForbidden();
        $this->actingAs($editor)->put($this->rotta('update', $draft), ['title' => 'X'])->assertForbidden();
        $this->actingAs($editor)->get(route('grant-programs.drafts', $this->program))->assertInertia(fn ($page) => $page
            ->has('drafts', 1)->where('drafts.0.id', $generale->id)->has('applications', 0));
        $this->actingAs($editor)->post(route('grant-programs.drafts.store', $this->program), ['kind' => 'lettera', 'title' => 'X', 'application_id' => $this->application->id])->assertNotFound();

        $this->actingAs($viewer)->get($this->rotta('show', $draft))->assertOk()->assertInertia(fn ($page) => $page->where('can.write', false)->has('companyDocuments', 0));
        $this->actingAs($viewer)->delete($this->rotta('destroy', $draft))->assertForbidden();
        $this->actingAs($cliente)->get($this->rotta('show', $draft))->assertForbidden();

        // Sotto un altro bando, o in un altro studio, non esiste.
        $this->actingAs($this->admin)->get(route('grant-programs.drafts.show', [GrantProgram::factory()->create(), $draft]))->assertNotFound();
        Tenant::query()->firstOrCreate(['id' => 'altro'], ['name' => 'Altro studio']);
        GrantDraft::query()->whereKey($draft->id)->toBase()->update(['tenant_id' => 'altro']);
        $this->actingAs($this->admin)->get($this->rotta('show', $draft))->assertNotFound();
    }

    public function test_da_un_progetto_senza_bando_vale_quello_della_pratica(): void
    {
        $project = Project::query()->create(['tenant_id' => 'default', 'client_id' => $this->client->id, 'name' => 'Commessa di prova', 'status' => 'active', 'created_by' => $this->admin->id]);
        $this->actingAs($this->admin)->get(route('projects.show', $project))->assertInertia(fn ($page) => $page->where('draftsProgramId', null));

        // Una commessa che non c'entra col bando non si può collegare.
        $this->actingAs($this->admin)->post(route('grant-programs.drafts.store', $this->program), ['kind' => 'piano', 'title' => 'X', 'project_id' => $project->id])->assertNotFound();

        $this->application->update(['project_id' => $project->id]);
        $this->actingAs($this->admin)->get(route('projects.show', $project))->assertInertia(fn ($page) => $page->where('draftsProgramId', $this->program->id));

        $draft = $this->crea(['application_id' => null, 'project_id' => $project->id]);
        $this->assertSame([$this->client->id, $project->id], [$draft->client_id, $draft->project_id]);
        $this->scrivi($draft, [$draft->sections[0]['id']]);
        $this->assertStringContainsString('Commessa di prova', $this->sent[0]);
    }

    public function test_il_word_si_apre_ed_e_segnato_come_bozza(): void
    {
        $draft = $this->crea();
        $this->actingAs($this->admin)->put($this->rotta('section', $draft, $draft->sections[1]['id']), ['revision' => 1, 'body' => "Testo & <b>\n- Punto\n[DA COMPLETARE: data]"]);

        $response = $this->actingAs($this->admin)->get($this->rotta('word', $draft))->assertOk();

        $this->assertStringContainsString('BOZZA-lettera-di-prova.docx', (string) $response->headers->get('content-disposition'));
        $text = DocxText::from((string) $response->getContent());
        $this->assertStringContainsString('sezione ancora da scrivere', $text);
        $this->assertStringContainsString("Testo & <b>\nPunto\n[DA COMPLETARE: data]", $text);

        $file = (string) tempnam(sys_get_temp_dir(), 'prova');
        file_put_contents($file, DocxWriter::make('T', [['heading' => 'H', 'body' => "| a | b |\n|---|---|\n| 1 |\n\x07fine"]], 'BOZZA'));
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($file));

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $this->assertNotFalse(simplexml_load_string((string) $zip->getFromIndex($i)), (string) $zip->getNameIndex($i));
        }

        $this->assertStringContainsString('BOZZA', (string) $zip->getFromName('word/header1.xml'));
        $this->assertSame(2, substr_count((string) $zip->getFromName('word/document.xml'), '<w:tr>'));
        $zip->close();
        unlink($file);
    }

    public function test_si_elimina_con_le_sue_versioni(): void
    {
        $draft = $this->crea();
        $this->actingAs($this->admin)->delete($this->rotta('destroy', $draft))->assertRedirect(route('grant-programs.drafts', $this->program));
        $this->assertSame(0, GrantDraft::query()->count());
    }

    private function tipo(string $code): DocumentType
    {
        return DocumentType::query()->firstOrCreate(['code' => $code], ['tenant_id' => 'default', 'name' => $code]);
    }

    private function documento(string $type, Client $client, string $title): ClientDocument
    {
        $content = Pdf::loadHTML('<p>Documento di prova con PAROLA-DEL-DOCUMENTO e una descrizione dell\'attività svolta.</p>')->output();
        Storage::disk('local')->put("archivio/{$title}.pdf", $content);

        return ClientDocument::query()->create([
            'tenant_id' => 'default', 'client_id' => $client->id, 'document_type_id' => $this->tipo($type)->id, 'title' => $title, 'version' => 1, 'is_current' => true,
            'disk' => 'local', 'path' => "archivio/{$title}.pdf", 'original_filename' => "{$title}.pdf", 'mime_type' => 'application/pdf', 'size_bytes' => 1000,
            'file_hash' => hash('sha256', $title), 'source' => 'staff_upload', 'verification_status' => 'pending',
        ]);
    }
}
