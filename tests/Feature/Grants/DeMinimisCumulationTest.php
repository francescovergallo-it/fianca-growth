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
 * Il cumulo dei plafond de minimis, validato da Serena il 26/11/2026.
 *
 * Gli aiuti agricoli e ittici **consumano anche il plafond generale**: il loro
 * massimale di settore è un sotto-limite dentro i 300.000, non un plafond
 * parallelo (Reg. UE 2023/2831 art. 5; Reg. 1408/2013; Reg. 717/2014).
 *
 * Prima di questa correzione i contatori erano separati, e il caso che segue
 * passava in silenzio: 50.000 agricoli più 280.000 generali risultavano
 * capienti su entrambi i contatori, con il tetto comune sfondato di 30.000.
 * È l'errore che si scopre al diniego.
 *
 * Il SIEG **non** confluisce: sommarlo darebbe una capienza più bassa del vero
 * e farebbe rinunciare a domande legittime.
 */
class DeMinimisCumulationTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->admin = User::factory()->admin()->create();

        $this->client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Azienda Agricola Alfa',
            'company_size' => 'micro',
        ]);
    }

    private function aiuto(string $settore, float $importo, int $giorniFa = 30): ClientStateAid
    {
        return ClientStateAid::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'authority' => 'Regione',
            'measure_name' => 'Misura '.$settore,
            'aid_scheme' => AidScheme::DeMinimis,
            'de_minimis_sector' => $settore,
            'amount' => $importo,
            'granted_at' => Carbon::today()->subDays($giorniFa),
            'source' => ClientStateAid::SOURCE_MANUAL ?? 'manual',
        ]);
    }

    private function stato(): array
    {
        return app(CompanyProfileService::class)->deMinimisStatus($this->client);
    }

    // ------------------------------------------------------------------

    public function test_l_agricolo_consuma_anche_il_generale(): void
    {
        $this->aiuto('agriculture', 50000);

        $stato = $this->stato();

        // Il sotto-limite di settore è pieno.
        $this->assertEqualsWithDelta(50000.0, $stato['agriculture']['used'], 0.01);

        /*
         * E il tetto comune ne risente: senza questa riga, «rimangono
         * 300.000» sul generale sarebbe falso.
         */
        $this->assertSame('general', $stato['agriculture']['cumulates_into']);
        $this->assertEqualsWithDelta(50000.0, (float) $stato['general']['consumed_by_other_sectors'], 0.01);
        $this->assertEqualsWithDelta(250000.0, (float) $stato['general']['combined']['remaining'], 0.01);
    }

    public function test_il_caso_che_prima_passava_in_silenzio(): void
    {
        // 50.000 agricoli + 280.000 generali: prima entrambi i contatori
        // dicevano «ci sta», e il tetto comune era sfondato di 30.000.
        $this->aiuto('agriculture', 50000);
        $this->aiuto('general', 280000);

        $stato = $this->stato();

        // Ciascun contatore, da solo, non sfora.
        $this->assertFalse($stato['agriculture']['exceeded']);
        $this->assertFalse($stato['general']['exceeded']);

        // Il tetto comune sì, e di 30.000.
        $this->assertTrue($stato['agriculture']['combined']['exceeded']);
        $this->assertEqualsWithDelta(330000.0, (float) $stato['agriculture']['combined']['used'], 0.01);
        $this->assertEqualsWithDelta(0.0, (float) $stato['agriculture']['combined']['remaining'], 0.01);
    }

    public function test_agricolo_e_pesca_confluiscono_nello_stesso_tetto(): void
    {
        $this->aiuto('agriculture', 50000);
        $this->aiuto('fishery', 40000);
        $this->aiuto('general', 100000);

        $stato = $this->stato();

        // 50 + 40 + 100 = 190.000 sul tetto comune da 300.000.
        $this->assertEqualsWithDelta(190000.0, (float) $stato['agriculture']['combined']['used'], 0.01);
        $this->assertEqualsWithDelta(190000.0, (float) $stato['fishery']['combined']['used'], 0.01);
        $this->assertEqualsWithDelta(110000.0, (float) $stato['general']['combined']['remaining'], 0.01);
    }

    public function test_il_sieg_non_confluisce(): void
    {
        $this->aiuto('sgei', 700000);
        $this->aiuto('general', 100000);

        $stato = $this->stato();

        /*
         * Il SIEG è cumulabile per intero: sommarlo al generale darebbe una
         * capienza più bassa del vero e farebbe rinunciare a domande
         * legittime.
         */
        $this->assertNull($stato['sgei']['cumulates_into']);
        $this->assertNull($stato['sgei']['combined']);
        $this->assertEqualsWithDelta(0.0, (float) $stato['general']['consumed_by_other_sectors'], 0.01);
        $this->assertNull($stato['general']['combined']);
    }

    // ------------------------------------------------------------------
    // Il controllo prima di presentare
    // ------------------------------------------------------------------

    public function test_ci_sta_nel_settore_e_sfonda_il_tetto_comune(): void
    {
        // Generale quasi pieno, agricolo vuoto.
        $this->aiuto('general', 290000);

        $esito = app(CompanyProfileService::class)
            ->checkDeMinimisHeadroom($this->client, 20000, 'agriculture');

        // Nel sotto-limite agricolo da 50.000 ci starebbe.
        $this->assertFalse($esito['exceeds_sector']);

        // Ma il tetto comune no: 290.000 + 20.000 = 310.000 su 300.000.
        $this->assertTrue($esito['exceeds_combined']);
        $this->assertTrue($esito['exceeds']);
        $this->assertEqualsWithDelta(10000.0, (float) $esito['combined']['overflow'], 0.01);

        // E il messaggio lo dice in parole, non solo con un flag.
        $this->assertStringContainsString('ci sta', $esito['message']);
        $this->assertStringContainsString('consumano anche il plafond', $esito['message']);
    }

    public function test_quando_sfondano_entrambi_si_dicono_entrambi(): void
    {
        $this->aiuto('general', 290000);
        $this->aiuto('agriculture', 45000);

        $esito = app(CompanyProfileService::class)
            ->checkDeMinimisHeadroom($this->client, 20000, 'agriculture');

        $this->assertTrue($esito['exceeds_sector']);
        $this->assertTrue($esito['exceeds_combined']);
        $this->assertStringContainsString('SIA', $esito['message']);
    }

    public function test_quando_ci_sta_si_dicono_entrambi_i_residui(): void
    {
        $this->aiuto('general', 100000);

        $esito = app(CompanyProfileService::class)
            ->checkDeMinimisHeadroom($this->client, 10000, 'agriculture');

        $this->assertFalse($esito['exceeds']);

        /*
         * Due residui, non uno: sapere che restano 40.000 di agricolo senza
         * sapere che sul comune restano 190.000 non basta a decidere.
         */
        $this->assertStringContainsString('di settore', $esito['message']);
        $this->assertStringContainsString('plafond comune', $esito['message']);
        $this->assertEqualsWithDelta(190000.0, (float) $esito['combined']['ceiling'] - (float) $esito['combined']['projected'], 0.01);
    }

    public function test_sul_generale_il_controllo_resta_quello_di_prima(): void
    {
        $this->aiuto('general', 290000);

        $esito = app(CompanyProfileService::class)
            ->checkDeMinimisHeadroom($this->client, 20000, 'general');

        $this->assertTrue($esito['exceeds_sector']);

        // Nessun aiuto agricolo o ittico: niente tetto comune da dichiarare.
        $this->assertNull($esito['combined']);
    }
}
