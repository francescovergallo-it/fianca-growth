<?php

namespace Tests\Feature\Grants;

use App\Enums\CompanySizeClass;
use App\Models\Client;
use App\Models\ClientFinancial;
use App\Models\User;
use App\Services\Grants\CompanyProfileService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * La regola dei due esercizi consecutivi, validata il 26/11/2026.
 *
 * Allegato I Reg. UE 651/2014 art. 4 par. 2: la qualifica di micro, piccola o
 * media si acquisisce o si perde **solo** se le soglie sono superate, o
 * rientrate, per due esercizi contabili consecutivi.
 *
 * Il sistema guardava il solo ultimo bilancio, e sbagliava in due direzioni:
 *
 * - un'azienda cresciuta in un anno risultava già di classe superiore, si
 *   presentava con l'intensità di aiuto più bassa e ci perdeva;
 * - una appena rientrata sotto le soglie risultava PMI quando non lo era
 *   ancora, e quella domanda cade in istruttoria.
 *
 * La correzione **non cambia la classe**: la dichiara consolidata o no. Il
 * cambio per operazioni sulla proprietà è immediato per norma, e il sistema
 * non può sapere se c'è stata: perciò informa invece di decidere.
 */
class CompanySizeConsolidationTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        User::factory()->admin()->create();

        $this->client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Alfa S.r.l.',
            'company_size' => 'micro',
        ]);
    }

    private function esercizio(int $anno, float $ula, float $fatturato, float $attivo): ClientFinancial
    {
        return ClientFinancial::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'year' => $anno,
            'employees_ula' => $ula,
            'revenue' => $fatturato,
            'balance_sheet_total' => $attivo,
            'source' => 'manual',
            'confirmed_at' => Carbon::now(),
        ]);
    }

    private function calcola(): ?array
    {
        return app(CompanyProfileService::class)->computeCompanySize($this->client);
    }

    // ------------------------------------------------------------------

    public function test_con_un_solo_esercizio_la_classe_non_e_consolidata(): void
    {
        $this->esercizio(2025, 5, 800000, 700000);

        $esito = $this->calcola();

        $this->assertSame(CompanySizeClass::Micro, $esito['class']);

        /*
         * Un solo bilancio non è un errore — le imprese nuove non ne hanno —
         * ma chi legge «micro» non immagina che manchi metà della verifica.
         */
        $this->assertFalse($esito['consolidation']['confirmed']);
        $this->assertSame(1, $esito['consolidation']['years_available']);
        $this->assertStringContainsString('DUE esercizi', $esito['consolidation']['reason']);
    }

    public function test_due_esercizi_nella_stessa_classe_consolidano(): void
    {
        $this->esercizio(2024, 4, 700000, 600000);
        $this->esercizio(2025, 5, 800000, 700000);

        $esito = $this->calcola();

        $this->assertSame(CompanySizeClass::Micro, $esito['class']);
        $this->assertTrue($esito['consolidation']['confirmed']);
        $this->assertSame([2025, 2024], $esito['consolidation']['years']);
    }

    public function test_una_crescita_di_un_anno_non_consolida_il_cambio(): void
    {
        // 2024 micro, 2025 piccola: il cambio NON è ancora effettivo.
        $this->esercizio(2024, 8, 1500000, 1400000);
        $this->esercizio(2025, 30, 6000000, 5000000);

        $esito = $this->calcola();

        // La classe calcolata resta quella dell'ultimo esercizio...
        $this->assertSame(CompanySizeClass::Piccola, $esito['class']);

        /*
         * ...ma non è consolidata, e si dice qual era prima. Dato per fatto,
         * si presenta una domanda con l'intensità di aiuto sbagliata.
         */
        $this->assertFalse($esito['consolidation']['confirmed']);
        $this->assertSame('micro', $esito['consolidation']['previous_class']);
        $this->assertStringContainsString('NON è', $esito['consolidation']['reason']);
        $this->assertStringContainsString('vale la classe precedente', $esito['consolidation']['reason']);
    }

    public function test_si_dice_che_le_operazioni_sulla_proprieta_sono_un_eccezione(): void
    {
        $this->esercizio(2024, 8, 1500000, 1400000);
        $this->esercizio(2025, 30, 6000000, 5000000);

        $motivo = $this->calcola()['consolidation']['reason'];

        /*
         * Per fusione, acquisizione o ingresso in un gruppo il cambio è
         * immediato: il sistema non sa se c'è stata, quindi lo dice a chi sa.
         */
        $this->assertStringContainsString('fusione', $motivo);
        $this->assertStringContainsString('immediato', $motivo);
    }

    public function test_anche_il_rientro_sotto_le_soglie_aspetta_il_secondo_esercizio(): void
    {
        // 2024 piccola, 2025 micro: non è ancora tornata micro.
        $this->esercizio(2024, 30, 6000000, 5000000);
        $this->esercizio(2025, 6, 900000, 800000);

        $esito = $this->calcola();

        $this->assertSame(CompanySizeClass::Micro, $esito['class']);
        $this->assertFalse($esito['consolidation']['confirmed']);
        $this->assertSame('piccola', $esito['consolidation']['previous_class']);
    }

    public function test_dieci_ula_sono_gia_piccola_non_micro(): void
    {
        /*
         * «Meno di 10», non «fino a 10»: con 10,00 ULA l'impresa è piccola.
         * La soglia era già implementata così; il test la fissa, perché
         * leggendo «max_employees_ula: 10» verrebbe naturale cambiarla in
         * `<=` — e sarebbe una classe sbagliata su ogni azienda da 10 ULA.
         */
        $this->esercizio(2024, 10, 900000, 800000);
        $this->esercizio(2025, 10, 900000, 800000);

        $esito = $this->calcola();

        $this->assertSame(CompanySizeClass::Piccola, $esito['class']);
        $this->assertTrue($esito['consolidation']['confirmed']);
    }

    public function test_grande_solo_se_supera_entrambe_le_soglie_finanziarie(): void
    {
        /*
         * Fra fatturato e attivo basta rispettarne UNO per restare PMI: con
         * 60 milioni di fatturato ma 20 di attivo l'impresa è media, non
         * grande (Allegato I art. 2; validato il 26/11/2026).
         */
        $this->esercizio(2024, 200, 60000000, 20000000);
        $this->esercizio(2025, 200, 60000000, 20000000);

        $this->assertSame(CompanySizeClass::Media, $this->calcola()['class']);
    }

    public function test_superando_entrambe_le_soglie_e_grande(): void
    {
        $this->esercizio(2024, 200, 60000000, 50000000);
        $this->esercizio(2025, 200, 60000000, 50000000);

        $esito = $this->calcola();

        $this->assertSame(CompanySizeClass::Grande, $esito['class']);

        // Anche «grande» dichiara il consolidamento: perdere la qualifica di
        // PMI segue la stessa regola dei due esercizi.
        $this->assertTrue($esito['consolidation']['confirmed']);
    }

    public function test_duecentocinquanta_ula_bastano_a_fare_grande(): void
    {
        // ULA >= 250 da solo basta, qualunque sia il dato finanziario.
        $this->esercizio(2024, 250, 1000000, 1000000);
        $this->esercizio(2025, 250, 1000000, 1000000);

        $this->assertSame(CompanySizeClass::Grande, $this->calcola()['class']);
    }
}
