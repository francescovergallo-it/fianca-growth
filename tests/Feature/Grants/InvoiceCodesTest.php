<?php

namespace Tests\Feature\Grants;

use App\Enums\ExpenseStatus;
use App\Models\Alert;
use App\Models\Client;
use App\Models\ClientNotification;
use App\Models\Expense;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\User;
use App\Services\Alerts\AlertEngine;
use App\Services\Grants\GrantApplicationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * CUP, CIG e scadenza in fattura.
 */
class InvoiceCodesTest extends TestCase
{
    use RefreshDatabase;

    private const CUP = 'B59J21000510007';

    private User $admin;

    private Client $client;

    private GrantProgram $program;

    private GrantApplication $practice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');

        $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
        $this->client = Client::query()->create(['tenant_id' => 'default', 'company_name' => 'Alfa', 'company_size' => 'micro']);
        $this->program = GrantProgram::factory()->create();
        $this->practice = app(GrantApplicationService::class)->create([
            'client_id' => $this->client->id, 'grant_program_id' => $this->program->id, 'cup' => self::CUP, 'requires_cup_in_invoice' => true,
        ], $this->admin);
    }

    private function xml(string $general = '', string $description = 'Macchinario', string $payment = ''): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('fattura.xml', <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<FatturaElettronica><FatturaElettronicaHeader><CedentePrestatore><DatiAnagrafici>
<IdFiscaleIVA><IdPaese>IT</IdPaese><IdCodice>01234567890</IdCodice></IdFiscaleIVA>
<Anagrafica><Denominazione>Fornitore di prova</Denominazione></Anagrafica></DatiAnagrafici></CedentePrestatore></FatturaElettronicaHeader>
<FatturaElettronicaBody><DatiGenerali><DatiGeneraliDocumento><TipoDocumento>TD01</TipoDocumento><Divisa>EUR</Divisa><Data>2026-11-10</Data><Numero>12</Numero></DatiGeneraliDocumento>{$general}</DatiGenerali>
<DatiBeniServizi><DettaglioLinee><NumeroLinea>1</NumeroLinea><Descrizione>{$description}</Descrizione><PrezzoTotale>100.00</PrezzoTotale></DettaglioLinee>
<DatiRiepilogo><ImponibileImporto>100.00</ImponibileImporto><Imposta>22.00</Imposta></DatiRiepilogo></DatiBeniServizi>{$payment}</FatturaElettronicaBody></FatturaElettronica>
XML);
    }

    private function import(UploadedFile $file, string $flash): Expense
    {
        $this->actingAs($this->admin)
            ->post(route('grant-applications.expenses.import', $this->practice), ['file' => $file])
            ->assertSessionHas($flash);

        return Expense::query()->latest('id')->firstOrFail();
    }

    private function alerts(): int
    {
        app(AlertEngine::class)->refreshAll();

        return Alert::query()->where('type', 'invoice_codes')->open()->count();
    }

    public function test_legge_cup_cig_e_scadenza_dal_file_elettronico(): void
    {
        $expense = $this->import($this->xml(
            '<DatiContratto><CodiceCUP>'.self::CUP.'</CodiceCUP><CodiceCIG>Z1A2B3C4D5</CodiceCIG></DatiContratto>',
            payment: '<DatiPagamento><DettaglioPagamento><DataScadenzaPagamento>2026-12-10</DataScadenzaPagamento></DettaglioPagamento><DettaglioPagamento><DataScadenzaPagamento>2027-01-10</DataScadenzaPagamento></DettaglioPagamento></DatiPagamento>',
        ), 'success');

        $this->assertSame(self::CUP, $expense->cup);
        $this->assertSame('Z1A2B3C4D5', $expense->cig);
        $this->assertSame('2027-01-10', $expense->due_date->toDateString());
        $this->assertSame(0, $this->alerts());

        // Il fornitore l'ha scritto nella descrizione: vale lo stesso.
        $inText = $this->import($this->xml(description: 'Pressa piegatrice - CUP: '.self::CUP), 'success');
        $this->assertSame(self::CUP, $inText->cup);
    }

    public function test_senza_cup_avvisa_solo_se_la_pratica_lo_chiede(): void
    {
        $expense = $this->import($this->xml(), 'warning');
        $this->assertSame(1, $this->alerts());
        $this->assertSame(1, $this->alerts(), 'un avviso solo, anche il giorno dopo');
        $this->assertNull(Alert::query()->where('type', 'invoice_codes')->value('client_message'));

        // Il controllo non tocca la spesa: né confermata, né scartata.
        $this->assertSame(ExpenseStatus::Caricata, $expense->refresh()->status);

        foreach ([null, false] as $notRequired) {
            $this->practice->update(['requires_cup_in_invoice' => $notRequired]);
            $this->assertSame(0, $this->alerts());
        }

        // Il bando non conta più: vale quello che è scritto sulla pratica.
        $this->program->update(['requires_cup_in_invoice' => true, 'requires_cig' => true]);
        $this->assertSame(0, $this->alerts());

        $this->practice->update(['requires_cig' => true]);
        $this->assertSame(1, $this->alerts());
    }

    public function test_dove_vanno_cup_e_cig_si_decide_sulla_pratica(): void
    {
        $data = ['client_id' => $this->client->id, 'grant_program_id' => $this->program->id];
        $this->actingAs($this->admin)
            ->put(route('grant-applications.update', $this->practice), $data + ['requires_cup_in_invoice' => '0', 'requires_cup_in_payment_reason' => '1', 'requires_cig' => ''])
            ->assertSessionHasNoErrors();

        $this->get(route('grant-applications.show', $this->practice))->assertInertia(fn (AssertableInertia $p) => $p
            ->where('application.requires_cup_in_invoice', false)
            ->where('application.requires_cup_in_payment_reason', true)
            ->where('application.requires_cig', null));

        $this->put(route('grant-applications.update', $this->practice), $data + ['requires_cig' => 'forse'])->assertSessionHasErrors('requires_cig');
    }

    public function test_le_pratiche_aperte_ricevono_le_risposte_del_loro_bando(): void
    {
        $migration = require database_path('migrations/2027_01_12_100000_move_cup_and_cig_rules_to_grant_applications.php');
        $silent = GrantProgram::factory()->create();
        $other = app(GrantApplicationService::class)->create(['client_id' => $this->client->id, 'grant_program_id' => $silent->id], $this->admin);
        $this->program->update(['requires_cup_in_payment_reason' => true, 'requires_cig' => false]);

        $migration->down();
        $migration->up();

        $practice = $this->practice->fresh();
        $this->assertTrue($practice->requires_cup_in_payment_reason);
        $this->assertFalse($practice->requires_cig);
        $this->assertNull($practice->requires_cup_in_invoice);
        $this->assertNull($other->fresh()->requires_cup_in_payment_reason);
        $this->assertTrue($this->program->fresh()->requires_cup_in_payment_reason, 'sul bando non si cancella niente');
    }

    public function test_un_cup_diverso_si_segnala_e_si_corregge_a_mano(): void
    {
        $expense = $this->import($this->xml('<DatiContratto><CodiceCUP>C11B21000000001</CodiceCUP></DatiContratto>'), 'warning');
        $page = fn (int $problems) => $this->get(route('grant-applications.expenses.index', $this->practice))
            ->assertInertia(fn (AssertableInertia $p) => $p->has('expenses.0.code_problems', $problems));
        $page(1);

        // Scritto con gli spazi è lo stesso codice, e la conferma già data resta.
        $expense->update(['status' => ExpenseStatus::Confermata]);
        $this->put(route('grant-applications.expenses.update', [$this->practice, $expense]), ['cup' => 'b59j 21000510007'])->assertSessionHas('success');
        $page(0);
        $this->assertSame(ExpenseStatus::Confermata, $expense->refresh()->status);
    }

    public function test_il_cliente_si_avvisa_solo_se_lo_decide_l_operatore(): void
    {
        $customer = User::factory()->create(['role' => 'client', 'client_id' => $this->client->id, 'must_change_password' => false]);
        $expense = $this->import($this->xml(), 'warning');
        $this->alerts();
        $this->assertSame(0, ClientNotification::query()->count());

        $url = route('grant-applications.expenses.notify-codes', [$this->practice, $expense]);
        $this->actingAs($customer)->post($url, ['notice' => 'platform'])->assertForbidden();

        $this->actingAs($this->admin)->post($url, ['notice' => 'platform'])->assertSessionHas('success');
        $notice = ClientNotification::query()->sole();
        $this->assertStringContainsString('manca il CUP', $notice->body);
        $this->assertNotNull($notice->digested_at, 'solo in piattaforma: niente email');
        $this->assertNotNull($expense->refresh()->codes_notified_at);

        $this->post($url, ['notice' => 'platform'])->assertSessionHas('error');
        $this->assertSame(1, ClientNotification::query()->count());

        $second = $this->import($this->xml(), 'warning');
        $this->post(route('grant-applications.expenses.notify-codes', [$this->practice, $second]), ['notice' => 'platform_email'])->assertSessionHas('success');
        $this->assertNull(ClientNotification::query()->latest('id')->firstOrFail()->digested_at, 'entra nel riepilogo email');
    }
}
