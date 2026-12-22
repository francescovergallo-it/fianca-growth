<?php

namespace Tests\Feature\Work;

use App\Models\Client;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\User;
use App\Models\WorkItem;
use App\Models\WorkItemTemplate;
use App\Services\Work\WorkItemService;
use App\Services\Work\WorkloadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * L'istruttoria: attività con un peso, scadenze a ritroso, carico e controllo.
 *
 * I test che contano sono quelli su cose che senza presidio degradano in
 * silenzio:
 *
 * - le scadenze si calcolano **a ritroso** dalla data di riferimento, e una
 *   data forzata a mano **non si ricalcola**;
 * - rigenerare non duplica: un doppione di «controllo documenti» non si
 *   distingue dall'originale finché qualcuno non ne chiude uno a caso;
 * - **chi esegue non verifica**: fonderli significherebbe che il controllo lo
 *   fa chi ha fatto il lavoro, cioè non si fa.
 */
class WorkItemTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $operatore;

    private GrantApplication $application;

    private GrantProgram $program;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        // Le scadenze già passate non si assegnano: il giorno va fissato.
        $this->travelTo(Carbon::parse('2026-09-01 10:00'));

        $this->admin = User::factory()->admin()->create(['name' => 'Capo']);
        $this->operatore = User::factory()->editor()->create([
            'name' => 'Operatore',
            'weekly_capacity' => 20,
        ]);

        $client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Alfa S.r.l.',
            'company_size' => 'micro',
        ]);

        $this->program = GrantProgram::query()->create([
            'name' => 'Bando di prova',
            'window_closes_at' => Carbon::parse('2026-12-31'),
        ]);

        $this->application = GrantApplication::query()->create([
            'tenant_id' => 'default',
            'client_id' => $client->id,
            'grant_program_id' => $this->program->id,
            'code' => 'PRT-0001',
            'status' => 'in_preparazione',
        ]);

        $this->operatore->assignedClients()->attach($client->id);
    }

    private function template(array $attributes = []): WorkItemTemplate
    {
        return WorkItemTemplate::query()->create(array_merge([
            'tenant_id' => 'default',
            'grant_program_id' => null,
            'title' => 'Raccolta documenti',
            'category' => 'documentazione',
            'weight' => 5,
            'days_before_reference' => 30,
            'sort_order' => 1,
            'is_active' => true,
        ], $attributes));
    }

    // ------------------------------------------------------------------
    // Generazione e scadenze
    // ------------------------------------------------------------------

    public function test_le_scadenze_si_calcolano_a_ritroso(): void
    {
        $this->template(['days_before_reference' => 30]);
        $this->template(['title' => 'Protocollo', 'days_before_reference' => 0, 'sort_order' => 2]);

        app(WorkItemService::class)->generate($this->application, $this->admin);

        $items = WorkItem::query()->orderBy('sort_order')->get();

        /*
         * Si parte dalla chiusura dello sportello e si va indietro: nessuno
         * decide quando iniziare, si decide entro quando bisogna aver finito.
         */
        $this->assertSame('2026-12-01', $items[0]->due_at->toDateString());
        $this->assertSame('2026-12-31', $items[1]->due_at->toDateString());
    }

    public function test_dopo_la_presentazione_comanda_quella_data(): void
    {
        $this->application->update(['submitted_at' => Carbon::parse('2026-10-10')]);
        $this->template(['days_before_reference' => 10]);

        app(WorkItemService::class)->generate($this->application->refresh(), $this->admin);

        // La finestra dello sportello e' passata: continuare a datarci sopra
        // farebbe risultare tutto in ritardo.
        $this->assertSame('2026-09-30', WorkItem::query()->firstOrFail()->due_at->toDateString());
    }

    public function test_una_attivita_non_nasce_gia_in_ritardo(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10 10:00'));

        $this->template(['title' => 'Passata', 'days_before_reference' => 30]);
        $this->template(['title' => 'Oggi', 'days_before_reference' => 21, 'sort_order' => 2]);
        $this->template(['title' => 'Futura', 'days_before_reference' => 5, 'sort_order' => 3]);

        $service = app(WorkItemService::class);
        $service->generate($this->application, $this->admin);

        $items = WorkItem::query()->get()->keyBy('title');

        $this->assertNull($items['Passata']->due_at);
        $this->assertFalse($items['Passata']->isLate());
        $this->assertSame('2026-12-10', $items['Oggi']->due_at->toDateString());
        $this->assertSame('2026-12-26', $items['Futura']->due_at->toDateString());

        // Il ricalcolo non rimette la data passata...
        $this->assertSame(0, $service->recalculateDueDates($this->application->refresh()));
        $this->assertNull($items['Passata']->refresh()->due_at);

        // ...ma se lo sportello slitta e il giorno torna utile, la scrive.
        $this->program->update(['window_closes_at' => Carbon::parse('2027-01-31')]);
        $service->recalculateDueDates($this->application->refresh());
        $this->assertSame('2027-01-01', $items['Passata']->refresh()->due_at->toDateString());
    }

    public function test_la_scadenza_si_decide_a_mano(): void
    {
        $this->template(['days_before_reference' => 365]);
        app(WorkItemService::class)->generate($this->application, $this->admin);

        $item = WorkItem::query()->firstOrFail();
        $this->assertNull($item->due_at);

        $rotta = route('grant-applications.work-items.reschedule', [$this->application, $item]);

        $this->actingAs($this->admin)->post($rotta, ['due_at' => '2026-08-01'])->assertSessionHasErrors('due_at');
        $this->actingAs($this->admin)->post($rotta, ['due_at' => '20300-01-01'])->assertSessionHasErrors('due_at');
        $this->assertNull($item->refresh()->due_at);

        $this->actingAs($this->admin)->post($rotta, ['due_at' => '2026-10-15'])->assertSessionHasNoErrors();
        $this->assertSame('2026-10-15', $item->refresh()->due_at->toDateString());
        $this->assertSame(WorkItem::DUE_MANUAL, $item->due_source);

        // Chi non segue il cliente non la tocca.
        $this->actingAs(User::factory()->editor()->create())
            ->post($rotta, ['due_at' => '2026-11-15'])
            ->assertForbidden();
        $this->assertSame('2026-10-15', $item->refresh()->due_at->toDateString());

        // Un'attività di un'altra pratica non si raggiunge da questa.
        $altra = $this->application->replicate();
        $altra->code = 'PRT-0002';
        $altra->save();
        $this->actingAs($this->admin)
            ->post(route('grant-applications.work-items.reschedule', [$altra, $item]), ['due_at' => '2026-11-15'])
            ->assertNotFound();
    }

    public function test_rigenerare_non_duplica(): void
    {
        $this->template();

        $service = app(WorkItemService::class);
        $service->generate($this->application, $this->admin);
        $create = $service->generate($this->application->refresh(), $this->admin);

        $this->assertCount(0, $create);
        $this->assertSame(1, WorkItem::query()->count());
    }

    public function test_una_scadenza_forzata_non_si_ricalcola(): void
    {
        $modello = $this->template(['days_before_reference' => 30]);

        $service = app(WorkItemService::class);
        $service->generate($this->application, $this->admin);

        $derivata = WorkItem::query()->firstOrFail();

        $manuale = $service->createManual($this->application, [
            'title' => 'Cosa decisa a mano',
            'due_at' => '2026-11-05',
        ], $this->admin);

        // Lo sportello slitta.
        $this->program->update(['window_closes_at' => Carbon::parse('2027-01-31')]);

        $spostate = $service->recalculateDueDates($this->application->refresh());

        $this->assertSame(1, $spostate);
        $this->assertSame('2027-01-01', $derivata->refresh()->due_at->toDateString());

        /*
         * Chi ha forzato una data l'ha fatto sapendo qualcosa che il calcolo
         * non sa: ricalcolarla è il modo più rapido per far ignorare le date.
         */
        $this->assertSame('2026-11-05', $manuale->refresh()->due_at->toDateString());
    }

    public function test_senza_modelli_si_dice_perche(): void
    {
        $this->actingAs($this->admin)
            ->post(route('grant-applications.work-items.generate', $this->application))
            ->assertSessionHas('error');

        $this->assertSame(0, WorkItem::query()->count());
    }

    public function test_senza_data_di_riferimento_le_attivita_nascono_senza_scadenza(): void
    {
        $this->program->update(['window_closes_at' => null]);
        $this->template();

        app(WorkItemService::class)->generate($this->application->refresh(), $this->admin);

        /*
         * Nessuna data inventata.
         *
         * «Fra trenta giorni» produrrebbe un'agenda intera di scadenze false,
         * e nessuno distinguerebbe più quelle vere.
         */
        $this->assertNull(WorkItem::query()->firstOrFail()->due_at);
    }

    // ------------------------------------------------------------------
    // Assegnazione e passaggi
    // ------------------------------------------------------------------

    public function test_il_passaggio_di_consegna_resta_scritto(): void
    {
        $this->template();
        $service = app(WorkItemService::class);
        $service->generate($this->application, $this->admin);

        $item = WorkItem::query()->firstOrFail();
        $altro = User::factory()->editor()->create(['name' => 'Collega']);

        $service->assign($item, $this->operatore, $this->admin);
        $service->assign($item->refresh(), $altro, $this->admin, 'Ferie');

        $passaggi = $item->refresh()->handovers;

        $this->assertCount(2, $passaggi);
        $this->assertSame($this->operatore->id, $passaggi[1]->from_user_id);
        $this->assertSame($altro->id, $passaggi[1]->to_user_id);
        $this->assertSame('Ferie', $passaggi[1]->reason);
    }

    public function test_assegnare_una_lavorazione_da_accesso_al_cliente_e_non_agli_altri(): void
    {
        $service = app(WorkItemService::class);
        $item = $service->createManual($this->application, ['title' => 'Da fare'], $this->admin);

        // Operatore nuovo, senza nessun cliente assegnato.
        $nuovo = User::factory()->editor()->create(['name' => 'Nuovo operatore']);

        // Un altro cliente che non deve finire sotto i suoi occhi.
        $altro = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Beta S.r.l.',
            'company_size' => 'micro',
        ]);

        // Parte senza vedere nulla.
        $this->assertSame([], Client::query()->visibleTo($nuovo)->pluck('id')->all());

        $service->assign($item->refresh(), $nuovo, $this->admin);
        $nuovo->refresh();

        // Ora vede il cliente della pratica, e solo quello.
        $visibili = Client::query()->visibleTo($nuovo)->pluck('id')->all();
        $this->assertContains($this->application->client_id, $visibili);
        $this->assertNotContains($altro->id, $visibili);

        // Vede la pratica.
        $this->assertTrue(
            GrantApplication::query()->visibleTo($nuovo)->whereKey($this->application->id)->exists()
        );

        // E vede la lavorazione nel proprio lavoro.
        $titoli = collect(app(WorkloadService::class)->dayFor($nuovo)['next'])
            ->pluck('title')->all();
        $this->assertContains('Da fare', $titoli);
    }

    public function test_riassegnare_non_toglie_in_silenzio_l_accesso_di_chi_aveva_la_lavorazione(): void
    {
        $service = app(WorkItemService::class);
        $item = $service->createManual($this->application, ['title' => 'Da fare'], $this->admin);

        $primo = User::factory()->editor()->create(['name' => 'Primo']);
        $secondo = User::factory()->editor()->create(['name' => 'Secondo']);

        $service->assign($item->refresh(), $primo, $this->admin);
        $service->assign($item->refresh(), $secondo, $this->admin, 'Passaggio di consegna');

        // Il nuovo incaricato vede il cliente.
        $this->assertContains(
            $this->application->client_id,
            Client::query()->visibleTo($secondo->refresh())->pluck('id')->all()
        );

        // A chi l'aveva prima l'accesso non viene tolto di nascosto: lo toglie
        // l'amministratore quando decide, non il passaggio di consegna.
        $this->assertContains(
            $this->application->client_id,
            Client::query()->visibleTo($primo->refresh())->pluck('id')->all()
        );
    }

    public function test_non_si_assegna_a_una_persona_di_un_altro_studio(): void
    {
        $this->template();
        $service = app(WorkItemService::class);
        $service->generate($this->application, $this->admin);

        $altroStudio = User::factory()->editor()->create(['tenant_id' => 'altro-studio']);

        // Accettarla senza poterle dare l'accesso la lascerebbe con
        // un'attività che non può aprire: meglio rifiutare.
        $this->expectExceptionMessageMatches('/altro studio/');

        $service->assign(WorkItem::query()->firstOrFail(), $altroStudio, $this->admin);
    }

    public function test_non_si_crea_un_attivita_assegnata_a_un_altro_studio(): void
    {
        $this->template();
        $service = app(WorkItemService::class);

        $altroStudio = User::factory()->editor()->create(['tenant_id' => 'altro-studio']);

        // Come assign(): un'attività che nasce già con un incaricato di un
        // altro studio sarebbe assegnata e senza accesso. Si rifiuta.
        $this->expectException(\RuntimeException::class);

        $service->createManual($this->application, [
            'title' => 'Prepara gli allegati',
            'assigned_to' => $altroStudio->id,
        ], $this->admin);
    }

    public function test_riassegnare_alla_stessa_persona_non_e_un_passaggio(): void
    {
        $this->template();
        $service = app(WorkItemService::class);
        $service->generate($this->application, $this->admin);

        $item = WorkItem::query()->firstOrFail();

        $service->assign($item, $this->operatore, $this->admin);
        $service->assign($item->refresh(), $this->operatore, $this->admin);

        // Lo storico pieno di righe che non raccontano niente rende
        // invisibili quelle che contano.
        $this->assertCount(1, $item->refresh()->handovers);
    }

    public function test_non_si_assegna_a_chi_non_puo_scrivere(): void
    {
        $this->template();
        $service = app(WorkItemService::class);
        $service->generate($this->application, $this->admin);

        $viewer = User::factory()->viewer()->create();

        $this->expectExceptionMessageMatches('/visualizzatore/');

        $service->assign(WorkItem::query()->firstOrFail(), $viewer, $this->admin);
    }

    // ------------------------------------------------------------------
    // Avanzamento e controllo
    // ------------------------------------------------------------------

    public function test_bloccare_richiede_un_motivo(): void
    {
        $this->template();
        app(WorkItemService::class)->generate($this->application, $this->admin);

        $item = WorkItem::query()->firstOrFail();

        $this->actingAs($this->admin)
            ->post(route('grant-applications.work-items.transition', [$this->application, $item]), [
                'action' => 'block',
            ])
            ->assertSessionHas('error');

        $this->assertSame(WorkItem::STATUS_TODO, $item->refresh()->status);

        $this->actingAs($this->admin)
            ->post(route('grant-applications.work-items.transition', [$this->application, $item]), [
                'action' => 'block',
                'reason' => 'Manca la visura aggiornata',
            ])
            ->assertRedirect();

        $this->assertSame(WorkItem::STATUS_BLOCKED, $item->refresh()->status);
        $this->assertStringContainsString('visura', (string) $item->blocked_reason);
    }

    public function test_chi_esegue_non_verifica_il_proprio_lavoro(): void
    {
        $this->template();
        $service = app(WorkItemService::class);
        $service->generate($this->application, $this->admin);

        $item = WorkItem::query()->firstOrFail();
        $service->complete($item, $this->operatore);

        /*
         * È il punto del controllo: fonderlo con «fatto» significherebbe che
         * a controllare è chi ha fatto il lavoro, cioè che non si controlla.
         */
        $this->expectExceptionMessageMatches('/proprio lavoro/');

        $service->verify($item->refresh(), $this->operatore);
    }

    public function test_un_altro_puo_verificare(): void
    {
        $this->template();
        $service = app(WorkItemService::class);
        $service->generate($this->application, $this->admin);

        $item = WorkItem::query()->firstOrFail();
        $service->complete($item, $this->operatore);
        $service->verify($item->refresh(), $this->admin, 'Controllato');

        $item->refresh();

        $this->assertNotNull($item->verified_at);
        $this->assertSame($this->admin->id, $item->verified_by);
        $this->assertFalse($item->awaitsVerification());
    }

    public function test_un_attivita_non_conclusa_non_si_verifica(): void
    {
        $this->template();
        app(WorkItemService::class)->generate($this->application, $this->admin);

        $this->expectExceptionMessageMatches('/conclusa/');

        app(WorkItemService::class)->verify(WorkItem::query()->firstOrFail(), $this->admin);
    }

    // ------------------------------------------------------------------
    // Carico, avanzamento, suggerimento
    // ------------------------------------------------------------------

    public function test_l_avanzamento_si_misura_in_peso(): void
    {
        $this->template(['title' => 'Leggera', 'weight' => 1]);
        $this->template(['title' => 'Pesante', 'weight' => 9, 'sort_order' => 2]);

        $service = app(WorkItemService::class);
        $service->generate($this->application, $this->admin);

        $leggera = WorkItem::query()->where('title', 'Leggera')->firstOrFail();
        $service->complete($leggera, $this->operatore);

        $quadro = app(WorkloadService::class)->forApplication($this->application->refresh());

        /*
         * «1 su 2 fatte» direbbe 50%. In peso è il 10%, ed è la verità: la
         * parte pesante è ancora tutta lì.
         */
        $this->assertSame(10, $quadro['progress']['percent']);
    }

    public function test_il_carico_e_in_punti_e_la_percentuale_solo_se_dichiarata(): void
    {
        $this->template(['weight' => 10]);
        $service = app(WorkItemService::class);
        $service->generate($this->application, $this->admin);

        $service->assign(WorkItem::query()->firstOrFail(), $this->operatore, $this->admin);

        $carichi = collect(app(WorkloadService::class)->overview())->keyBy('id');

        $this->assertSame(10, $carichi[$this->operatore->id]['weight']);
        $this->assertSame(50, $carichi[$this->operatore->id]['load_percent']);

        /*
         * Senza capacità dichiarata niente percentuale: una percentuale
         * calcolata su una capacità inventata è una misura che sembra esatta.
         */
        $this->assertNull($carichi[$this->admin->id]['load_percent']);
    }

    public function test_il_suggerimento_porta_carico_ed_esperienza(): void
    {
        $this->template();
        $service = app(WorkItemService::class);
        $service->generate($this->application, $this->admin);

        $item = WorkItem::query()->firstOrFail();
        $service->complete($item, $this->operatore);

        $suggeriti = app(WorkloadService::class)->suggestFor($this->application->refresh());
        $riga = collect($suggeriti)->firstWhere('id', $this->operatore->id);

        // I numeri che motivano il suggerimento sono quelli che si leggono.
        $this->assertSame(1, $riga['experience']);
        $this->assertArrayHasKey('weight', $riga);
    }

    public function test_la_giornata_separa_ritardi_e_oggi(): void
    {
        $service = app(WorkItemService::class);

        $ieri = $service->createManual($this->application, [
            'title' => 'Scaduta ieri',
            'due_at' => Carbon::today()->subDay()->toDateString(),
            'assigned_to' => $this->operatore->id,
        ], $this->admin);

        $oggi = $service->createManual($this->application, [
            'title' => 'Scade oggi',
            'due_at' => Carbon::today()->toDateString(),
            'assigned_to' => $this->operatore->id,
        ], $this->admin);

        $giornata = app(WorkloadService::class)->dayFor($this->operatore);

        $this->assertCount(1, $giornata['late']);
        $this->assertCount(1, $giornata['today']);
        $this->assertSame('Scaduta ieri', $giornata['late'][0]['title']);

        // Scade a fine giornata: segnalarla in ritardo la mattina sposta
        // l'attenzione su un lavoro che e' ancora nei tempi.
        $this->assertSame('Scade oggi', $giornata['today'][0]['title']);
    }

    // ------------------------------------------------------------------
    // Perimetro
    // ------------------------------------------------------------------

    public function test_la_pagina_del_proprio_lavoro_mostra_solo_le_proprie(): void
    {
        $service = app(WorkItemService::class);

        $service->createManual($this->application, [
            'title' => 'Mia',
            'assigned_to' => $this->operatore->id,
        ], $this->admin);

        $service->createManual($this->application, [
            'title' => 'Di un altro',
            'assigned_to' => $this->admin->id,
        ], $this->admin);

        $props = $this->actingAs($this->operatore)
            ->get(route('work.mine'))
            ->viewData('page')['props'];

        $titoli = collect($props['day']['next'])->pluck('title')->all();

        $this->assertContains('Mia', $titoli);
        $this->assertNotContains('Di un altro', $titoli);
    }

    public function test_la_supervisione_non_e_per_gli_operatori(): void
    {
        $this->actingAs($this->operatore)
            ->get(route('work.supervision'))
            ->assertForbidden();

        $this->actingAs($this->admin)
            ->get(route('work.supervision'))
            ->assertOk();
    }

    public function test_l_attivita_di_un_altra_pratica_da_404(): void
    {
        $altra = GrantApplication::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->application->client_id,
            'grant_program_id' => $this->program->id,
            'code' => 'PRT-0002',
            'status' => 'in_preparazione',
        ]);

        $item = app(WorkItemService::class)->createManual($altra, [
            'title' => 'Di un\'altra pratica',
        ], $this->admin);

        // `scopeBindings()`: l'attivita' deve appartenere alla pratica
        // nell'URL, e il controllo avviene prima del controller.
        $this->actingAs($this->admin)
            ->post(route('grant-applications.work-items.transition', [$this->application, $item]), [
                'action' => 'start',
            ])
            ->assertNotFound();
    }
}
