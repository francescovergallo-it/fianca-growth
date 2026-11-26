<?php

namespace Tests\Feature\Grants;

use App\Enums\AidScheme;
use App\Models\Client;
use App\Models\ClientStateAid;
use App\Models\User;
use App\Services\Grants\CompanyProfileService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Il periodo del de minimis non è lo stesso per tutti i settori.
 *
 * Validato il 26/11/2026: generale, agricoltura e SIEG si contano su **tre
 * anni mobili** a ritroso dalla data della nuova concessione; pesca e
 * acquacoltura su **tre esercizi finanziari dell'impresa** (Reg. UE 717/2014
 * art. 3 par. 2).
 *
 * La differenza non è accademica, e il verso che fa danno è uno solo: un aiuto
 * di 38 mesi fa, che il conteggio mobile ha già dimenticato, può essere ancora
 * dentro il terzo esercizio. Lì la capienza dichiarata non esiste, l'aiuto si
 * chiede, si ottiene, e si restituisce.
 */
class DeMinimisPeriodTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        User::factory()->admin()->create();

        // Riferimento fisso: un periodo calcolato su «oggi» renderebbe questi
        // test veri in novembre e falsi in gennaio.
        Carbon::setTestNow('2026-11-26');

        $this->client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Pescheria Esempio S.r.l.',
            'company_size' => 'micro',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function aiuto(string $data, float $importo, string $settore): ClientStateAid
    {
        return ClientStateAid::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'authority' => 'Ente di prova',
            'measure_name' => 'Misura di prova',
            'aid_scheme' => AidScheme::DeMinimis,
            'de_minimis_sector' => $settore,
            'amount' => $importo,
            'granted_at' => $data,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function stato(string $settore): array
    {
        return app(CompanyProfileService::class)
            ->deMinimisStatus($this->client)[$settore];
    }

    // ------------------------------------------------------------------
    // I settori a periodo mobile
    // ------------------------------------------------------------------

    public function test_il_generale_resta_a_trentasei_mesi_mobili(): void
    {
        $stato = $this->stato('general');

        $this->assertSame('rolling', $stato['period_mode']);
        $this->assertSame(36, $stato['period_months']);
        $this->assertSame('2023-11-26', $stato['period_from']);
        $this->assertStringContainsString('Periodo mobile', $stato['period_note']);
    }

    public function test_un_aiuto_oltre_i_trentasei_mesi_non_consuma_il_generale(): void
    {
        $this->aiuto('2023-11-25', 100000, 'general');

        $this->assertSame(0.0, $this->stato('general')['used']);
    }

    // ------------------------------------------------------------------
    // La pesca: tre esercizi finanziari
    // ------------------------------------------------------------------

    public function test_la_pesca_si_conta_a_esercizi_finanziari(): void
    {
        $stato = $this->stato('fishery');

        /*
         * Chiusura non dichiarata: si assume il 31/12, quindi l'esercizio in
         * corso è il 2026 e i tre esercizi partono dal 01/01/2024.
         */
        $this->assertSame('fiscal_years', $stato['period_mode']);
        $this->assertNull($stato['period_months']);
        $this->assertSame('2024-01-01', $stato['period_from']);
        $this->assertStringContainsString('esercizi finanziari', $stato['period_note']);
    }

    public function test_la_chiusura_assunta_viene_dichiarata(): void
    {
        /*
         * L'assunzione si dice. Una chiusura diversa sposta la finestra di
         * mesi, e un residuo calcolato sulla finestra sbagliata è un numero
         * che nessuno mette in dubbio.
         */
        $this->assertStringContainsString('ASSUNTA al 31/12', $this->stato('fishery')['period_note']);
    }

    public function test_la_chiusura_dichiarata_sposta_la_finestra(): void
    {
        // Esercizio al 30 giugno: al 26/11/2026 siamo nell'esercizio aperto il
        // 01/07/2026, quindi i tre esercizi partono dal 01/07/2024.
        $this->client->update([
            'fiscal_year_end_month' => 6,
            'fiscal_year_end_day' => 30,
        ]);

        $stato = $this->stato('fishery');

        $this->assertSame('2024-07-01', $stato['period_from']);
        $this->assertStringNotContainsString('ASSUNTA', $stato['period_note']);
        $this->assertStringContainsString('30/06', $stato['period_note']);
    }

    public function test_un_aiuto_dimenticato_dal_conteggio_mobile_resta_nel_terzo_esercizio(): void
    {
        $this->client->update([
            'fiscal_year_end_month' => 6,
            'fiscal_year_end_day' => 30,
        ]);

        /*
         * Il caso che costava la revoca.
         *
         * 01/08/2024: sono 39 mesi prima del riferimento, quindi il conteggio
         * mobile l'avrebbe già scartato. Ma l'esercizio 2024/2025 è iniziato
         * il 01/07/2024, e tre esercizi dopo siamo ancora dentro: quell'aiuto
         * consuma plafond.
         */
        $this->aiuto('2024-08-01', 30000, 'fishery');

        $stato = $this->stato('fishery');

        $this->assertSame(30000.0, $stato['used']);
        $this->assertSame(1, $stato['aid_count']);
    }

    public function test_un_aiuto_del_quarto_esercizio_non_consuma(): void
    {
        $this->client->update([
            'fiscal_year_end_month' => 6,
            'fiscal_year_end_day' => 30,
        ]);

        // 30/06/2024: ultimo giorno del quarto esercizio a ritroso, fuori.
        $this->aiuto('2024-06-30', 30000, 'fishery');

        $this->assertSame(0.0, $this->stato('fishery')['used']);
    }

    public function test_ogni_settore_guarda_la_propria_finestra(): void
    {
        $this->client->update([
            'fiscal_year_end_month' => 6,
            'fiscal_year_end_day' => 30,
        ]);

        // Dentro i 36 mesi mobili, fuori dai tre esercizi della pesca.
        $this->aiuto('2024-02-01', 20000, 'fishery');
        $this->aiuto('2024-02-01', 20000, 'general');

        /*
         * La query prende la finestra più larga per non interrogare due volte
         * lo stesso registro: senza il secondo taglio per settore, l'aiuto
         * ittico di febbraio avrebbe consumato il plafond della pesca perché
         * rientrava nei 36 mesi di un altro settore.
         */
        $this->assertSame(0.0, $this->stato('fishery')['used']);
        $this->assertSame(20000.0, $this->stato('general')['used']);
    }

    public function test_l_aiuto_concesso_oggi_consuma_subito(): void
    {
        $this->aiuto('2026-11-26', 10000, 'fishery');

        // Per una verifica che si fa poco prima di presentare una domanda,
        // oggi è esattamente il giorno sbagliato in cui essere in errore.
        $this->assertSame(10000.0, $this->stato('fishery')['used']);
    }

    public function test_il_messaggio_di_capienza_dice_il_periodo_giusto(): void
    {
        $this->aiuto('2025-01-10', 39000, 'fishery');

        $esito = app(CompanyProfileService::class)
            ->checkDeMinimisHeadroom($this->client, 5000, 'fishery');

        /*
         * Prima qui si leggeva «su 0 mesi», perché per la pesca
         * `period_months` è nullo e il messaggio lo stampava con %d. Un numero
         * sbagliato che sembra un dettaglio è quello che nessuno verifica.
         */
        $this->assertTrue($esito['exceeds']);
        $this->assertStringContainsString('esercizi finanziari', $esito['message']);
        $this->assertStringNotContainsString('0 mesi', $esito['message']);
    }
}
