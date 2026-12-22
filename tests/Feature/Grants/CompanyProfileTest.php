<?php

namespace Tests\Feature\Grants;

use App\Enums\AidScheme;
use App\Enums\CompanySizeClass;
use App\Models\Client;
use App\Models\ClientFinancial;
use App\Models\ClientStateAid;
use App\Models\ClientUserAssignment;
use App\Models\GrantProgram;
use App\Models\User;
use App\Services\Grants\CompanyProfileService;
use App\Services\Grants\GrantApplicationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use RuntimeException;
use Tests\TestCase;

/**
 * Scheda azienda: dimensione d'impresa e plafond de minimis.
 *
 * Due calcoli che NON sono decisioni, e i test lo difendono:
 *
 * - la dimensione non sovrascrive il valore dichiarato e resta «da
 *   verificare», perché imprese associate e collegate il calcolo non le vede;
 * - il plafond produce un avviso con il residuo, non un divieto, perché il
 *   registro è completo solo se qualcuno lo ha riempito.
 *
 * Nessuna soglia è scritta nel codice: i test le impostano da config, che è
 * dove vivono.
 */
class CompanyProfileTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private User $admin;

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
    }

    private function profile(): CompanyProfileService
    {
        return app(CompanyProfileService::class);
    }

    private function addFinancial(int $year, float $ula, ?float $revenue, ?float $balance): ClientFinancial
    {
        return $this->profile()->upsertFinancial($this->client, $year, [
            'employees_ula' => $ula,
            'revenue' => $revenue,
            'balance_sheet_total' => $balance,
        ], $this->admin);
    }

    // ------------------------------------------------------------------
    // Dimensione d'impresa
    // ------------------------------------------------------------------

    public function test_senza_dati_di_bilancio_la_dimensione_non_si_calcola(): void
    {
        $this->assertNull($this->profile()->computeCompanySize($this->client));
        $this->assertNull($this->profile()->refreshCompanySize($this->client));
    }

    public function test_una_microimpresa_viene_classificata_micro(): void
    {
        $this->addFinancial(2025, 8, 1500000, 1200000);

        $computed = $this->profile()->computeCompanySize($this->client);

        $this->assertSame(CompanySizeClass::Micro, $computed['class']);
        $this->assertSame(2025, $computed['year']);
    }

    public function test_una_media_impresa_viene_classificata_media(): void
    {
        $this->addFinancial(2025, 180, 40000000, 35000000);

        $this->assertSame(
            CompanySizeClass::Media,
            $this->profile()->computeCompanySize($this->client)['class']
        );
    }

    public function test_oltre_le_soglie_pmi_e_grande_impresa(): void
    {
        $this->addFinancial(2025, 400, 80000000, 70000000);

        $this->assertSame(
            CompanySizeClass::Grande,
            $this->profile()->computeCompanySize($this->client)['class']
        );
    }

    /**
     * Il criterio è «ULA sotto il limite E almeno uno fra fatturato e attivo
     * sotto il proprio»: un'azienda con molto attivo e poco fatturato resta
     * piccola.
     */
    public function test_basta_uno_fra_fatturato_e_attivo_sotto_soglia(): void
    {
        // 30 ULA, fatturato basso, attivo altissimo: resta piccola.
        $this->addFinancial(2025, 30, 5000000, 90000000);

        $this->assertSame(
            CompanySizeClass::Piccola,
            $this->profile()->computeCompanySize($this->client)['class']
        );
    }

    /**
     * Gli ULA sono decimali: arrotondare a intero spingerebbe un'azienda
     * nella classe sbagliata.
     */
    public function test_gli_ula_frazionari_contano(): void
    {
        // 9,6 ULA: sotto 10, quindi micro. Arrotondando a 10 sarebbe piccola.
        $this->addFinancial(2025, 9.6, 1000000, 900000);

        $this->assertSame(
            CompanySizeClass::Micro,
            $this->profile()->computeCompanySize($this->client)['class']
        );
    }

    /**
     * Le soglie sono un DATO in configurazione, non una costante nel codice.
     */
    public function test_le_soglie_arrivano_dalla_configurazione(): void
    {
        $this->addFinancial(2025, 8, 1500000, 1200000);

        $this->assertSame(
            CompanySizeClass::Micro,
            $this->profile()->computeCompanySize($this->client)['class']
        );

        // Abbassando la soglia micro, la stessa azienda diventa piccola.
        config(['finanza.company_size.thresholds.micro.max_employees_ula' => 5]);

        $this->assertSame(
            CompanySizeClass::Piccola,
            $this->profile()->computeCompanySize($this->client)['class']
        );
    }

    /**
     * Il calcolo NON sovrascrive il valore dichiarato in anagrafica, che
     * ammette anche «startup» — una situazione, non una dimensione.
     */
    public function test_il_calcolo_non_sovrascrive_il_valore_dichiarato(): void
    {
        $this->client->update(['company_size' => 'startup']);

        $this->addFinancial(2025, 8, 1500000, 1200000);

        $this->client->refresh();

        $this->assertSame('startup', $this->client->company_size);
        $this->assertSame('micro', $this->client->company_size_computed);
    }

    /**
     * Il calcolo nasce NON verificato: imprese associate e collegate vanno
     * valutate da una persona.
     */
    public function test_la_dimensione_calcolata_nasce_da_verificare(): void
    {
        $this->addFinancial(2025, 8, 1500000, 1200000);

        $this->assertFalse($this->client->refresh()->company_size_verified_by_operator);
    }

    public function test_la_verifica_resta_attribuita_a_chi_la_compie(): void
    {
        $this->addFinancial(2025, 8, 1500000, 1200000);

        $verificato = $this->profile()->confirmCompanySize(
            $this->client,
            $this->admin,
            'Nessuna impresa collegata.'
        );

        $this->assertTrue($verificato->company_size_verified_by_operator);
        $this->assertSame($this->admin->id, $verificato->company_size_verified_by);
        $this->assertNotNull($verificato->company_size_verified_at);
        $this->assertSame('Nessuna impresa collegata.', $verificato->company_size_note);
    }

    /**
     * Nuovi dati di bilancio rimettono in discussione la verifica: era stata
     * fatta su numeri diversi.
     */
    public function test_nuovi_dati_annullano_la_verifica_precedente(): void
    {
        $this->addFinancial(2024, 8, 1500000, 1200000);
        $this->profile()->confirmCompanySize($this->client, $this->admin);

        $this->assertTrue($this->client->refresh()->company_size_verified_by_operator);

        $this->addFinancial(2025, 60, 15000000, 12000000);

        $this->assertFalse($this->client->refresh()->company_size_verified_by_operator);
    }

    public function test_senza_dimensione_calcolata_non_si_conferma(): void
    {
        $this->expectException(RuntimeException::class);
        $this->profile()->confirmCompanySize($this->client, $this->admin);
    }

    /**
     * Un dato estratto con AI e non confermato NON si usa per la dimensione:
     * una classe sbagliata cambia l'intensità di aiuto.
     */
    public function test_un_dato_ai_non_confermato_non_si_usa_per_la_dimensione(): void
    {
        ClientFinancial::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'year' => 2025,
            'employees_ula' => 8,
            'revenue' => 1500000,
            'balance_sheet_total' => 1200000,
            'source' => ClientFinancial::SOURCE_AI,
        ]);

        $this->assertNull($this->profile()->computeCompanySize($this->client));
    }

    public function test_confermare_il_dato_ai_lo_rende_utilizzabile(): void
    {
        $financial = ClientFinancial::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'year' => 2025,
            'employees_ula' => 8,
            'revenue' => 1500000,
            'balance_sheet_total' => 1200000,
            'source' => ClientFinancial::SOURCE_AI,
        ]);

        $this->profile()->confirmFinancial($financial, $this->admin);

        $this->assertSame(
            CompanySizeClass::Micro,
            $this->profile()->computeCompanySize($this->client)['class']
        );
    }

    /**
     * Si usa l'esercizio più recente fra quelli utilizzabili: un bilancio
     * vecchio darebbe una classe superata.
     */
    public function test_si_usa_l_esercizio_piu_recente_utilizzabile(): void
    {
        $this->addFinancial(2023, 5, 500000, 400000);
        $this->addFinancial(2025, 120, 30000000, 25000000);

        $computed = $this->profile()->computeCompanySize($this->client);

        $this->assertSame(2025, $computed['year']);
        $this->assertSame(CompanySizeClass::Media, $computed['class']);
    }

    public function test_un_esercizio_si_aggiorna_invece_di_duplicarsi(): void
    {
        $this->addFinancial(2025, 8, 1000000, 900000);
        $this->addFinancial(2025, 9, 1100000, 950000);

        $this->assertSame(1, ClientFinancial::query()->where('client_id', $this->client->id)->count());
        $this->assertSame(9.0, ClientFinancial::query()->value('employees_ula'));
    }

    // ------------------------------------------------------------------
    // Plafond de minimis
    // ------------------------------------------------------------------

    private function addAid(
        float $amount,
        ?Carbon $grantedAt = null,
        string $sector = 'general',
        AidScheme $scheme = AidScheme::DeMinimis,
    ): ClientStateAid {
        return $this->profile()->recordStateAid($this->client, [
            'authority' => 'Regione',
            'measure_name' => 'Misura di prova',
            'aid_scheme' => $scheme->value,
            'de_minimis_sector' => $sector,
            'granted_at' => ($grantedAt ?? Carbon::today()->subMonths(6))->toDateString(),
            'amount' => $amount,
        ], $this->admin);
    }

    public function test_il_plafond_somma_gli_aiuti_in_de_minimis(): void
    {
        config([
            'finanza.de_minimis.ceilings.general' => 300000,
            'finanza.de_minimis.period_months' => 36,
        ]);

        $this->addAid(100000);
        $this->addAid(50000);

        $status = $this->profile()->deMinimisStatus($this->client);

        $this->assertSame(150000.0, $status['general']['used']);
        $this->assertSame(150000.0, $status['general']['remaining']);
        $this->assertSame(50.0, $status['general']['used_percent']);
        $this->assertFalse($status['general']['exceeded']);
    }

    /**
     * Gli aiuti fuori dal periodo mobile non consumano il plafond: il periodo
     * è mobile, non per anni di calendario.
     */
    public function test_gli_aiuti_fuori_dal_periodo_mobile_non_contano(): void
    {
        config([
            'finanza.de_minimis.ceilings.general' => 300000,
            'finanza.de_minimis.period_months' => 36,
        ]);

        $this->addAid(100000, Carbon::today()->subMonths(12));
        // Oltre i 36 mesi: non consuma più il plafond.
        $this->addAid(200000, Carbon::today()->subMonths(40));

        $status = $this->profile()->deMinimisStatus($this->client);

        $this->assertSame(100000.0, $status['general']['used']);
    }

    /**
     * Un aiuto in esenzione non consuma il plafond de minimis.
     */
    public function test_gli_aiuti_in_esenzione_non_consumano_il_plafond(): void
    {
        config(['finanza.de_minimis.ceilings.general' => 300000]);

        $this->addAid(100000, null, 'general', AidScheme::Exemption);

        $this->assertSame(0.0, $this->profile()->deMinimisStatus($this->client)['general']['used']);
    }

    /**
     * I settori hanno massimali distinti: sommarli su un unico plafond
     * darebbe un residuo sbagliato di un ordine di grandezza.
     */
    public function test_i_settori_hanno_plafond_separati(): void
    {
        config([
            'finanza.de_minimis.ceilings.general' => 300000,
            'finanza.de_minimis.ceilings.agriculture' => 50000,
        ]);

        $this->addAid(100000, null, 'general');
        $this->addAid(30000, null, 'agriculture');

        $status = $this->profile()->deMinimisStatus($this->client);

        $this->assertSame(100000.0, $status['general']['used']);
        $this->assertSame(30000.0, $status['agriculture']['used']);
        $this->assertSame(20000.0, $status['agriculture']['remaining']);
    }

    public function test_il_superamento_del_plafond_viene_dichiarato(): void
    {
        config(['finanza.de_minimis.ceilings.general' => 300000]);

        $this->addAid(350000);

        $status = $this->profile()->deMinimisStatus($this->client);

        $this->assertTrue($status['general']['exceeded']);
        $this->assertSame(0.0, $status['general']['remaining']);
    }

    public function test_il_plafond_quasi_esaurito_viene_segnalato_prima(): void
    {
        config([
            'finanza.de_minimis.ceilings.general' => 300000,
            'finanza.de_minimis.warning_threshold_percent' => 80,
        ]);

        $this->addAid(250000);

        $status = $this->profile()->deMinimisStatus($this->client);

        $this->assertTrue($status['general']['near_ceiling']);
        $this->assertFalse($status['general']['exceeded']);
    }

    /**
     * Il massimale è un dato normativo non verificato: va detto a chi legge
     * il numero.
     */
    public function test_il_massimale_e_dichiarato_da_validare(): void
    {
        $status = $this->profile()->deMinimisStatus($this->client);

        $this->assertSame('da_validare', $status['general']['validation_state']);
    }

    /**
     * La verifica di capienza produce un AVVISO con il numero, non un
     * divieto: il registro è completo solo se qualcuno lo ha riempito, e un
     * blocco su un registro incompleto fermerebbe una pratica legittima.
     */
    public function test_la_verifica_di_capienza_avvisa_con_il_numero(): void
    {
        config(['finanza.de_minimis.ceilings.general' => 300000]);

        $this->addAid(250000);

        $check = $this->profile()->checkDeMinimisHeadroom($this->client, 100000);

        $this->assertTrue($check['checked']);
        $this->assertTrue($check['exceeds']);
        $this->assertSame(50000.0, $check['overflow']);
        $this->assertStringContainsString('superato', $check['message']);
    }

    public function test_la_verifica_di_capienza_conferma_quando_c_e_spazio(): void
    {
        config(['finanza.de_minimis.ceilings.general' => 300000]);

        $this->addAid(100000);

        $check = $this->profile()->checkDeMinimisHeadroom($this->client, 50000);

        $this->assertFalse($check['exceeds']);
        $this->assertSame(150000.0, $check['remaining_after']);
    }

    public function test_un_settore_non_configurato_non_si_verifica(): void
    {
        $check = $this->profile()->checkDeMinimisHeadroom($this->client, 1000, 'inesistente');

        $this->assertFalse($check['checked']);
    }

    // ------------------------------------------------------------------
    // Cumulo
    // ------------------------------------------------------------------

    public function test_il_cumulo_somma_gli_aiuti_sugli_stessi_costi(): void
    {
        $program = GrantProgram::factory()->create();

        $application = app(GrantApplicationService::class)->create([
            'client_id' => $this->client->id,
            'grant_program_id' => $program->id,
            'code' => 'PRA-001',
        ], $this->admin);

        $application->update([
            'admitted_investment_amount' => 100000,
            'granted_aid_amount' => 30000,
        ]);

        $application->cumulations()->create([
            'description' => 'ZES sugli stessi macchinari',
            'authority' => 'Agenzia delle Entrate',
            'aid_scheme' => AidScheme::Other->value,
            'amount' => 20000,
        ]);

        $status = $this->profile()->cumulationStatus($application->refresh());

        $this->assertTrue($status['has_cumulations']);
        $this->assertSame(20000.0, $status['other_aids_total']);
        $this->assertSame(50000.0, $status['total_aid']);
        // 50.000 su 100.000 = 50% di intensità complessiva.
        $this->assertSame(50.0, $status['combined_intensity_percent']);

        // È un avviso, non una decisione: il testo lo dice.
        $this->assertStringContainsString('avviso', (string) $status['notice']);
    }

    /**
     * Senza investimento non c'è un denominatore: l'intensità non si calcola
     * invece di risultare zero.
     */
    public function test_senza_investimento_l_intensita_non_si_calcola(): void
    {
        $program = GrantProgram::factory()->create();

        $application = app(GrantApplicationService::class)->create([
            'client_id' => $this->client->id,
            'grant_program_id' => $program->id,
        ], $this->admin);

        $application->cumulations()->create([
            'description' => 'Altro aiuto',
            'aid_scheme' => AidScheme::Other->value,
            'amount' => 10000,
        ]);

        $status = $this->profile()->cumulationStatus($application->refresh());

        $this->assertNull($status['combined_intensity_percent']);
    }

    // ------------------------------------------------------------------
    // Rotte e isolamento
    // ------------------------------------------------------------------

    public function test_la_pagina_mostra_dimensione_e_plafond(): void
    {
        $this->addFinancial(2025, 8, 1500000, 1200000);
        $this->addAid(100000);

        $this->actingAs($this->admin)
            ->get(route('clients.profile.show', $this->client))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Clients/Profile/Show')
                ->where('client.company_size_computed', 'micro')
                ->where('client.company_size_verified', false)
                ->has('financials', 1)
                ->has('stateAids', 1)
            );
    }

    public function test_un_operatore_non_vede_la_scheda_di_un_altro_cliente(): void
    {
        $editor = User::factory()->editor()->create(['must_change_password' => false]);

        $this->actingAs($editor)
            ->get(route('clients.profile.show', $this->client))
            ->assertForbidden();
    }

    /**
     * Un aiuto attribuito alla pratica di un'altra azienda falserebbe due
     * plafond insieme.
     */
    public function test_non_si_collega_la_pratica_di_un_altro_cliente(): void
    {
        $altroCliente = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Azienda B',
            'company_size' => 'micro',
        ]);

        $program = GrantProgram::factory()->create();

        $praticaAltrui = app(GrantApplicationService::class)->create([
            'client_id' => $altroCliente->id,
            'grant_program_id' => $program->id,
        ], $this->admin);

        $this->actingAs($this->admin)
            ->post(route('clients.profile.aids.store', $this->client), [
                'authority' => 'Regione',
                'measure_name' => 'Misura',
                'aid_scheme' => AidScheme::DeMinimis->value,
                'de_minimis_sector' => 'general',
                'granted_at' => now()->toDateString(),
                'amount' => 1000,
                'source' => ClientStateAid::SOURCE_MANUAL,
                'grant_application_id' => $praticaAltrui->id,
            ])
            ->assertSessionHasErrors('grant_application_id');
    }

    public function test_un_aiuto_di_un_altro_cliente_non_si_elimina(): void
    {
        $altroCliente = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Azienda B',
            'company_size' => 'micro',
        ]);

        $aiutoAltrui = $this->profile()->recordStateAid($altroCliente, [
            'authority' => 'Regione',
            'measure_name' => 'Misura di B',
            'granted_at' => now()->toDateString(),
            'amount' => 1000,
        ], $this->admin);

        $this->actingAs($this->admin)
            ->delete(route('clients.profile.aids.destroy', [$this->client, $aiutoAltrui]))
            ->assertNotFound();

        $this->assertNotNull(ClientStateAid::query()->find($aiutoAltrui->id));
    }

    // ------------------------------------------------------------------
    // Importi all'italiana
    // ------------------------------------------------------------------

    /**
     * Gli importi di bilancio si scrivono all'italiana. «1.800» è
     * milleottocento, e un utile in perdita tiene il segno meno.
     */
    public function test_gli_importi_di_bilancio_all_italiana_si_salvano_giusti(): void
    {
        $this->actingAs($this->admin)
            ->post(route('clients.profile.financials.store', $this->client), [
                'year' => 2023,
                'revenue' => '1.800,25',
                'balance_sheet_total' => '1.800',
                'net_profit' => '-1.800,25',
            ])
            ->assertSessionHasNoErrors();

        $financial = ClientFinancial::query()
            ->where('client_id', $this->client->id)
            ->where('year', 2023)
            ->firstOrFail();

        $this->assertEqualsWithDelta(1800.25, (float) $financial->revenue, 0.001);
        $this->assertEqualsWithDelta(1800.0, (float) $financial->balance_sheet_total, 0.001);
        // L'utile in perdita tiene il segno meno.
        $this->assertEqualsWithDelta(-1800.25, (float) $financial->net_profit, 0.001);
    }

    public function test_l_importo_di_un_aiuto_all_italiana_si_salva_giusto(): void
    {
        $this->actingAs($this->admin)
            ->post(route('clients.profile.aids.store', $this->client), [
                'authority' => 'Regione',
                'measure_name' => 'Misura di prova',
                'aid_scheme' => AidScheme::DeMinimis->value,
                'de_minimis_sector' => 'general',
                'granted_at' => '2023-05-01',
                'amount' => '1.800,25',
                'source' => ClientStateAid::SOURCE_MANUAL,
            ])
            ->assertSessionHasNoErrors();

        $aid = ClientStateAid::query()
            ->where('client_id', $this->client->id)
            ->latest('id')
            ->firstOrFail();

        $this->assertEqualsWithDelta(1800.25, (float) $aid->amount, 0.001);
    }

    public function test_un_anno_a_cinque_cifre_nella_data_dell_aiuto_viene_rifiutato(): void
    {
        $this->actingAs($this->admin)
            ->post(route('clients.profile.aids.store', $this->client), [
                'authority' => 'Regione',
                'measure_name' => 'Misura di prova',
                'aid_scheme' => AidScheme::DeMinimis->value,
                'de_minimis_sector' => 'general',
                'granted_at' => '20300-12-01',
                'amount' => '1.800,25',
                'source' => ClientStateAid::SOURCE_MANUAL,
            ])
            ->assertSessionHasErrors('granted_at');
    }

    public function test_il_viewer_non_modifica_la_scheda(): void
    {
        $viewer = User::factory()->viewer()->create(['must_change_password' => false]);

        ClientUserAssignment::query()->create([
            'user_id' => $viewer->id,
            'client_id' => $this->client->id,
            'assigned_by' => $this->admin->id,
        ]);

        $this->actingAs($viewer)
            ->get(route('clients.profile.show', $this->client))
            ->assertOk();

        $this->actingAs($viewer)
            ->post(route('clients.profile.financials.store', $this->client), [
                'year' => 2025,
                'employees_ula' => 5,
            ])
            ->assertForbidden();
    }
}
