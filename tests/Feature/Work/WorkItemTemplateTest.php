<?php

namespace Tests\Feature\Work;

use App\Models\Client;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\User;
use App\Models\WorkItem;
use App\Models\WorkItemTemplate;
use App\Services\Work\WorkItemService;
use App\Services\Work\WorkItemTemplateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * I modelli di attività: scriverli dall'interfaccia, e non rompere il lavoro
 * in corso facendolo.
 *
 * Cosa serve per un bando lo sa chi lo lavora, non chi scrive il programma:
 * per questo i modelli sono un dato e non un elenco nel codice. Le due regole
 * che il servizio difende:
 *
 * - **un modello già usato non si cancella, si disattiva.** Cancellandolo,
 *   `work_items.work_item_template_id` va a `null` e le scadenze derivate
 *   smettono di seguire la data di riferimento **senza che niente lo segnali**;
 * - **correggere un modello non sposta le attività già generate.** Sono lavoro
 *   di qualcuno, con una scadenza su cui si è organizzato.
 */
class WorkItemTemplateTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $supervisore;

    private User $operatore;

    private GrantProgram $program;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->admin = User::factory()->admin()->create();
        $this->supervisore = User::factory()->supervisor()->create();
        $this->operatore = User::factory()->editor()->create();

        $this->program = GrantProgram::query()->create([
            'name' => 'Bando di prova',
            'window_closes_at' => Carbon::today()->addDays(40),
        ]);
    }

    private function generico(array $attributi = []): WorkItemTemplate
    {
        return WorkItemTemplate::query()->create(array_merge([
            'tenant_id' => 'default',
            'grant_program_id' => null,
            'title' => 'Raccolta documenti',
            'weight' => 3,
            'days_before_reference' => 20,
            'is_active' => true,
        ], $attributi));
    }

    // ------------------------------------------------------------------
    // Chi scrive
    // ------------------------------------------------------------------

    public function test_l_operatore_non_scrive_i_modelli(): void
    {
        $this->actingAs($this->operatore)
            ->post(route('work-item-templates.store'), [
                'title' => 'Non deve entrare',
                'weight' => 3,
                'days_before_reference' => 10,
            ])
            ->assertForbidden();

        $this->assertSame(0, WorkItemTemplate::query()->count());
    }

    public function test_l_operatore_non_apre_la_pagina_dei_modelli(): void
    {
        $this->actingAs($this->operatore)
            ->get(route('work-item-templates.index'))
            ->assertForbidden();

        $this->actingAs($this->supervisore)
            ->get(route('work-item-templates.index'))
            ->assertOk();
    }

    public function test_il_supervisore_aggiunge_un_modello_generico(): void
    {
        $this->actingAs($this->supervisore)
            ->post(route('work-item-templates.store'), [
                'title' => 'Verifica de minimis',
                'description' => 'Capienza del massimale.',
                'category' => 'istruttoria',
                'weight' => 4,
                'days_before_reference' => 25,
            ])
            ->assertRedirect();

        $modello = WorkItemTemplate::query()->firstOrFail();

        $this->assertNull($modello->grant_program_id);
        $this->assertSame(4, $modello->weight);
        $this->assertTrue($modello->isGeneric());
    }

    public function test_il_modello_di_un_bando_nasce_legato_al_bando(): void
    {
        $this->actingAs($this->supervisore)
            ->post(route('grant-programs.work-item-templates.store', $this->program), [
                'title' => 'Allegato tecnico del bando',
                'weight' => 8,
                'days_before_reference' => 15,
            ])
            ->assertRedirect();

        $modello = WorkItemTemplate::query()->firstOrFail();

        $this->assertSame($this->program->id, $modello->grant_program_id);
    }

    // ------------------------------------------------------------------
    // Validazione
    // ------------------------------------------------------------------

    public function test_un_peso_zero_viene_rifiutato(): void
    {
        /*
         * Peso zero vorrebbe dire «non pesa», e un'attività che non pesa non
         * sposta l'avanzamento nemmeno quando si chiude: la pratica
         * resterebbe ferma mentre qualcuno lavora.
         */
        $this->actingAs($this->supervisore)
            ->post(route('work-item-templates.store'), [
                'title' => 'Attività senza peso',
                'weight' => 0,
                'days_before_reference' => 10,
            ])
            ->assertSessionHasErrors('weight');

        $this->assertSame(0, WorkItemTemplate::query()->count());
    }

    public function test_i_giorni_non_possono_essere_negativi(): void
    {
        // Giorni negativi vorrebbero dire «dopo la scadenza», che per
        // un'istruttoria non è una scadenza.
        $this->actingAs($this->supervisore)
            ->post(route('work-item-templates.store'), [
                'title' => 'Dopo il protocollo',
                'weight' => 2,
                'days_before_reference' => -5,
            ])
            ->assertSessionHasErrors('days_before_reference');
    }

    // ------------------------------------------------------------------
    // Correggere senza rompere
    // ------------------------------------------------------------------

    public function test_correggere_un_modello_non_sposta_le_attivita_esistenti(): void
    {
        $modello = $this->generico(['days_before_reference' => 20, 'weight' => 3]);

        $pratica = $this->praticaConAttivita();
        $attivita = WorkItem::query()->firstOrFail();

        $scadenzaIniziale = $attivita->due_at?->toDateString();
        $pesoIniziale = $attivita->weight;

        $this->actingAs($this->supervisore)
            ->patch(route('work-item-templates.update', $modello), [
                'title' => $modello->title,
                'weight' => 9,
                'days_before_reference' => 2,
            ])
            ->assertRedirect();

        $attivita->refresh();

        /*
         * L'attività resta dov'è: è lavoro di qualcuno, con una scadenza su
         * cui si è organizzato. Il peso e i giorni nuovi valgono dalla
         * prossima pratica.
         */
        $this->assertSame($scadenzaIniziale, $attivita->due_at?->toDateString());
        $this->assertSame($pesoIniziale, $attivita->weight);

        // E si dice che non è cambiato.
        $this->assertSame(9, $modello->refresh()->weight);
        unset($pratica);
    }

    public function test_un_modello_usato_si_disattiva_e_non_si_cancella(): void
    {
        $modello = $this->generico();
        $this->praticaConAttivita();

        $this->actingAs($this->supervisore)
            ->delete(route('work-item-templates.destroy', $modello))
            ->assertRedirect();

        /*
         * Il legame resta: senza, `recalculateDueDates()` non saprebbe più di
         * quanti giorni anticipare l'attività, e le scadenze smetterebbero di
         * seguire la data di riferimento in silenzio.
         */
        $this->assertDatabaseHas('work_item_templates', [
            'id' => $modello->id,
            'is_active' => false,
        ]);

        $this->assertSame(
            $modello->id,
            WorkItem::query()->firstOrFail()->work_item_template_id
        );
    }

    public function test_un_modello_mai_usato_si_cancella(): void
    {
        $modello = $this->generico();

        $this->actingAs($this->supervisore)
            ->delete(route('work-item-templates.destroy', $modello))
            ->assertRedirect();

        $this->assertDatabaseMissing('work_item_templates', ['id' => $modello->id]);
    }

    public function test_un_modello_disattivato_non_genera_piu_niente(): void
    {
        $this->generico(['title' => 'Vecchio processo', 'is_active' => false]);
        $vivo = $this->generico(['title' => 'Processo attuale']);

        $pratica = $this->pratica();

        $create = app(WorkItemService::class)->generate($pratica, $this->admin);

        $this->assertCount(1, $create);
        $this->assertSame($vivo->id, $create->first()->work_item_template_id);
    }

    // ------------------------------------------------------------------
    // Quale elenco vale
    // ------------------------------------------------------------------

    public function test_il_bando_con_attivita_proprie_sostituisce_i_generici(): void
    {
        $this->generico(['title' => 'Generica', 'weight' => 5]);

        WorkItemTemplate::query()->create([
            'tenant_id' => 'default',
            'grant_program_id' => $this->program->id,
            'title' => 'Propria del bando',
            'weight' => 7,
            'days_before_reference' => 10,
            'is_active' => true,
        ]);

        $quadro = app(WorkItemTemplateService::class)->overviewFor($this->program);

        $this->assertSame('own', $quadro['in_use']);
        $this->assertSame(7, $quadro['total_weight']);

        /*
         * La pagina lo dice a parole: due elenchi vicini senza questa riga si
         * finirebbe per duplicare i generici su ogni bando «per sicurezza».
         */
        $this->assertStringContainsString('sostituiti', $quadro['notice']);
    }

    public function test_senza_attivita_proprie_valgono_i_generici(): void
    {
        $this->generico(['weight' => 5]);

        $quadro = app(WorkItemTemplateService::class)->overviewFor($this->program);

        $this->assertSame('generic', $quadro['in_use']);
        $this->assertSame(5, $quadro['total_weight']);
        $this->assertStringContainsString('generici', $quadro['notice']);
    }

    public function test_senza_nessun_modello_lo_dice(): void
    {
        $quadro = app(WorkItemTemplateService::class)->overviewFor($this->program);

        $this->assertSame('none', $quadro['in_use']);
        $this->assertStringContainsString('non parte', $quadro['notice']);
    }

    public function test_la_pagina_del_bando_porta_il_quadro_delle_attivita(): void
    {
        $this->generico();

        $this->actingAs($this->supervisore)
            ->get(route('grant-programs.show', $this->program))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('workTemplates.in_use', 'generic')
                ->where('can.manageWorkTemplates', true)
            );
    }

    public function test_un_editor_legge_il_bando_ma_non_gestisce_i_modelli(): void
    {
        $this->generico();

        $this->actingAs($this->operatore)
            ->get(route('grant-programs.show', $this->program))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('can.manageWorkTemplates', false));
    }

    public function test_il_conteggio_degli_usi_arriva_alla_pagina(): void
    {
        $modello = $this->generico();
        $this->praticaConAttivita();

        $quadro = app(WorkItemTemplateService::class)->overviewFor($this->program);

        $riga = collect($quadro['generic'])->firstWhere('id', $modello->id);

        // Va detto PRIMA di premere: decide se si cancella o si disattiva.
        $this->assertSame(1, $riga['uses']);
    }

    // ------------------------------------------------------------------
    // Aiuti
    // ------------------------------------------------------------------

    private function pratica(): GrantApplication
    {
        $client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Alfa S.r.l.',
            'company_size' => 'micro',
        ]);

        return GrantApplication::query()->create([
            'tenant_id' => 'default',
            'client_id' => $client->id,
            'grant_program_id' => $this->program->id,
            'code' => 'PRT-0001',
            'status' => 'in_preparazione',
        ]);
    }

    private function praticaConAttivita(): GrantApplication
    {
        $pratica = $this->pratica();

        app(WorkItemService::class)->generate($pratica, $this->admin);

        return $pratica;
    }
}
