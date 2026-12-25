<?php

namespace Tests\Feature\Grants;

use App\Enums\AuditAction;
use App\Enums\ExpenseStatus;
use App\Enums\GrantApplicationStatus as Status;
use App\Enums\ValidationState;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\Expense;
use App\Models\ExpensePayment;
use App\Models\GrantApplication;
use App\Models\GrantExpenseCategory;
use App\Models\GrantProgram;
use App\Models\GrantReport;
use App\Models\InvestmentPlanVersion;
use App\Models\Procurement;
use App\Models\User;
use App\Models\VariationRequest;
use App\Services\Grants\GrantApplicationService;
use App\Services\Grants\GrantReportService;
use App\Services\Grants\InvestmentPlanService;
use App\Services\Grants\SpendingSummary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Avvisi prima di salvare, sei cifre, stima del contributo, simulazione, chiusura. */
class SpendingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private GrantProgram $program;

    private GrantApplication $application;

    private GrantExpenseCategory $machines;

    private GrantExpenseCategory $software;

    private InvestmentPlanVersion $plan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
        $client = Client::query()->create(['tenant_id' => 'default', 'company_name' => 'Azienda di prova', 'company_size' => 'piccola']);
        $this->program = GrantProgram::factory()->create();
        $this->machines = $this->program->expenseCategories()->create(['code' => 'MAC', 'name' => 'Macchinari', 'sort_order' => 0, 'is_active' => true]);
        $this->software = $this->program->expenseCategories()->create(['code' => 'SW', 'name' => 'Software', 'sort_order' => 1, 'is_active' => true]);
        $this->application = app(GrantApplicationService::class)->create(['client_id' => $client->id, 'grant_program_id' => $this->program->id, 'code' => 'PRA-1'], $this->admin);
        $this->plan = app(InvestmentPlanService::class)->createVersion($this->application, InvestmentPlanVersion::KIND_SUBMITTED, [
            ['grant_expense_category_id' => $this->machines->id, 'description' => 'Tornio', 'planned_amount' => 200000],
            ['grant_expense_category_id' => $this->software->id, 'description' => 'Gestionale', 'planned_amount' => 100000],
        ], $this->admin);
    }

    private function expense(float $amount, ?GrantExpenseCategory $category = null, array $extra = []): Expense
    {
        return $this->application->expenses()->create([
            'tenant_id' => 'default',
            'grant_expense_category_id' => ($category ?? $this->machines)->id,
            'invoice_number' => (string) random_int(1, 999999),
            'invoice_date' => '2026-06-01',
            'taxable_amount' => $amount,
            'total_amount' => $amount * 1.22,
            'status' => ExpenseStatus::Confermata,
            'source' => Expense::SOURCE_MANUAL,
            ...$extra,
        ]);
    }

    private function pay(Expense $expense, float $amount): void
    {
        $expense->payments()->create(['paid_at' => '2026-06-10', 'amount' => $amount, 'verification_status' => ExpensePayment::VERIFICATION_VERIFIED]);
    }

    private function record(array $data): TestResponse
    {
        return $this->actingAs($this->admin)->post(route('grant-applications.expenses.store', $this->application), [
            'invoice_date' => '2026-06-01', 'invoice_number' => '1', 'grant_expense_category_id' => $this->software->id, ...$data,
        ]);
    }

    /** @return array<string, array<string, mixed>> */
    private function notices(): array
    {
        return array_column(session('spending_notices') ?? [], null, 'key');
    }

    public function test_un_piano_senza_voci_non_si_dice_pronto(): void
    {
        $state = fn (string $text) => $this->actingAs($this->admin)->get(route('grant-applications.expenses.index', $this->application))
            ->assertInertia(fn ($page) => $page->where('overview.state', fn (string $state): bool => str_contains($state, $text)));

        $this->program->aidIntensities()->create(['percentage' => 40, 'validation_state' => ValidationState::Validata]);
        $state('Piano pronto');
        $this->plan->items()->delete();
        $state('vuoto');

        // Né si stima «0 €»: si dice che cosa manca.
        $this->get(route('grant-applications.expenses.index', $this->application))->assertInertia(fn ($page) => $page
            ->where('overview.next.text', 'Il piano è vuoto: scrivi le voci con gli importi.')
            ->where('aidEstimate.planned.amount', null)
            ->where('aidEstimate.planned.reason', 'Nel piano manca la spesa prevista.'));
    }

    public function test_con_300_mila_previsti_una_spesa_che_porta_a_301_mila_avvisa_prima_di_salvare(): void
    {
        $this->expense(200000);

        $this->record(['taxable_amount' => '101.000,00'])->assertRedirect();

        $total = $this->notices()['totale'];
        $this->assertSame([300000.0, 301000.0, 1000.0], [$total['limit'], $total['value'], $total['difference']]);
        $this->assertStringContainsString('301.000,00', $total['text']);
        $this->assertSame(1000.0, $this->notices()['capitolo']['difference']);
        $this->assertSame(1, $this->application->expenses()->count(), 'non si salva finché non si conferma');

        $this->record(['taxable_amount' => '101.000,00', 'accept_warnings' => true])->assertSessionHas('warning');
        $this->assertSame(2, $this->application->expenses()->count());
    }

    public function test_dentro_i_limiti_si_salva_subito(): void
    {
        $this->record(['taxable_amount' => '100.000,00'])->assertSessionHas('success')->assertSessionMissing('spending_notices');

        $this->assertSame(1, $this->application->expenses()->count());
    }

    public function test_senza_fornitore_una_fattura_diversa_non_passa_per_doppione(): void
    {
        $this->expense(100);

        $this->record(['taxable_amount' => 100])->assertSessionHas('success')->assertSessionMissing('warning');
    }

    public function test_la_voce_superata_si_dice_anche_se_il_capitolo_regge(): void
    {
        app(InvestmentPlanService::class)->updateItems($this->plan, [
            ['grant_expense_category_id' => $this->software->id, 'description' => 'Gestionale', 'planned_amount' => 40000],
            ['grant_expense_category_id' => $this->software->id, 'description' => 'Sito', 'planned_amount' => 60000],
        ], $this->admin);
        $item = $this->plan->items()->where('description', 'Gestionale')->sole();

        $this->record(['taxable_amount' => 50000, 'investment_plan_item_id' => $item->id]);

        $this->assertSame(['voce'], array_keys($this->notices()));
        $this->assertSame(10000.0, $this->notices()['voce']['difference']);
    }

    public function test_data_e_cup_fuori_regola_si_dicono_prima(): void
    {
        $this->program->update(['requires_cup_in_invoice' => true]);
        $this->application->update(['submitted_at' => '2026-05-01', 'investment_end_date' => '2026-12-31', 'cup' => 'A11B22000000001']);

        $this->record(['taxable_amount' => 100, 'invoice_date' => '2026-04-21', 'cup' => 'Z99Z99000000009']);
        $this->assertEqualsCanonicalizing(['data:prima', 'codice:CUP'], array_keys($this->notices()));
        $this->assertStringContainsString('10 giorni', $this->notices()['data:prima']['text']);

        $this->record(['taxable_amount' => 100, 'invoice_date' => '2027-01-01', 'cup' => 'A11B22000000001']);
        $this->assertSame(['data:dopo'], array_keys($this->notices()));
        $this->assertSame(0, $this->application->expenses()->count());
    }

    public function test_un_pagamento_oltre_la_fattura_o_senza_cup_avvisa_prima(): void
    {
        $this->program->update(['requires_cup_in_payment_reason' => true]);
        $expense = $this->expense(1000);
        $url = route('grant-applications.expenses.payments.store', [$this->application, $expense]);

        // Oltre la fattura non si salva proprio, nemmeno insistendo.
        $this->actingAs($this->admin)->post($url, ['paid_at' => '2026-06-10', 'amount' => '1.300,00', 'accept_warnings' => true])
            ->assertSessionHas('error', fn (string $text): bool => str_contains($text, '1.220,00') && str_contains($text, '80,00'));

        $this->post($url, ['paid_at' => '2026-06-10', 'amount' => '1.220,00']);
        $this->assertSame(['causale:cup'], array_keys($this->notices()));
        $this->assertSame(0, $expense->payments()->count());

        $this->post($url, ['paid_at' => '2026-06-10', 'amount' => '1.220,00', 'accept_warnings' => true])->assertSessionHas('success');
        $this->assertSame(1, $expense->payments()->count());
    }

    public function test_correggere_una_nota_non_riapre_uno_sforamento_gia_noto(): void
    {
        $expense = $this->expense(250000);
        $url = route('grant-applications.expenses.update', [$this->application, $expense]);

        $this->actingAs($this->admin)->put($url, ['notes' => 'controllata'])->assertSessionMissing('spending_notices');
        $this->assertSame('controllata', $expense->fresh()->notes);

        $this->put($url, ['taxable_amount' => 260000]);
        $this->assertSame(60000.0, $this->notices()['capitolo']['difference']);
        $this->assertSame(250000.0, $expense->fresh()->taxable_amount);
    }

    public function test_le_sei_cifre_per_capitolo(): void
    {
        $contract = Procurement::query()->create([
            'tenant_id' => 'default', 'grant_application_id' => $this->application->id, 'description' => 'Tornio',
            'investment_plan_item_id' => $this->plan->items->firstWhere('description', 'Tornio')->id, 'contract_amount' => 150000,
        ]);
        // Dentro il contratto: non si somma. Senza contratto: conta da sola.
        $paid = $this->expense(50000, extra: ['procurement_id' => $contract->id]);
        $this->expense(30000, $this->software);
        $this->expense(9999, $this->software, ['status' => ExpenseStatus::Scartata]);
        $this->pay($paid, 30500);

        $report = GrantReport::query()->create(['tenant_id' => 'default', 'grant_application_id' => $this->application->id, 'kind' => GrantReport::KIND_INTERIM, 'sequence' => 1, 'reference_date' => '2026-06-30', 'reported_amount' => 25000, 'status' => GrantReport::STATUS_SUBMITTED]);
        $report->expenses()->attach($paid->id, ['reported_amount' => 25000]);

        app(InvestmentPlanService::class)->createVersion($this->application, InvestmentPlanVersion::KIND_ADMITTED, [
            ['grant_expense_category_id' => $this->machines->id, 'description' => 'Tornio', 'planned_amount' => 180000],
            ['grant_expense_category_id' => $this->software->id, 'description' => 'Gestionale', 'planned_amount' => 100000],
        ], $this->admin);

        $summary = app(SpendingSummary::class)->forApplication($this->application->fresh());
        $rows = array_column($summary['categories'], null, 'code');

        $this->assertEquals(['planned' => 180000, 'admitted' => 180000, 'committed' => 150000, 'paid' => 25000, 'reported' => 25000, 'available' => 30000], array_slice($rows['MAC'], 3));
        $this->assertEquals([100000, 30000, 70000], [$rows['SW']['planned'], $rows['SW']['committed'], $rows['SW']['available']]);
        $this->assertEquals([280000, 180000, 100000], [$summary['totals']['planned'], $summary['totals']['committed'], $summary['totals']['available']]);

        // Le fatture superano il contratto: vale il fatturato.
        $this->expense(120000, extra: ['procurement_id' => $contract->id]);
        $rows = array_column(app(SpendingSummary::class)->forApplication($this->application->fresh())['categories'], null, 'code');
        $this->assertEquals([170000, 10000], [$rows['MAC']['committed'], $rows['MAC']['available']]);
    }

    public function test_il_contributo_si_stima_solo_con_una_percentuale_certa(): void
    {
        $this->expense(100000);
        $estimate = fn (): array => $this->actingAs($this->admin)->get(route('grant-applications.expenses.index', $this->application))
            ->viewData('page')['props']['aidEstimate'];

        $this->assertNull($estimate()['confirmed']['amount']);

        $general = $this->program->aidIntensities()->create(['percentage' => 40, 'validation_state' => ValidationState::Validata]);
        $this->program->aidIntensities()->create(['company_size' => 'media', 'percentage' => 30, 'validation_state' => ValidationState::Validata]);
        $this->assertNull($estimate()['confirmed']['reason']);
        $this->assertEquals([40000, 120000], [$estimate()['confirmed']['amount'], $estimate()['planned']['amount']]);

        $this->program->update(['max_aid_amount' => 100000]);
        $this->assertEquals(100000, $estimate()['planned']['amount']);
        $this->assertTrue($estimate()['planned']['capped']);

        $general->update(['validation_state' => ValidationState::DaValidare]);
        $this->assertNull($estimate()['planned']['amount']);
        $this->assertStringContainsString('validata', $estimate()['planned']['reason']);
    }

    public function test_simulare_un_acquisto_mostra_l_effetto_e_non_cambia_niente(): void
    {
        $this->expense(150000);
        $before = [$this->application->expenses()->count(), InvestmentPlanVersion::query()->count(), Procurement::query()->count(), app(SpendingSummary::class)->forApplication($this->application)];
        $item = $this->plan->items->firstWhere('description', 'Tornio');

        $response = $this->actingAs($this->admin)->postJson(route('grant-applications.dossier.purchase.simulate', $this->application), [
            'grant_expense_category_id' => $this->machines->id, 'amount' => '60.000,00',
        ])->assertOk();

        $chapter = $response->json('rows.0');
        $this->assertEquals([200000, 150000, 210000, -10000], [$chapter['limit'], $chapter['before'], $chapter['after'], $chapter['available']]);
        $this->assertSame(['capitolo'], array_column($response->json('notices'), 'key'));

        $this->postJson(route('grant-applications.dossier.purchase.simulate', $this->application), ['investment_plan_item_id' => $item->id, 'amount' => 10])
            ->assertOk()->assertJsonPath('item', 'Tornio')->assertJsonPath('notices', []);

        $this->assertEquals($before, [$this->application->expenses()->count(), InvestmentPlanVersion::query()->count(), Procurement::query()->count(), app(SpendingSummary::class)->forApplication($this->application)]);
        $this->assertSame(0, VariationRequest::query()->count());
    }

    public function test_non_si_simula_sulla_voce_di_un_altra_pratica(): void
    {
        $other = $this->application->replicate()->fill(['code' => 'PRA-2']);
        $other->save();

        $this->actingAs($this->admin)->postJson(route('grant-applications.dossier.purchase.simulate', $other), [
            'investment_plan_item_id' => $this->plan->items->first()->id, 'amount' => 10,
        ])->assertUnprocessable();
    }

    public function test_la_pagina_si_apre_con_stato_problemi_e_prossima_azione(): void
    {
        $this->expense(210000, extra: ['status' => ExpenseStatus::Caricata]);

        $this->actingAs($this->admin)->get(route('grant-applications.expenses.index', $this->application))
            ->assertInertia(fn (Assert $page) => $page
                ->where('spending.totals.available', 90000)
                ->where('overview.problems.0.text', 'Il capitolo «Macchinari» supera il previsto di 10.000,00 €.')
                ->where('overview.next.view', 'spese')
                ->has('overview.state'));
    }

    public function test_di_una_fattura_pagata_in_parte_si_rendiconta_la_quota_se_il_bando_lo_ammette(): void
    {
        $expense = $this->expense(10000);
        $this->pay($expense, 6100);
        $remaining = fn (): float => app(GrantReportService::class)->reportableExpenses($this->application->fresh())->first()['remaining'];

        $this->assertSame(10000.0, $remaining());

        $this->program->update(['partial_payment_reporting' => 'pro_quota']);
        $this->assertSame(5000.0, $remaining());
    }

    public function test_prima_di_chiudere_si_vede_che_cosa_manca(): void
    {
        $this->expense(1000, extra: ['invoice_number' => 'F-77']);
        $this->application->forceFill(['status' => Status::Erogata])->save();
        $url = route('grant-applications.transition', $this->application);

        $this->actingAs($this->admin)->post($url, ['status' => Status::Chiusa->value])->assertSessionHas('error', fn (string $text): bool => str_contains($text, 'F-77'));
        $this->assertSame(Status::Erogata, $this->application->fresh()->status);

        $this->post($url, ['status' => Status::Chiusa->value, 'accept_missing' => true, 'note' => 'Accordo con il cliente']);
        $this->assertSame(Status::Chiusa, $this->application->fresh()->status);

        // Resta scritto che cosa mancava, accanto alla nota di chi ha chiuso.
        $note = (string) $this->application->statusHistory()->where('to_status', Status::Chiusa->value)->sole()->note;
        $this->assertStringContainsString('Accordo con il cliente', $note);
        $this->assertStringContainsString('F-77', $note);
        $this->assertStringContainsString('F-77', (string) json_encode(AuditLog::query()->where('action', AuditAction::GrantApplicationStatusChanged->value)->latest('id')->firstOrFail()->meta));
    }
}
