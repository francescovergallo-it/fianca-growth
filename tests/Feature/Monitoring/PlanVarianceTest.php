<?php

namespace Tests\Feature\Monitoring;

use App\Models\ActionPlan;
use App\Models\Client;
use App\Models\ClientUserAssignment;
use App\Models\Project;
use App\Models\TimeEntry;
use App\Models\User;
use App\Services\Monitoring\PlanVarianceService;
use App\Services\Projects\TimeEntryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * Previsto contro effettivo: i numeri, su dati noti.
 *
 * Questi test esistono perché **l'assistente AI non deve fare i conti**. Un
 * modello che somma giornate e calcola percentuali sbaglia in modo
 * plausibile: produce numeri che sembrano giusti e nessuno li ricontrolla.
 * Qui i numeri si calcolano in PHP e si verificano su valori scelti a mano,
 * così quando l'assistente dirà «avete consumato 12 giornate su 10
 * previste», quelle due cifre sono già state verificate.
 *
 * Lo scenario base è sempre lo stesso e deliberatamente semplice: 10 giornate
 * previste su due azioni, 96 ore registrate. Con 8 ore a giornata fanno 12
 * giornate, cioè 2 di scostamento e +20%. Numeri che si controllano a mente.
 */
class PlanVarianceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Client $client;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->admin = User::factory()->admin()->create(['must_change_password' => false]);

        $this->client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Azienda di prova',
            'company_size' => 'micro',
        ]);

        $this->project = Project::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'name' => 'Commessa di prova',
            'current_phase' => 'azioni',
            'status' => 'active',
        ]);
    }

    private function variance(): PlanVarianceService
    {
        return app(PlanVarianceService::class);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeAction(array $overrides = []): ActionPlan
    {
        return $this->project->actionPlans()->create(array_merge([
            'title' => 'Azione',
            'status' => ActionPlan::STATUS_PLANNED,
            'priority' => 'medium',
            'planned_days' => 5,
        ], $overrides));
    }

    private function makeHours(?ActionPlan $action, float $hours, ?string $date = null): TimeEntry
    {
        return app(TimeEntryService::class)->create(
            project: $this->project,
            data: [
                'action_plan_id' => $action?->id,
                'phase' => 'azioni',
                'activity_date' => $date ?? now()->subDay()->toDateString(),
                'hours' => $hours,
                'description' => 'Lavoro svolto',
                'activity_type' => 'analysis',
            ],
            actor: $this->admin,
        );
    }

    // ------------------------------------------------------------------
    // Il calcolo
    // ------------------------------------------------------------------

    /**
     * Lo scenario di riferimento: 10 giornate previste, 96 ore consuntivate.
     */
    public function test_il_confronto_giornate_previste_consuntivate(): void
    {
        $a = $this->makeAction(['title' => 'Prima', 'planned_days' => 5]);
        $b = $this->makeAction(['title' => 'Seconda', 'planned_days' => 5]);

        $this->makeHours($a, 48);
        $this->makeHours($b, 48);

        $result = $this->variance()->actions($this->project);

        $this->assertSame(10.0, $result['planned_days']);
        $this->assertSame(96.0, $result['consumed_hours']);
        // 96 / 8 = 12 giornate.
        $this->assertSame(12.0, $result['consumed_days']);
        $this->assertSame(2.0, $result['days_variance']);
        $this->assertSame(20, $result['days_variance_percent']);
        $this->assertSame(8.0, $result['hours_per_day']);
    }

    /**
     * Le ore a giornata arrivano dalla configurazione, non dal codice.
     *
     * Con 6 ore a giornata le stesse 96 ore fanno 16 giornate, non 12: il
     * confronto con `planned_days` dipende da questo parametro, e una
     * costante nel codice lo renderebbe sbagliato per chiunque lavori
     * diversamente — senza che si veda, perché i numeri sarebbero comunque
     * plausibili.
     */
    public function test_le_ore_a_giornata_sono_configurabili(): void
    {
        config(['fianca.monitoring.hours_per_day' => 6]);

        $a = $this->makeAction(['planned_days' => 10]);
        $this->makeHours($a, 96);

        $result = $this->variance()->actions($this->project);

        $this->assertSame(6.0, $result['hours_per_day']);
        $this->assertSame(16.0, $result['consumed_days']);
        $this->assertSame(6.0, $result['days_variance']);
    }

    /**
     * Una giornata di zero ore non manda il calcolo all'infinito.
     */
    public function test_una_configurazione_impossibile_torna_al_default(): void
    {
        config(['fianca.monitoring.hours_per_day' => 0]);

        $this->assertSame(8.0, $this->variance()->hoursPerDay());
    }

    /**
     * Un'azione annullata non conta, né fra le previste né fra i ritardi.
     *
     * Contarla fra i ritardi gonfierebbe un numero su cui si prendono
     * decisioni: è stata esclusa dal piano, non è in ritardo.
     */
    public function test_un_azione_annullata_non_conta(): void
    {
        $this->makeAction(['planned_days' => 5]);

        $annullata = $this->makeAction([
            'planned_days' => 100,
            'status' => ActionPlan::STATUS_CANCELLED,
            'due_date' => now()->subMonth()->toDateString(),
        ]);

        $result = $this->variance()->actions($this->project);

        $this->assertSame(1, $result['planned']);
        $this->assertSame(1, $result['cancelled']);
        $this->assertSame(0, $result['late']);
        // Le sue 100 giornate non entrano nel previsto.
        $this->assertSame(5.0, $result['planned_days']);

        $this->assertFalse($annullata->isLate());
    }

    /**
     * In ritardo: scadenza passata e azione non chiusa.
     */
    public function test_cosa_conta_come_ritardo(): void
    {
        $inRitardo = $this->makeAction([
            'title' => 'In ritardo',
            'due_date' => now()->subDays(10)->toDateString(),
        ]);

        // Completata: non è in ritardo anche se la scadenza è passata.
        $this->makeAction([
            'title' => 'Completata in ritardo',
            'due_date' => now()->subDays(10)->toDateString(),
            'status' => ActionPlan::STATUS_COMPLETED,
            'completed_date' => now()->subDays(5)->toDateString(),
        ]);

        // In scadenza: non ancora in ritardo.
        $this->makeAction([
            'title' => 'Futura',
            'due_date' => now()->addDays(10)->toDateString(),
        ]);

        // Senza scadenza: non è né in ritardo né in orario.
        $senzaScadenza = $this->makeAction(['title' => 'Senza data', 'due_date' => null]);

        $result = $this->variance()->actions($this->project);

        $this->assertSame(1, $result['late']);
        $this->assertSame(1, $result['without_due_date']);
        $this->assertSame($inRitardo->id, $result['late_rows'][0]['id']);
        $this->assertSame(10, $result['late_rows'][0]['days_late']);

        $this->assertFalse($senzaScadenza->isLate());
    }

    /**
     * L'avanzamento è la quota di azioni chiuse, non la media delle
     * percentuali dichiarate.
     *
     * La media di `progress_percentage` si sposta quando qualcuno aggiorna
     * una stima, e non corrisponde a niente di verificabile. Le due cifre si
     * mostrano entrambe, ma distinte.
     */
    public function test_l_avanzamento_distingue_il_verificabile_dal_dichiarato(): void
    {
        $this->makeAction(['status' => ActionPlan::STATUS_COMPLETED, 'progress_percentage' => 100]);
        $this->makeAction(['status' => ActionPlan::STATUS_IN_PROGRESS, 'progress_percentage' => 90]);
        $this->makeAction(['status' => ActionPlan::STATUS_PLANNED, 'progress_percentage' => 80]);

        $result = $this->variance()->actions($this->project);

        // Una su tre chiusa.
        $this->assertSame(33, $result['completion_percent']);
        // Media delle stime: 90.
        $this->assertSame(90, $result['declared_progress_percent']);
    }

    /**
     * Le ore non imputate a un'azione si contano e si dichiarano.
     *
     * Senza questo numero, un'azione che sembra costata poco potrebbe aver
     * consumato giornate finite altrove, e il confronto previsto/effettivo
     * direbbe il contrario della verità.
     */
    public function test_le_ore_senza_azione_si_dichiarano(): void
    {
        $a = $this->makeAction(['planned_days' => 5]);

        $this->makeHours($a, 16);
        $this->makeHours(null, 8);

        $result = $this->variance()->actions($this->project);

        $this->assertSame(16.0, $result['consumed_hours']);
        $this->assertSame(8.0, $result['unassigned_hours']);
    }

    /**
     * Il totale delle ore per azione torna con il totale della commessa.
     *
     * Le ore non imputate chiudono l'elenco con `action_plan_id` null:
     * altrimenti la pagina mostrerebbe meno ore di quante ce ne sono, e
     * sembrerebbe che manchino delle registrazioni.
     */
    public function test_l_elenco_per_azione_include_le_ore_non_imputate(): void
    {
        $a = $this->makeAction();

        $this->makeHours($a, 10);
        $this->makeHours(null, 5);

        $rows = $this->variance()->hoursByAction($this->project);

        $totale = array_sum(array_column($rows, 'consumed_hours'));

        $this->assertSame(15.0, $totale);

        $senzaAzione = collect($rows)->firstWhere('action_plan_id', null);

        $this->assertNotNull($senzaAzione);
        $this->assertSame(5.0, $senzaAzione['consumed_hours']);
    }

    /**
     * Le azioni fuori preventivo si elencano una per una.
     *
     * Il totale dice che c'è un problema, questo elenco dice dove.
     */
    public function test_le_azioni_fuori_preventivo_si_elencano(): void
    {
        $sforata = $this->makeAction(['title' => 'Sforata', 'planned_days' => 1]);
        $inLinea = $this->makeAction(['title' => 'In linea', 'planned_days' => 10]);

        $this->makeHours($sforata, 16);
        $this->makeHours($inLinea, 8);

        $result = $this->variance()->actions($this->project);

        $this->assertCount(1, $result['over_budget_rows']);
        $this->assertSame($sforata->id, $result['over_budget_rows'][0]['id']);
        $this->assertSame(2.0, $result['over_budget_rows'][0]['consumed_days']);

        $this->assertNotContains(
            $inLinea->id,
            array_column($result['over_budget_rows'], 'id')
        );
    }

    /**
     * Un'azione senza giornate previste non è «fuori preventivo».
     *
     * Non c'era un preventivo da sforare: è un problema di pianificazione, e
     * metterla fra gli sforamenti nasconderebbe quelli veri.
     */
    public function test_un_azione_senza_previsione_non_e_fuori_preventivo(): void
    {
        $senzaPrevisione = $this->makeAction(['planned_days' => null]);

        $this->makeHours($senzaPrevisione, 80);

        $result = $this->variance()->actions($this->project);

        $this->assertSame([], $result['over_budget_rows']);
        $this->assertSame(80.0, $result['consumed_hours']);
        // Senza previsioni, lo scostamento percentuale non si calcola.
        $this->assertNull($result['days_variance_percent']);
    }

    /**
     * Una commessa senza azioni non produce percentuali inventate.
     */
    public function test_una_commessa_senza_azioni_non_inventa_percentuali(): void
    {
        $result = $this->variance()->actions($this->project);

        $this->assertSame(0, $result['planned']);
        $this->assertNull($result['completion_percent']);
        $this->assertNull($result['declared_progress_percent']);
        $this->assertNull($result['days_variance_percent']);
    }

    // ------------------------------------------------------------------
    // Ritardi su tutte le commesse visibili
    // ------------------------------------------------------------------

    /**
     * «Cosa è in ritardo» rispetta la visibilità per cliente.
     *
     * È la domanda più frequente, e sarà anche la più frequente verso
     * l'assistente AI: se la lista non filtrasse, un editor vedrebbe i
     * ritardi di aziende che non segue.
     */
    public function test_i_ritardi_sono_filtrati_sui_clienti_assegnati(): void
    {
        $this->makeAction([
            'title' => 'Ritardo di A',
            'due_date' => now()->subDays(5)->toDateString(),
        ]);

        $altro = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Altra azienda',
            'company_size' => 'piccola',
        ]);

        $altraCommessa = Project::query()->create([
            'tenant_id' => 'default',
            'client_id' => $altro->id,
            'name' => 'Commessa di B',
            'current_phase' => 'azioni',
            'status' => 'active',
        ]);

        $altraCommessa->actionPlans()->create([
            'title' => 'Ritardo di B',
            'status' => ActionPlan::STATUS_PLANNED,
            'priority' => 'high',
            'due_date' => now()->subDays(5)->toDateString(),
        ]);

        $editor = User::factory()->editor()->create(['must_change_password' => false]);

        ClientUserAssignment::query()->create([
            'user_id' => $editor->id,
            'client_id' => $this->client->id,
            'assigned_by' => $this->admin->id,
        ]);

        $tuttiRitardi = $this->variance()->lateActionsFor($this->admin);
        $ritardiEditor = $this->variance()->lateActionsFor($editor);

        $this->assertCount(2, $tuttiRitardi);
        $this->assertCount(1, $ritardiEditor);
        $this->assertSame('Ritardo di A', $ritardiEditor[0]['title']);
    }

    /**
     * Ore pianificate contro consuntivate, filtrate per utente e per periodo.
     */
    public function test_le_ore_si_confrontano_per_periodo(): void
    {
        $a = $this->makeAction(['planned_days' => 10]);

        $this->makeHours($a, 40, now()->subMonths(2)->toDateString());
        $this->makeHours($a, 16, now()->subDay()->toDateString());

        $tutto = $this->variance()->hoursVarianceFor($this->admin, $this->project->id);

        $this->assertSame(56.0, $tutto['totals']['consumed_hours']);
        $this->assertSame(80.0, $tutto['totals']['planned_hours']);

        // Solo l'ultimo mese.
        $recente = $this->variance()->hoursVarianceFor(
            $this->admin,
            $this->project->id,
            now()->subMonth()->toDateString(),
            now()->toDateString()
        );

        $this->assertSame(16.0, $recente['totals']['consumed_hours']);
    }

    public function test_le_ore_sono_filtrate_sui_clienti_assegnati(): void
    {
        $a = $this->makeAction(['planned_days' => 1]);
        $this->makeHours($a, 8);

        $orfano = User::factory()->editor()->create(['must_change_password' => false]);

        $result = $this->variance()->hoursVarianceFor($orfano);

        $this->assertSame(0.0, $result['totals']['consumed_hours']);
        $this->assertSame([], $result['rows']);
    }

    // ------------------------------------------------------------------
    // Registrazione delle ore
    // ------------------------------------------------------------------

    public function test_si_registrano_le_ore_su_una_commessa(): void
    {
        $action = $this->makeAction();

        $this->actingAs($this->admin)
            ->post(route('projects.time-entries.store', $this->project->id), [
                'activity_date' => now()->subDay()->toDateString(),
                'hours' => 4.5,
                'phase' => 'azioni',
                'description' => 'Riunione di allineamento e analisi',
                'activity_type' => 'meeting',
                'action_plan_id' => $action->id,
            ])
            ->assertRedirect();

        $entry = TimeEntry::query()->firstOrFail();

        $this->assertSame($this->project->id, $entry->project_id);
        $this->assertSame($action->id, $entry->action_plan_id);
        $this->assertSame('4.50', $entry->hours);
    }

    public function test_le_ore_si_registrano_anche_senza_azione(): void
    {
        $this->actingAs($this->admin)
            ->post(route('projects.time-entries.store', $this->project->id), [
                'activity_date' => now()->subDay()->toDateString(),
                'hours' => 2,
                'phase' => 'ascolto',
                'description' => 'Telefonata con il cliente',
            ])
            ->assertRedirect();

        $this->assertNull(TimeEntry::query()->firstOrFail()->action_plan_id);
    }

    /**
     * Un'azione di un'altra commessa non si può usare.
     *
     * `exists:action_plans,id` direbbe soltanto che quell'id esiste, e un id
     * che esiste sulla commessa di un altro cliente passerebbe: il controllo
     * sta nel service, unico punto di scrittura.
     */
    public function test_non_si_imputano_ore_a_un_azione_di_un_altra_commessa(): void
    {
        $altraCommessa = Project::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'name' => 'Altra commessa',
            'current_phase' => 'azioni',
            'status' => 'active',
        ]);

        $azioneAltrui = $altraCommessa->actionPlans()->create([
            'title' => 'Azione di un\'altra commessa',
            'status' => ActionPlan::STATUS_PLANNED,
            'priority' => 'medium',
        ]);

        $this->actingAs($this->admin)
            ->post(route('projects.time-entries.store', $this->project->id), [
                'activity_date' => now()->subDay()->toDateString(),
                'hours' => 3,
                'phase' => 'azioni',
                'description' => 'Tentativo di imputazione incrociata',
                'action_plan_id' => $azioneAltrui->id,
            ])
            ->assertSessionHas('error');

        $this->assertSame(0, TimeEntry::query()->count());
    }

    public function test_il_service_rifiuta_un_azione_di_un_altra_commessa(): void
    {
        $altraCommessa = Project::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'name' => 'Altra commessa',
            'current_phase' => 'azioni',
            'status' => 'active',
        ]);

        $azioneAltrui = $altraCommessa->actionPlans()->create([
            'title' => 'Azione altrui',
            'status' => ActionPlan::STATUS_PLANNED,
            'priority' => 'medium',
        ]);

        $this->expectException(RuntimeException::class);

        app(TimeEntryService::class)->create(
            project: $this->project,
            data: [
                'action_plan_id' => $azioneAltrui->id,
                'phase' => 'azioni',
                'activity_date' => now()->toDateString(),
                'hours' => 1,
                'description' => 'x',
            ],
            actor: $this->admin,
        );
    }

    public function test_non_si_registrano_ore_per_un_giorno_futuro(): void
    {
        $this->actingAs($this->admin)
            ->post(route('projects.time-entries.store', $this->project->id), [
                'activity_date' => now()->addWeek()->toDateString(),
                'hours' => 4,
                'phase' => 'azioni',
                'description' => 'Lavoro non ancora fatto',
            ])
            ->assertSessionHasErrors('activity_date');
    }

    public function test_il_viewer_non_registra_ore(): void
    {
        $viewer = User::factory()->viewer()->create(['must_change_password' => false]);

        ClientUserAssignment::query()->create([
            'user_id' => $viewer->id,
            'client_id' => $this->client->id,
            'assigned_by' => $this->admin->id,
        ]);

        $this->actingAs($viewer)
            ->post(route('projects.time-entries.store', $this->project->id), [
                'activity_date' => now()->subDay()->toDateString(),
                'hours' => 4,
                'phase' => 'azioni',
                'description' => 'Tentativo di scrittura',
            ])
            ->assertForbidden();
    }

    public function test_un_editor_non_assegnato_non_registra_ore(): void
    {
        $estraneo = User::factory()->editor()->create(['must_change_password' => false]);

        $this->actingAs($estraneo)
            ->post(route('projects.time-entries.store', $this->project->id), [
                'activity_date' => now()->subDay()->toDateString(),
                'hours' => 4,
                'phase' => 'azioni',
                'description' => 'Tentativo di scrittura',
            ])
            ->assertForbidden();
    }

    /**
     * La registrazione di un'altra commessa non si elimina dalla sua URL.
     */
    public function test_non_si_elimina_una_registrazione_di_un_altra_commessa(): void
    {
        $action = $this->makeAction();
        $entry = $this->makeHours($action, 4);

        $altraCommessa = Project::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'name' => 'Altra commessa',
            'current_phase' => 'azioni',
            'status' => 'active',
        ]);

        $this->actingAs($this->admin)
            ->delete(route('projects.time-entries.destroy', [$altraCommessa->id, $entry->id]))
            ->assertNotFound();

        $this->assertSame(1, TimeEntry::query()->count());
    }

    /**
     * Eliminando un'azione le ore non si perdono.
     *
     * Sono lavoro fatto e fatturato: l'azione a cui erano imputate può
     * sparire, le ore no.
     */
    public function test_eliminando_un_azione_le_ore_restano(): void
    {
        $action = $this->makeAction();
        $this->makeHours($action, 8);

        $action->delete();

        $entry = TimeEntry::query()->firstOrFail();

        $this->assertNull($entry->action_plan_id);
        $this->assertSame('8.00', $entry->hours);
    }

    /**
     * La pagina della commessa mostra i numeri calcolati dal service.
     */
    public function test_la_pagina_della_commessa_mostra_il_confronto(): void
    {
        $a = $this->makeAction(['planned_days' => 5]);
        $this->makeHours($a, 48);

        $props = $this->actingAs($this->admin)
            ->get(route('projects.show', $this->project->id))
            ->viewData('page')['props'];

        $this->assertSame(5.0, $props['actionsVariance']['planned_days']);
        $this->assertSame(6.0, $props['actionsVariance']['consumed_days']);
        $this->assertSame(1.0, $props['actionsVariance']['days_variance']);
        $this->assertCount(1, $props['timeEntries']);
        $this->assertTrue($props['can']['manage']);
    }

    public function test_il_viewer_non_vede_i_comandi_di_scrittura(): void
    {
        $viewer = User::factory()->viewer()->create(['must_change_password' => false]);

        ClientUserAssignment::query()->create([
            'user_id' => $viewer->id,
            'client_id' => $this->client->id,
            'assigned_by' => $this->admin->id,
        ]);

        $props = $this->actingAs($viewer)
            ->get(route('projects.show', $this->project->id))
            ->viewData('page')['props'];

        $this->assertFalse($props['can']['manage']);
    }

    /**
     * Gli scostamenti di una commessa in un unico oggetto.
     */
    public function test_il_riepilogo_di_commessa_mette_insieme_azioni_fasi_e_interventi(): void
    {
        $this->makeAction(['due_date' => now()->subDays(3)->toDateString()]);

        $this->project->phases()->create([
            'tenant_id' => 'default',
            'phase' => 'azioni',
            'status' => 'in_progress',
            'started_at' => now()->subDays(20),
        ]);

        $this->project->interventions()->create([
            'sequence_number' => 1,
            'title' => 'Intervento critico',
            'body' => 'Da fare',
            // `priority_level` è un intero da 1 a 4 (1 = più urgente), non
            // un'etichetta: scriverci «critical» passava solo su SQLite, che
            // non controlla i tipi.
            'priority_level' => 1,
            'status' => 'pending',
            'deadline_date' => now()->subDays(7)->toDateString(),
        ]);

        $result = $this->variance()->forProject($this->project);

        $this->assertSame('Commessa di prova', $result['project']['name']);
        $this->assertSame(1, $result['actions']['late']);

        $this->assertSame('azioni', $result['phases'][0]['phase']);
        $this->assertSame(20, $result['phases'][0]['days_open']);

        $this->assertSame(1, $result['interventions']['open']);

        // I livelli sono gli interi 1..4 di `Intervention::PRIORITY_LABELS`,
        // con l'etichetta accanto: raggruppare su `critical|high|medium|low`
        // produceva contatori sempre a zero, e uno zero sembra «nessun
        // intervento critico aperto».
        $this->assertSame(1, $result['interventions']['by_priority'][1]['open']);
        $this->assertSame('Immediato', $result['interventions']['by_priority'][1]['label']);
        $this->assertSame(0, $result['interventions']['by_priority'][4]['open']);
        $this->assertCount(1, $result['interventions']['overdue_rows']);
        $this->assertSame(7, $result['interventions']['overdue_rows'][0]['days_late']);
    }
}
