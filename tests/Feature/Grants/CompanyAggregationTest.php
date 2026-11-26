<?php

namespace Tests\Feature\Grants;

use App\Enums\CompanySizeClass;
use App\Models\Client;
use App\Models\ClientFinancial;
use App\Models\ClientParticipation;
use App\Models\ClientPerson;
use App\Models\User;
use App\Services\Grants\CompanyAggregationService;
use App\Services\Grants\CompanyProfileService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Aggregazione di associate e collegate, validata il 26/11/2026.
 *
 * Le soglie dimensionali si applicano ai dati **aggregati**, non a quelli
 * della singola impresa (Allegato I Reg. UE 651/2014 art. 6). Finché
 * l'aggregazione mancava, **una micro collegata a una grande risultava
 * micro**, si presentava con l'intensità di aiuto della micro, e la domanda
 * cadeva in istruttoria.
 *
 * Le proprietà difese qui, in ordine di quanto costa sbagliarle:
 *
 * - **l'aggregazione incompleta NON classifica.** Se manca il bilancio di una
 *   collegata, il totale è più basso del vero: usarlo sarebbe l'errore di
 *   partenza travestito da calcolo;
 * - **collegate al 100%, associate pro quota**;
 * - **conta la percentuale più alta fra capitale e voti**: una quota del 20%
 *   con voto maggiorato può dare il controllo;
 * - **il controllo di fatto porta a collegata anche sotto il 50%**;
 * - **l'investitore escluso non fa scattare l'associazione** fino al 50%:
 *   senza, un fondo al 30% gonfierebbe i dati di gruppo e farebbe perdere
 *   l'agevolazione a chi ne ha diritto;
 * - **la partecipazione pubblica ≥ 25% vince su tutto**: non è PMI, qualunque
 *   siano i numeri.
 */
class CompanyAggregationTest extends TestCase
{
    use RefreshDatabase;

    private Client $nostro;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        User::factory()->admin()->create();

        $this->nostro = $this->azienda('Micro S.r.l.');

