<?php

namespace Tests\Feature\Grants;

use App\Enums\AidScheme;
use App\Models\Client;
use App\Models\ClientParticipation;
use App\Models\ClientStateAid;
use App\Models\User;
use App\Services\Grants\CompanyAggregationService;
use App\Services\Grants\CompanyProfileService;
use App\Services\Tenancy\TenantRuntime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Il plafond de minimis si conta sull'impresa unica.
 *
 * Validato il 26/11/2026: comprende le imprese legate da una delle quattro
 * relazioni di **controllo**, in modo **transitivo**, e **non** le associate
 * (Reg. UE 2023/2831 art. 2 par. 2).
 *
 * Il verso dell'errore, qui, non perdona. Contando solo il singolo cliente il
 * consumo risulta più BASSO del vero: la piattaforma dichiara capienza che non
 * c'è, l'aiuto si chiede e si ottiene, e il superamento emerge dopo — a revoca
 * con interessi, perché il RNA il plafond lo calcola a livello di impresa
 * unica. Sovrastimare il consumo fa perdere un'occasione; sottostimarlo fa
 * restituire i soldi.
 */
class SingleUndertakingTest extends TestCase
{
    use RefreshDatabase;

    private Client $nostro;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        User::factory()->admin()->create();

        $this->nostro = $this->azienda('Capogruppo S.r.l.');
    }

    private function azienda(string $nome): Client
    {
        return Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => $nome,
            'company_size' => 'micro',
        ]);
    }

    private function aiuto(Client $client, float $importo, string $settore = 'general'): ClientStateAid
    {
        return ClientStateAid::query()->create([
            'tenant_id' => 'default',
            'client_id' => $client->id,
            'authority' => 'Ente di prova',
            'measure_name' => 'Misura di prova',
            'aid_scheme' => AidScheme::DeMinimis,
            'de_minimis_sector' => $settore,
            'amount' => $importo,
            'granted_at' => Carbon::today()->subMonths(6),
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function lega(Client $proprietaria, Client|string $posseduta, float $percentuale, array $extra = []): ClientParticipation
    {
        return ClientParticipation::query()->create(array_merge([
            'tenant_id' => 'default',
            'owner_client_id' => $proprietaria->id,
            'direction' => ClientParticipation::DIRECTION_OUT,
            'participated_client_id' => $posseduta instanceof Client ? $posseduta->id : null,
            'participated_name' => $posseduta instanceof Client ? $posseduta->company_name : $posseduta,
            'ownership_percent' => $percentuale,
            'source' => ClientParticipation::SOURCE_MANUAL,
        ], $extra));
    }

    /**
     * @return array<string, mixed>
     */
    private function gruppo(?Client $client = null): array
    {
        return app(CompanyAggregationService::class)->singleUndertaking($client ?? $this->nostro);
    }

    /**
     * @return array<string, mixed>
     */
    private function plafond(?Client $client = null): array
    {
        return app(CompanyProfileService::class)
            ->deMinimisStatus($client ?? $this->nostro)['general'];
    }

    // ------------------------------------------------------------------
    // Il perimetro
    // ------------------------------------------------------------------

    public function test_da_sola_l_impresa_e_la_propria_impresa_unica(): void
    {
        $gruppo = $this->gruppo();

        $this->assertSame([$this->nostro->id], $gruppo['client_ids']);
        file_put_contents(
            'C:/Users/User/AppData/Local/Temp/claude/954e26d772cd9904/1cab8319-5a90-4e14-9980-bf8a370bde31/scratchpad/diag.json',
            json_encode([
                'gruppo' => $gruppo,
                'enforced' => config('fianca.tenancy_enforced'),
                'righe' => ClientParticipation::withoutTenancy()->get(['id', 'tenant_id', 'owner_client_id', 'participated_client_id'])->toArray(),
            ])
        );
        $this->assertFalse($gruppo['is_group']);
        $this->assertTrue($gruppo['complete']);
    }

    public function test_le_collegate_entrano_nell_impresa_unica(): void
    {
        $controllata = $this->azienda('Controllata S.r.l.');
        $this->lega($this->nostro, $controllata, 70);

        $gruppo = $this->gruppo();

        $this->assertTrue($gruppo['is_group']);
        $this->assertSame(2, $gruppo['members']);
        $this->assertContains($controllata->id, $gruppo['client_ids']);
    }

    public function test_le_associate_non_entrano_nell_impresa_unica(): void
    {
        $associata = $this->azienda('Associata S.r.l.');
        $this->lega($this->nostro, $associata, 30);

        $this->aiuto($associata, 200000);

        /*
         * Nel dimensionamento l'associata pesa pro quota; nel plafond non pesa
         * affatto. Confondere i due perimetri avrebbe tolto capienza vera a
         * un'azienda che ce l'ha.
         */
        $this->assertFalse($this->gruppo()['is_group']);
        $this->assertSame(0.0, $this->plafond()['used']);
    }

    public function test_il_perimetro_e_transitivo(): void
    {
        $figlia = $this->azienda('Figlia S.r.l.');
        $nipote = $this->azienda('Nipote S.r.l.');

        $this->lega($this->nostro, $figlia, 100);
        $this->lega($figlia, $nipote, 60);

        $gruppo = $this->gruppo();

        /*
         * Fra capogruppo e nipote non c'è nessun rapporto diretto, ma sono la
         * stessa impresa unica: se A controlla B e B controlla C, il plafond è
         * uno solo.
         */
        $this->assertSame(3, $gruppo['members']);
        $this->assertContains($nipote->id, $gruppo['client_ids']);
    }

    public function test_il_verso_non_conta(): void
    {
        $madre = $this->azienda('Madre S.p.A.');

        // La riga è scritta dalla madre: «io possiedo il nostro cliente».
        $this->lega($madre, $this->nostro, 80);

        $gruppo = $this->gruppo();

        /*
         * Che sia il cliente a controllare o a essere controllato, il plafond
         * è lo stesso. Guardando le sole righe del cliente questo caso
         * sarebbe risultato «impresa autonoma».
         */
        $this->assertSame(2, $gruppo['members']);
        $this->assertContains($madre->id, $gruppo['client_ids']);
    }

    public function test_il_controllo_di_fatto_fa_impresa_unica(): void
    {
        $controllata = $this->azienda('Controllata di Fatto S.r.l.');
        $this->lega($this->nostro, $controllata, 20, ['has_control' => true]);

        $this->assertSame(2, $this->gruppo()['members']);
    }

    public function test_le_partecipazioni_circolari_non_bloccano_il_calcolo(): void
    {
        $altra = $this->azienda('Incrociata S.r.l.');

        $this->lega($this->nostro, $altra, 60);
        $this->lega($altra, $this->nostro, 55);

        $this->assertSame(2, $this->gruppo()['members']);
    }

    // ------------------------------------------------------------------
    // Il conteggio
    // ------------------------------------------------------------------

    public function test_gli_aiuti_delle_collegate_consumano_il_plafond(): void
    {
        $controllata = $this->azienda('Controllata S.r.l.');
        $this->lega($this->nostro, $controllata, 70);

        $this->aiuto($this->nostro, 100000);
        $this->aiuto($controllata, 150000);

        $plafond = $this->plafond();

        // Prima di questa correzione qui c'erano 100.000: 150.000 di consumo
        // reale restavano invisibili.
        $this->assertSame(250000.0, $plafond['used']);
        $this->assertSame(2, $plafond['aid_count']);
        $this->assertSame(2, $plafond['single_undertaking']['members']);
    }

    public function test_il_superamento_di_gruppo_viene_visto(): void
    {
        $controllata = $this->azienda('Controllata S.r.l.');
        $this->lega($this->nostro, $controllata, 70);

        // 180 + 180: ognuna sotto i 300.000, insieme sopra.
        $this->aiuto($this->nostro, 180000);
        $this->aiuto($controllata, 180000);

        $plafond = $this->plafond();

        $this->assertTrue($plafond['exceeded']);
        $this->assertSame(0.0, $plafond['remaining']);
    }

    public function test_la_capienza_si_calcola_sul_gruppo(): void
    {
        $controllata = $this->azienda('Controllata S.r.l.');
        $this->lega($this->nostro, $controllata, 70);

        $this->aiuto($controllata, 250000);

        $esito = app(CompanyProfileService::class)
            ->checkDeMinimisHeadroom($this->nostro, 100000);

        /*
         * Il cliente non ha ricevuto niente: guardando solo lui la risposta
         * sarebbe stata «ci sta», e l'aiuto sarebbe stato chiesto, ottenuto e
         * poi revocato.
         */
        $this->assertTrue($esito['exceeds']);
        $this->assertStringContainsString('impresa unica', $esito['message']);
        $this->assertStringContainsString('Controllata', $esito['message']);
    }

    // ------------------------------------------------------------------
    // Quando il gruppo non è ricostruibile
    // ------------------------------------------------------------------

    public function test_una_collegata_fuori_anagrafica_rende_il_conto_incompleto(): void
    {
        $this->lega($this->nostro, 'Controllata Esterna S.r.l.', 80);

        $gruppo = $this->gruppo();

        $this->assertFalse($gruppo['complete']);
        $this->assertSame(['Controllata Esterna S.r.l.'], $gruppo['unresolved']);
    }

    public function test_il_residuo_incompleto_si_dichiara_come_massimo(): void
    {
        $this->lega($this->nostro, 'Controllata Esterna S.r.l.', 80);
        $this->aiuto($this->nostro, 100000);

        $esito = app(CompanyProfileService::class)
            ->checkDeMinimisHeadroom($this->nostro, 50000);

        /*
         * «Resterebbero 150.000» calcolato senza gli aiuti di una collegata
         * non è un residuo: è un residuo MASSIMO. La differenza decide se si
         * presenta la domanda, quindi sta nella frase e non in un campo che
         * nessuno legge.
         */
        $this->assertFalse($esito['exceeds']);
        $this->assertStringContainsString('ATTENZIONE', $esito['message']);
        $this->assertStringContainsString('PIÙ ALTO', $esito['message']);
        $this->assertStringContainsString('Controllata Esterna', $esito['message']);
        $this->assertFalse($esito['single_undertaking']['complete']);
    }

    public function test_un_associata_fuori_anagrafica_non_rende_incompleto_il_conto(): void
    {
        // 30%: non entra nell'impresa unica, quindi la sua assenza non toglie
        // niente al conteggio del plafond.
        $this->lega($this->nostro, 'Associata Esterna S.r.l.', 30);

        $this->assertTrue($this->gruppo()['complete']);
    }

    public function test_il_gruppo_completo_si_dichiara_nel_messaggio(): void
    {
        $controllata = $this->azienda('Controllata S.r.l.');
        $this->lega($this->nostro, $controllata, 70);

        $esito = app(CompanyProfileService::class)
            ->checkDeMinimisHeadroom($this->nostro, 10000);

        $this->assertStringContainsString(
            'Conteggio sull\'impresa unica: 2 imprese',
            $esito['message']
        );
    }

    // ------------------------------------------------------------------
    // Il confine fra gli studi
    // ------------------------------------------------------------------

    public function test_l_impresa_unica_non_attraversa_gli_studi(): void
    {
        $altroStudio = Client::query()->create([
            'tenant_id' => 'altro-studio',
            'company_name' => 'Estranea S.r.l.',
            'company_size' => 'micro',
        ]);

        ClientParticipation::query()->create([
            'tenant_id' => 'altro-studio',
            'owner_client_id' => $altroStudio->id,
            'direction' => ClientParticipation::DIRECTION_OUT,
            'participated_client_id' => $this->nostro->id,
            'participated_name' => $this->nostro->company_name,
            'ownership_percent' => 90,
            'source' => ClientParticipation::SOURCE_MANUAL,
        ]);

        /*
         * Il confine lo mette il global scope, e qui va accesso a mano.
         *
         * Nell'ambiente di test `fianca.tenancy_enforced` è spento — comodo
         * per le fixture, che così scrivono su più studi senza cerimonie — ma
         * questo è esattamente il test in cui serve acceso: senza, verifica
         * una query che nessuno eseguirà mai in quella forma. Il contesto si
         * imposta come lo imposta una richiesta vera.
         */
        config(['fianca.tenancy_enforced' => true]);

        $gruppo = app(TenantRuntime::class)->forTenant(
            'default',
            fn (): array => $this->gruppo()
        );

        /*
         * Una riga di un altro studio non deve allargare il perimetro: sarebbe
         * una fuga di dati travestita da calcolo normativo, e passerebbe
         * inosservata perché il numero di gruppo sembra comunque plausibile.
         */
        $this->assertFalse($gruppo['is_group']);
        $this->assertSame([$this->nostro->id], $gruppo['client_ids']);
        $this->assertSame([], $gruppo['names']);
    }
}