        // Micro su due esercizi: 5 ULA, 800k di fatturato.
        $this->bilancio($this->nostro, 2024, 5, 800000, 700000);
        $this->bilancio($this->nostro, 2025, 5, 800000, 700000);
    }

    private function azienda(string $nome): Client
    {
        return Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => $nome,
            'company_size' => 'micro',
        ]);
    }

    private function bilancio(Client $client, int $anno, float $ula, float $fatturato, float $attivo): ClientFinancial
    {
        return ClientFinancial::query()->create([
            'tenant_id' => 'default',
            'client_id' => $client->id,
            'year' => $anno,
            'employees_ula' => $ula,
            'revenue' => $fatturato,
            'balance_sheet_total' => $attivo,
            'source' => 'manual',
            'confirmed_at' => Carbon::now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function partecipazione(
        string $nome,
        float $percentuale,
        string $verso = ClientParticipation::DIRECTION_IN,
        ?Client $altra = null,
        array $extra = [],
    ): ClientParticipation {
        return ClientParticipation::query()->create(array_merge([
            'tenant_id' => 'default',
            'owner_client_id' => $this->nostro->id,
            'direction' => $verso,
            'participated_client_id' => $altra?->id,
            'participated_name' => $nome,
            'ownership_percent' => $percentuale,
            'source' => ClientParticipation::SOURCE_MANUAL,
        ], $extra));
    }

    private function gruppo(): array
    {
        return app(CompanyAggregationService::class)->forClient($this->nostro, 2025);
    }

    private function classe(): array
    {
        return app(CompanyProfileService::class)->computeCompanySize($this->nostro);
    }

    // ------------------------------------------------------------------
    // Il caso che costava più caro
    // ------------------------------------------------------------------

    public function test_una_micro_collegata_a_una_grande_non_e_micro(): void
    {
        $grande = $this->azienda('Grande S.p.A.');
        $this->bilancio($grande, 2025, 400, 90000000, 80000000);

        // La grande ci possiede al 70%: collegata.
        $this->partecipazione('Grande S.p.A.', 70, ClientParticipation::DIRECTION_IN, $grande);

        $esito = $this->classe();

        /*
         * Prima di questa correzione qui c'era «micro», e la domanda si
         * presentava con l'intensità della micro: cadeva in istruttoria.
         */
        $this->assertSame(CompanySizeClass::Grande, $esito['class']);
        $this->assertSame('aggregate', $esito['class_source']);
        $this->assertSame('micro', $esito['class_before_aggregation']);
        $this->assertStringContainsString('dati di gruppo', $esito['reason']);
    }

    public function test_l_aggregazione_incompleta_non_classifica(): void
    {
        // Collegata, ma non è un cliente della piattaforma: non abbiamo i
        // suoi dati.
        $this->partecipazione('Grande Esterna S.p.A.', 80);

        $esito = $this->classe();

        /*
         * La classe resta quella della singola impresa e lo si dichiara. Un
         * totale più basso del vero classificherebbe l'impresa troppo in
         * basso: l'errore di partenza, con l'aggravante di sembrare calcolato.
         */
        $this->assertSame(CompanySizeClass::Micro, $esito['class']);
        $this->assertSame('single_incomplete_group', $esito['class_source']);
        $this->assertFalse($esito['aggregate']['complete']);
        $this->assertStringContainsString('INCOMPLETI', $esito['reason']);
        $this->assertStringContainsString('Grande Esterna', $esito['reason']);
    }

    // ------------------------------------------------------------------
    // Come si somma
    // ------------------------------------------------------------------

    public function test_le_collegate_entrano_al_cento_per_cento(): void
    {
        $collegata = $this->azienda('Collegata S.r.l.');
        $this->bilancio($collegata, 2025, 20, 4000000, 3000000);

        $this->partecipazione('Collegata S.r.l.', 60, ClientParticipation::DIRECTION_OUT, $collegata);

        $gruppo = $this->gruppo();

        // 5 + 20 ULA, 800k + 4 mln: al 100%, non al 60%.
        $this->assertEqualsWithDelta(25.0, $gruppo['aggregated']['employees_ula'], 0.01);
        $this->assertEqualsWithDelta(4800000.0, $gruppo['aggregated']['revenue'], 0.01);
        $this->assertSame('collegata', $gruppo['relations'][0]['type']);
    }

    public function test_le_associate_entrano_pro_quota(): void
    {
        $associata = $this->azienda('Associata S.r.l.');
        $this->bilancio($associata, 2025, 40, 10000000, 8000000);

        // 30%: associata, non collegata.
        $this->partecipazione('Associata S.r.l.', 30, ClientParticipation::DIRECTION_OUT, $associata);

        $gruppo = $this->gruppo();

        $this->assertSame('associata', $gruppo['relations'][0]['type']);

        // 5 + (40 × 30%) = 17 ULA; 800k + 3 mln.
        $this->assertEqualsWithDelta(17.0, $gruppo['aggregated']['employees_ula'], 0.01);
        $this->assertEqualsWithDelta(3800000.0, $gruppo['aggregated']['revenue'], 0.01);
    }

    public function test_sotto_il_venticinque_per_cento_non_conta(): void
    {
        $altra = $this->azienda('Piccola Quota S.r.l.');
        $this->bilancio($altra, 2025, 100, 20000000, 15000000);

        $this->partecipazione('Piccola Quota S.r.l.', 20, ClientParticipation::DIRECTION_OUT, $altra);

        $gruppo = $this->gruppo();

        $this->assertSame('ininfluente', $gruppo['relations'][0]['type']);
        $this->assertFalse($gruppo['has_relations']);
        $this->assertEqualsWithDelta(5.0, $gruppo['aggregated']['employees_ula'], 0.01);
    }

    // ------------------------------------------------------------------
    // Capitale e voti
    // ------------------------------------------------------------------

    public function test_vince_la_percentuale_piu_alta_fra_capitale_e_voti(): void
    {
        $altra = $this->azienda('Voto Maggiorato S.r.l.');
        $this->bilancio($altra, 2025, 30, 5000000, 4000000);

        /*
         * 20% di capitale, 60% di voti: con il solo capitale sarebbe risultata
         * «ininfluente», mentre il voto dà il controllo.
         */
        $this->partecipazione(
            'Voto Maggiorato S.r.l.',
            20,
            ClientParticipation::DIRECTION_OUT,
            $altra,
            ['voting_percent' => 60]
        );

        $gruppo = $this->gruppo();

        $this->assertSame('collegata', $gruppo['relations'][0]['type']);
        $this->assertEqualsWithDelta(60.0, $gruppo['relations'][0]['percent'], 0.01);
        $this->assertSame('diritti di voto', $gruppo['relations'][0]['percent_source']);
    }

    public function test_i_voti_non_dichiarati_non_si_assumono(): void
    {
        $this->partecipazione('Qualcuno S.r.l.', 30);

        $gruppo = $this->gruppo();

        // Si usa il capitale, e si dice che i voti non sono dichiarati: senza,
        // la classificazione sembrerebbe verificata.
        $this->assertFalse($gruppo['relations'][0]['voting_declared']);
        $this->assertSame('capitale', $gruppo['relations'][0]['percent_source']);
    }

    public function test_il_controllo_di_fatto_collega_anche_sotto_il_cinquanta(): void
    {
        $altra = $this->azienda('Controllata di Fatto S.r.l.');
        $this->bilancio($altra, 2025, 10, 2000000, 1500000);

        /*
         * Tre delle quattro relazioni di collegamento non dipendono dalla
         * percentuale: nomina degli amministratori, influenza dominante,
         * accordi fra soci.
         */
        $this->partecipazione(
            'Controllata di Fatto S.r.l.',
            30,
            ClientParticipation::DIRECTION_OUT,
            $altra,
            ['has_control' => true]
        );

        $gruppo = $this->gruppo();

        $this->assertSame('collegata', $gruppo['relations'][0]['type']);

        // E quindi al 100%: 5 + 10 ULA.
        $this->assertEqualsWithDelta(15.0, $gruppo['aggregated']['employees_ula'], 0.01);
    }

    // ------------------------------------------------------------------
    // Gli investitori esclusi
    // ------------------------------------------------------------------

    public function test_un_fondo_di_venture_capital_al_trenta_non_associa(): void
    {
        $fondo = $this->azienda('Fondo VC');
        $this->bilancio($fondo, 2025, 5, 50000000, 200000000);

        $this->partecipazione(
            'Fondo VC',
            30,
            ClientParticipation::DIRECTION_IN,
            $fondo,
            ['investor_exception' => 'venture_capital']
        );

        $gruppo = $this->gruppo();

        /*
         * Senza l'eccezione, il fondo avrebbe portato dentro 15 mln di
         * fatturato pro quota e fatto perdere l'agevolazione a chi ne ha
         * diritto.
         */
        $this->assertSame('ininfluente', $gruppo['relations'][0]['type']);
        $this->assertEqualsWithDelta(800000.0, $gruppo['aggregated']['revenue'], 0.01);
        $this->assertSame(CompanySizeClass::Micro, $this->classe()['class']);
    }

    public function test_un_investitore_escluso_oltre_il_cinquanta_conta_comunque(): void
    {
        $fondo = $this->azienda('Fondo VC');
        $this->bilancio($fondo, 2025, 5, 50000000, 200000000);

        // L'eccezione vale FINO al 50%: oltre, è controllo.
        $this->partecipazione(
            'Fondo VC',
            70,
            ClientParticipation::DIRECTION_IN,
            $fondo,
            ['investor_exception' => 'venture_capital']
        );

        $this->assertSame('collegata', $this->gruppo()['relations'][0]['type']);
    }

    // ------------------------------------------------------------------
    // L'ente pubblico
    // ------------------------------------------------------------------

    public function test_il_venticinque_per_cento_pubblico_esclude_dalle_pmi(): void
    {
        $this->partecipazione(
            'Comune di Esempio',
            25,
            ClientParticipation::DIRECTION_IN,
            null,
            ['is_public_entity' => true]
        );

        $esito = $this->classe();

        /*
         * Fuori da qualunque formula sulle soglie: con 5 ULA e 800k di
         * fatturato l'impresa non è PMI (Allegato I art. 3 par. 4).
         */
        $this->assertSame(CompanySizeClass::Grande, $esito['class']);
        $this->assertSame('public_ownership', $esito['class_source']);
        $this->assertStringContainsString('NON è una PMI', $esito['reason']);
    }

    public function test_sotto_il_venticinque_il_pubblico_non_esclude(): void
    {
        $this->partecipazione(
            'Comune di Esempio',
            20,
            ClientParticipation::DIRECTION_IN,
            null,
            ['is_public_entity' => true]
        );

        $esito = $this->classe();

        $this->assertSame(CompanySizeClass::Micro, $esito['class']);
        $this->assertFalse($esito['aggregate']['public_ownership']['excludes_sme']);
    }

    public function test_una_societa_pubblica_di_partecipazione_non_esclude(): void
    {
        // È fra le eccezioni: non esclude dalle PMI anche oltre il 25%.
        $this->partecipazione(
            'Finanziaria Regionale',
            40,
            ClientParticipation::DIRECTION_IN,
            null,
            [
                'is_public_entity' => true,
                'investor_exception' => 'societa_pubblica_partecipazione',
            ]
        );

        $esito = $this->classe();

        $this->assertFalse($esito['aggregate']['public_ownership']['excludes_sme']);
        $this->assertSame(CompanySizeClass::Micro, $esito['class']);
    }

    // ------------------------------------------------------------------
    // Quello che il calcolo non sa
    // ------------------------------------------------------------------

    public function test_la_classificazione_scritta_a_mano_non_viene_sovrascritta_in_silenzio(): void
    {
        $altra = $this->azienda('Altra S.r.l.');
        $this->bilancio($altra, 2025, 10, 1000000, 900000);

        // Una persona l'ha dichiarata collegata (saprà di un patto fra soci),
        // il calcolo direbbe «ininfluente» al 10%.
        $this->partecipazione(
            'Altra S.r.l.',
            10,
            ClientParticipation::DIRECTION_OUT,
            $altra,
            ['relation_type' => 'collegata']
        );

        $relazione = $this->gruppo()['relations'][0];

        /*
         * Si dicono entrambe: sovrascrivere la persona sarebbe sbagliato - lei
         * può sapere di un patto che il sistema non vede - ma tacere la
         * differenza sarebbe peggio.
         */
        $this->assertSame('ininfluente', $relazione['type']);
        $this->assertSame('collegata', $relazione['declared_type']);
        $this->assertTrue($relazione['differs_from_declared']);
    }

    public function test_i_soci_persona_fisica_si_segnalano_e_non_si_deducono(): void
    {
        ClientPerson::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->nostro->id,
            'full_name' => 'Mario Rossi',
            'is_shareholder' => true,
            'ownership_percent' => 60,
            'source' => ClientPerson::SOURCE_MANUAL,
        ]);

        $domande = app(CompanyAggregationService::class)->naturalPersonLinks($this->nostro);

        /*
         * Due imprese controllate dalla stessa persona sono collegate SE
         * operano su mercati contigui, e quel dato su un'impresa non nostra
         * non ce l'abbiamo. Dedurlo produrrebbe un collegamento inventato;
         * tacerlo lo farebbe dimenticare.
         */
        $this->assertCount(1, $domande);
        $this->assertStringContainsString('Mario Rossi', $domande[0]['question']);
        $this->assertStringContainsString('mercati contigui', $domande[0]['question']);
    }

    public function test_senza_partecipazioni_il_gruppo_coincide_con_l_impresa(): void
    {
        $esito = $this->classe();

        $this->assertSame('single', $esito['class_source']);
        $this->assertFalse($esito['aggregate']['has_relations']);
        $this->assertStringContainsString('persone fisiche', $esito['aggregate']['note']);
    }

    public function test_si_aggrega_sullo_stesso_esercizio(): void
    {
        $collegata = $this->azienda('Collegata S.r.l.');

        // Solo il 2023: non lo stesso esercizio del nostro 2025.
        $this->bilancio($collegata, 2023, 50, 9000000, 8000000);

        $this->partecipazione('Collegata S.r.l.', 60, ClientParticipation::DIRECTION_OUT, $collegata);

        $gruppo = $this->gruppo();

        /*
         * Sommare il 2025 di una società al 2023 di un'altra darebbe un
         * totale che non esiste: si dichiara incompleto.
         */
        $this->assertFalse($gruppo['complete']);
        $this->assertCount(1, $gruppo['missing']);
    }
}
