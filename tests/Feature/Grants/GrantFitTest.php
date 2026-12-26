<?php

namespace Tests\Feature\Grants;

use App\Enums\FitOutcome;
use App\Enums\GrantProgramStatus;
use App\Enums\OpportunityStatus;
use App\Enums\ValidationState;
use App\Models\Client;
use App\Models\ClientNotification;
use App\Models\ClientUserAssignment;
use App\Models\GrantApplication;
use App\Models\GrantOpportunity;
use App\Models\GrantProgram;
use App\Models\GrantProgramChange;
use App\Models\GrantProgramField;
use App\Models\GrantProgramReading;
use App\Models\User;
use App\Services\Grants\Fit\EligibilityCheck;
use App\Services\Grants\Fit\FundableProjects;
use App\Services\Grants\Fit\GrantNoticeService;
use App\Services\Grants\Fit\GrantRequirements;
use App\Services\Grants\Fit\OwnershipMatch;
use App\Services\Grants\Fit\SizeDoubt;
use App\Services\Grants\OpportunityMatcher;
use App\Services\Grants\Validation\GrantProgramSnapshot;
use App\Services\Grants\Validation\GrantValidationService;
use App\Support\FiscalCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Aderenza, stima dei progetti, confronto e avvisi alle imprese.
 */
class GrantFitTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Mail::fake();

        $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
    }

    /** @param  array<string, mixed>  $extra */
    private function azienda(array $extra = []): Client
    {
        // Calcolata dai bilanci, non si scrive a mano.
        $computed = array_key_exists('company_size_computed', $extra) ? $extra['company_size_computed'] : 'micro';
        unset($extra['company_size_computed']);

        $client = Client::query()->create(array_merge([
            'tenant_id' => 'default',
            'company_name' => 'Azienda '.uniqid(),
            'company_size' => 'micro',
            'province' => 'TA',
            'city' => 'Pulsano',
            'ateco_code' => '25.62.00',
        ], $extra));
        $client->forceFill(['company_size_computed' => $computed])->save();

        return $client;
    }

    public function test_un_codice_secondario_fa_entrare_ma_non_esclude_da_solo(): void
    {
        $azienda = $this->azienda(['ateco_code' => '41.20.00']);
        $azienda->atecoCodes()->create(['code' => '43.21.01']);

        $check = fn (GrantProgram $program): array => app(EligibilityCheck::class)->check($azienda->fresh(), GrantRequirements::fromProgram($program));
        $ateco = fn (array $result): string => collect($result['required'])->firstWhere('key', 'ateco')['text'];

        $ammesso = $check($this->bando(['ateco_included' => ['43']]));
        $this->assertSame(FitOutcome::Compatible, $ammesso['outcome']);
        $this->assertStringContainsString('chiede che l\'attività sia la prevalente', $ateco($ammesso));

        $escluso = $check($this->bando(['ateco_included' => ['41'], 'ateco_excluded' => ['43']]));
        $this->assertSame(FitOutcome::ToVerify, $escluso['outcome']);
        $this->assertSame(FitOutcome::Incompatible, $check($this->bando(['ateco_included' => ['10'], 'ateco_excluded' => ['43']]))['outcome']);
        $this->assertSame(FitOutcome::Incompatible, $check($this->bando(['ateco_included' => ['43'], 'ateco_excluded' => ['41']]))['outcome'], 'principale esclusa');
    }

    public function test_troppi_addetti_per_la_dimensione_sono_un_dubbio(): void
    {
        $azienda = $this->azienda(['company_size_computed' => null, 'employees_count' => 35, 'employees_counted_on' => '2026-03-31', 'employees_source' => 'visura']);
        $program = $this->bando(['eligible_company_sizes' => ['micro']]);
        $piccole = $this->bando(['eligible_company_sizes' => ['piccola']]);
        $dubbio = fn (array $dati = []): ?array => app(SizeDoubt::class)->for(tap($azienda)->update($dati)->fresh());
        $riga = fn (GrantProgram $bando): array => collect(app(EligibilityCheck::class)->check($azienda->fresh(), GrantRequirements::fromProgram($bando))['required'])->firstWhere('key', 'size');

        $testo = 'La visura riporta 35 addetti al 31/03/2026, ma la scheda dice micro (meno di 10 occupati). Verifica la dimensione.';
        $this->assertSame($testo, $dubbio()['text']);
        $this->assertStringContainsString('non sono le ULA', $dubbio()['note']);
        $this->assertStringEndsWith('/edit#company_size', $dubbio()['url']);

        // Né ammessa né esclusa, finché il dubbio è aperto.
        foreach ([$program, $piccole] as $bando) {
            $this->assertSame(['da_verificare', $testo], [$riga($bando)['outcome'], $riga($bando)['text']]);
        }
        $this->assertNull(app(OpportunityMatcher::class)->exclusionReason($azienda->fresh(), $piccole));

        $this->actingAs($this->admin)->get("/clients/{$azienda->id}")->assertInertia(fn (AssertableInertia $page) => $page->where('size_doubt.text', $testo)->where('headcount.on', '2026-03-31'));
        $this->actingAs($this->admin)->get(route('grant-programs.fit', $program))->assertInertia(fn (AssertableInertia $page) => $page->where('rows.0.size_doubt.text', $testo)->where('can_fix', true));
        $this->assertSame('micro', $azienda->fresh()->company_size, 'Growth non cambia la dimensione.');

        // Corretta la dimensione, il dubbio si chiude.
        $this->assertNull($dubbio(['company_size' => 'piccola']));
        $this->assertSame('compatibile', $riga($piccole)['outcome']);

        $this->assertNull($dubbio(['company_size' => 'media']), 'Pochi addetti non dicono che l\'azienda è più piccola.');
        $this->assertNull($dubbio(['company_size' => 'startup']), 'Startup non è una dimensione.');
        $this->assertNull($dubbio(['company_size' => 'micro', 'employees_count' => 9]));
        $this->assertNotNull($dubbio(['employees_count' => 10]), 'Meno di dieci, non fino a dieci.');
        $this->assertStringStartsWith('In scheda risultano 10 addetti, ma la dimensione indicata è micro', $dubbio(['employees_counted_on' => null, 'employees_source' => 'manuale'])['text']);
        $this->assertNull($dubbio(['employees_count' => null]));
    }

    public function test_la_dimensione_confermata_chiude_il_dubbio_fino_a_nuovi_addetti(): void
    {
        $azienda = $this->azienda(['employees_count' => 12, 'employees_counted_on' => '2026-03-31', 'employees_source' => 'visura']);
        $dubbio = fn (): ?array => app(SizeDoubt::class)->for($azienda->fresh());

        $this->assertStringContainsString('dai bilanci risulta micro', $dubbio()['text']);
        $this->assertStringEndsWith('/scheda', parse_url($dubbio()['url'], PHP_URL_PATH));

        $azienda->forceFill(['company_size_verified_by_operator' => true, 'company_size_verified_at' => '2026-05-01'])->save();
        $this->assertNull($dubbio());

        $azienda->update(['employees_counted_on' => '2026-06-30']);
        $this->assertNotNull($dubbio());
    }

    public function test_l_attivita_svolta_e_un_indizio_e_non_un_requisito(): void
    {
        $con = $this->azienda(['activity_summary' => 'Costruisce edifici e installa impianti fotovoltaici per imprese.']);
        $senza = $this->azienda(['activity_summary' => 'Servizi alle imprese, con attività e lavori vari.']);
        $program = $this->bando(['name' => 'Contributi alle imprese per impianti fotovoltaici']);
        $check = fn (Client $client): array => app(EligibilityCheck::class)->check($client->fresh(), GrantRequirements::fromProgram($program));

        $this->assertStringContainsString('fotovoltaici', $check($con)['preferred'][0]['text']);
        $this->assertCount(1, $check($senza)['preferred'], 'Le parole che stanno in ogni bando non contano.');
        $this->assertSame($check($senza)['outcome'], $check($con)['outcome']);
        $this->assertGreaterThan($check($senza)['weight'], $check($con)['weight']);
    }

    /** Il codice fiscale di prova, con il carattere di controllo giusto. */
    private function codice(bool $donna, int $eta): string
    {
        $nata = now()->subYears($eta)->subMonths(2);
        $base = 'PRVPRV'.$nata->format('y').'ABCDEHLMPRST'[$nata->month - 1].sprintf('%02d', 1 + ($donna ? 40 : 0)).'H501';

        return $base.collect(range('A', 'Z'))->sole(fn (string $last): bool => FiscalCode::parse($base.$last) !== null);
    }

    /** @param  array<int, array{0: bool, 1: int, 2: float|null, 3: bool}>  $soci  donna, età, quota, amministra */
    private function conSoci(array $soci, string $forma = 'SRL'): Client
    {
        $client = $this->azienda(['legal_form' => $forma]);

        foreach ($soci as $i => [$donna, $eta, $quota, $amministra]) {
            $client->people()->create([
                'full_name' => "Persona {$i}", 'fiscal_code' => $this->codice($donna, $eta), 'is_shareholder' => true,
                'ownership_percent' => $quota, 'is_administrator' => $amministra,
            ]);
        }

        return $client;
    }

    public function test_il_codice_fiscale_dice_eta_e_genere_e_un_errore_si_vede(): void
    {
        $uomo = FiscalCode::parse('rssmra80a01h501u');
        $this->assertSame([false, '1980-01-01'], [$uomo?->isFemale(), $uomo?->birthDate()?->toDateString()]);
        $this->assertTrue(FiscalCode::parse($this->codice(true, 30))?->isFemale());
        $this->assertNull(FiscalCode::parse('RSSMRA80A01H501X'), 'Un carattere letto male si riconosce.');
        $this->assertNull(FiscalCode::parse('01234567890'));
    }

    public function test_imprese_giovanili_e_femminili_si_riconoscono_da_soci_e_amministratori(): void
    {
        $donne = $this->bando(['ownership_requirements' => ['femminile']]);
        $giovani = $this->bando(['ownership_requirements' => ['giovanile']]);

        $femminile = $this->conSoci([[true, 50, 70, true], [false, 50, 30, false]]);
        $this->assertSame(FitOutcome::Compatible, $this->esito($femminile, $donne));
        $this->assertSame(FitOutcome::Incompatible, $this->esito($femminile, $giovani));
        $this->assertSame(FitOutcome::Compatible, $this->esito($femminile, $this->bando(['ownership_requirements' => ['giovanile', 'femminile']])), 'Ne basta una.');

        // Fra la metà e i due terzi, o con altri amministratori, decide chi legge l'Avviso.
        $this->assertSame(FitOutcome::ToVerify, $this->esito($this->conSoci([[true, 50, 55, true], [false, 50, 45, false]]), $donne));
        $this->assertSame(FitOutcome::ToVerify, $this->esito($this->conSoci([[true, 50, 80, false], [false, 50, 20, true]]), $donne));
        // Nelle società di persone contano le teste, non le quote.
        $this->assertSame(FitOutcome::Compatible, $this->esito($this->conSoci([[true, 50, 10, false], [true, 50, 10, false], [false, 50, 80, true]], 'S.n.c.'), $donne));

        $this->assertSame(FitOutcome::Compatible, $this->esito($this->conSoci([[false, 28, 100, true]]), $giovani));
        $this->assertSame(FitOutcome::ToVerify, $this->esito($this->conSoci([[false, 35, 100, true]]), $giovani), 'Al limite.');
        $quaranta = $this->conSoci([[false, 39, 100, true]]);
        $this->assertSame(FitOutcome::Incompatible, $this->esito($quaranta, $giovani));
        $this->assertSame(FitOutcome::ToVerify, $this->esito($quaranta, $this->bando(['ownership_requirements' => ['giovanile'], 'beneficiaries' => 'Giovani che non hanno compiuto 41 anni'])));

        $senza = $this->conSoci([[true, 50, 60, true]]);
        $senza->people()->update(['fiscal_code' => null]);
        $this->assertSame('Impresa femminile da verificare: manca un codice fiscale valido per Persona 0.', app(OwnershipMatch::class)->describe($senza->fresh())[0]);

        // Senza dati non si esclude nessuno, e una società socia non è né l'una né l'altra.
        $this->assertSame(FitOutcome::ToVerify, $this->esito($this->azienda(), $donne));
        $holding = $this->conSoci([[true, 50, 40, true]]);
        $holding->participations()->create(['direction' => 'in', 'participated_name' => 'Holding srl', 'ownership_percent' => 60, 'source' => 'visura']);
        $this->assertSame(FitOutcome::ToVerify, $this->esito($holding, $donne));
        $this->assertSame(FitOutcome::Compatible, $this->esito($this->conSoci([[true, 50, null, true]], 'Impresa individuale'), $donne));
    }

    public function test_un_bando_che_premia_o_nomina_soltanto_non_esclude(): void
    {
        $uomini = $this->conSoci([[false, 50, 100, true]]);
        $donne = $this->conSoci([[true, 50, 100, true]]);
        $check = fn (Client $client, GrantProgram $program): array => app(EligibilityCheck::class)->check($client->fresh(), GrantRequirements::fromProgram($program));

        $premia = $this->bando(['ownership_requirements' => ['femminile_premiale']]);
        $this->assertSame(FitOutcome::Compatible, $check($uomini, $premia)['outcome']);
        $this->assertGreaterThan($check($uomini, $premia)['weight'], $check($donne, $premia)['weight']);

        $nomina = $this->bando(['beneficiaries' => 'Imprese a prevalente partecipazione femminile']);
        $this->assertSame(FitOutcome::ToVerify, $check($uomini, $nomina)['outcome']);
        $nomina->update(['ownership_requirements' => ['non_richiesto']]);
        $this->assertSame(FitOutcome::Compatible, $check($uomini, $nomina->refresh())['outcome']);
        $this->assertNotContains('ownership', array_column($check($uomini, $this->bando())['required'], 'key'));

        // Lo dice la frase: un punteggio in più non è una porta chiusa.
        $punti = $this->bando(['beneficiaries' => 'Micro e piccole imprese. Punteggio aggiuntivo per l\'impresa femminile.']);
        $this->assertSame(FitOutcome::Compatible, $check($uomini, $punti)['outcome']);
        $this->assertStringContainsString('sembra premiare le imprese femminili', $check($donne, $punti)['preferred'][0]['text']);
        $this->assertGreaterThan($check($uomini, $punti)['weight'], $check($donne, $punti)['weight']);

        foreach (['Imprese femminili. Punteggio aggiuntivo per le imprese femminili del Sud', 'Bando riservato alle imprese femminili con priorità alle più giovani'] as $testo) {
            $this->assertSame(FitOutcome::ToVerify, $check($uomini, $this->bando(['beneficiaries' => $testo]))['outcome'], $testo);
        }

        $matcher = app(OpportunityMatcher::class);
        $riservato = $this->bando(['ownership_requirements' => ['femminile']]);
        $this->assertStringContainsString('riservato', (string) $matcher->exclusionReason($uomini->fresh(), $riservato));
        $this->assertNull($matcher->exclusionReason($donne->fresh(), $riservato));
    }

    /** @param  array<string, mixed>  $extra */
    private function bando(array $extra = []): GrantProgram
    {
        return GrantProgram::factory()->create(array_merge([
            'name' => 'Bando di prova',
            'territory' => 'Puglia',
            'territory_level' => 'regionale',
            'eligible_company_sizes' => ['micro', 'piccola'],
            'ateco_included' => ['25'],
            'aid_scheme' => 'exemption',
            'validation_state' => ValidationState::Validata,
            'status' => GrantProgramStatus::Open,
            'is_active' => true,
        ], $extra));
    }

    private function persona(Client $client, bool $avvisi = true): User
    {
        return User::factory()->create([
            'role' => 'client', 'client_id' => $client->id, 'must_change_password' => false, 'grant_notices_enabled' => $avvisi,
        ]);
    }

    private function esito(Client $client, GrantProgram $program): FitOutcome
    {
        return app(EligibilityCheck::class)->check($client->fresh() ?? $client, GrantRequirements::fromProgram($program))['outcome'];
    }

    /**
     * @param  array<int, int>  $ids
     * @param  array<string, mixed>  $extra
     */
    private function avvisa(GrantProgram $program, array $ids, array $extra = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->admin)->post(route('grant-programs.fit.notify', $program), array_merge([
            'client_ids' => $ids, 'message' => 'Vi segnaliamo questo bando.', 'notice' => 'platform', 'confirmed' => true,
        ], $extra));
    }

    // --- Aderenza ---

    public function test_i_tre_risultati_e_il_motivo_di_ognuno(): void
    {
        $program = $this->bando();

        $this->assertSame(FitOutcome::Compatible, $this->esito($this->azienda(), $program));
        $this->assertSame(FitOutcome::ToVerify, $this->esito($this->azienda(['ateco_code' => null]), $program), 'senza ATECO');
        $this->assertSame(FitOutcome::ToVerify, $this->esito($this->azienda(['company_size' => 'startup', 'company_size_computed' => null]), $program), 'senza dimensione');
        $this->assertSame(FitOutcome::ToVerify, $this->esito($this->azienda(['province' => 'MI', 'city' => 'Milano']), $program), 'fuori regione');
        $this->assertSame(FitOutcome::Incompatible, $this->esito($this->azienda(['ateco_code' => '56.10.11']), $program), 'altro settore');
        $this->assertSame(FitOutcome::ToVerify, $this->esito($this->azienda(['ateco_code' => '62.01.00']), $this->bando(['ateco_included' => ['62.10']])), 'codice 2022, bando con codici 2025');
        $this->assertSame(FitOutcome::Incompatible, $this->esito($this->azienda(['company_size_computed' => 'grande']), $program), 'troppo grande');
    }

    public function test_un_dato_che_manca_al_bando_non_porta_a_compatibile(): void
    {
        $program = $this->bando(['ateco_included' => null, 'validation_state' => ValidationState::DaValidare]);

        $this->assertSame(FitOutcome::ToVerify, $this->esito($this->azienda(), $program));
    }

    public function test_un_campo_vuoto_vale_nessun_limite_solo_se_chi_valida_lo_ha_visto(): void
    {
        $azienda = $this->azienda();
        $program = $this->bando(['ateco_included' => null, 'eligible_company_sizes' => null]);

        // Validato senza riepilogo, o con un riepilogo che non mostrava i campi vuoti.
        $this->assertSame(FitOutcome::ToVerify, $this->esito($azienda, $program));
        $program->validations()->create(['tenant_id' => 'default', 'event' => 'validated', 'snapshot' => ['ateco_included' => ['group' => 'beneficiaries', 'label' => 'ATECO', 'value' => null]]]);
        $this->assertSame(FitOutcome::ToVerify, $this->esito($azienda, $program));

        // Un bando già validato resta validato: si chiede solo questa conferma.
        $this->assertSame(['settori (ATECO)', 'dimensioni d\'impresa'], GrantRequirements::emptyToConfirm($program));
        $this->actingAs($this->admin)->get(route('grant-programs.show', $program))
            ->assertInertia(fn ($page) => $page->has('validation.empty_to_confirm', 2)->where('program.validation_state', 'validata'));

        $validation = app(GrantValidationService::class);
        $summary = $validation->summary($program);
        $this->assertContains(['label' => 'ATECO ammessi', 'value' => GrantProgramSnapshot::NO_LIMIT], $summary['groups'][1]['rows']);

        $validation->validate($program, $this->admin, $summary['token']);
        $this->assertSame([], GrantRequirements::emptyToConfirm($program));
        $this->assertSame(FitOutcome::Compatible, $this->esito($azienda, $program));
    }

    public function test_un_valore_letto_dal_pdf_e_non_confermato_lascia_da_verificare(): void
    {
        $program = $this->bando();
        $azienda = $this->azienda();
        $campo = fn (string $field, mixed $value, string $status = GrantProgramField::PROPOSED): GrantProgramField => GrantProgramField::query()->updateOrCreate(
            ['grant_program_id' => $program->id, 'field' => $field],
            ['tenant_id' => 'default', 'status' => $status, 'candidates' => [['value' => $value]]],
        );

        // Stesso valore, in un altro ordine: nessun dubbio.
        $campo('eligible_company_sizes', ['piccola', 'micro']);
        $this->assertSame(FitOutcome::Compatible, $this->esito($azienda, $program));

        // In conflitto col valore scritto, che oggi direbbe «Compatibile».
        $ateco = $campo('ateco_included', ['10']);
        $this->assertSame(FitOutcome::ToVerify, $this->esito($azienda, $program));
        // E anche con quello che direbbe «Non compatibile».
        $this->assertSame(FitOutcome::ToVerify, $this->esito($this->azienda(['ateco_code' => '47.11.00']), $program));

        $this->actingAs($this->admin)->get(route('grant-programs.fit', $program))
            ->assertInertia(fn ($page) => $page->where('source.unconfirmed', true));

        // Deciso da una persona: vale il bando, finché una lettura nuova non dice altro.
        $ateco->update(['status' => GrantProgramField::CONFIRMED]);
        $this->assertSame(FitOutcome::Compatible, $this->esito($azienda, $program));
        $ateco->update(['new_candidates' => [['value' => ['11']]]]);
        $this->assertSame(FitOutcome::ToVerify, $this->esito($azienda, $program));
    }

    public function test_i_requisiti_scritti_a_parole_si_ricordano_senza_cambiare_l_esito(): void
    {
        $program = $this->bando(['beneficiaries' => null]);
        $azienda = $this->azienda();
        $pagina = fn (bool $atteso) => $this->actingAs($this->admin)->get(route('grant-programs.fit', $program))
            ->assertInertia(fn ($page) => $page->where('source.other_requirements', $atteso));

        $pagina(false);
        GrantProgramField::query()->create(['tenant_id' => 'default', 'grant_program_id' => $program->id, 'field' => 'beneficiaries', 'status' => GrantProgramField::PROPOSED, 'candidates' => [['value' => 'Fatturato minimo']]]);
        $pagina(true);
        $this->assertSame(FitOutcome::Compatible, $this->esito($azienda, $program));
    }

    public function test_senza_visura_ne_aiuti_registrati_il_de_minimis_va_verificato(): void
    {
        $this->assertSame(FitOutcome::ToVerify, $this->esito($this->azienda(), $this->bando(['aid_scheme' => 'de_minimis'])));
    }

    public function test_l_elenco_separa_obbligatori_e_preferenziali_e_mostra_solo_le_proprie_aziende(): void
    {
        $mia = $this->azienda(['company_name' => 'Mia']);
        $this->azienda(['company_name' => 'Altrui']);
        $program = $this->bando(['total_budget' => 1000000]);

        $editor = User::factory()->editor()->create(['must_change_password' => false]);
        ClientUserAssignment::query()->create(['client_id' => $mia->id, 'user_id' => $editor->id, 'assigned_by' => $this->admin->id]);

        $this->actingAs($this->admin)->get(route('grant-programs.fit', $program))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Grants/Fit/Index')->has('rows', 2)
                ->has('rows.0.required', 4)->has('rows.0.preferred', 1)->where('source.budget', fn ($v) => (float) $v === 1000000.0));

        $this->actingAs($editor)->get(route('grant-programs.fit', $program))->assertOk()
            ->assertInertia(fn ($page) => $page->has('rows', 1)->where('rows.0.company_name', 'Mia'));

        $this->actingAs($this->persona($mia))->get(route('grant-programs.fit', $program))->assertForbidden();
    }

    // --- Stima ---

    public function test_dodici_quarantadue_e_diciannove(): void
    {
        $program = $this->bando(['total_budget' => 12600000, 'min_aid_amount' => 300000, 'max_aid_amount' => 1000000]);

        $result = app(FundableProjects::class)->for($program);

        $this->assertSame([12, 42, 19], [$result['result']['min'], $result['result']['max'], $result['result']['central']]);
        $this->assertEqualsWithDelta(650000.0, $result['result']['average'], 0.001);
        $this->assertFalse($result['expected_is_manual']);
    }

    public function test_senza_dotazione_o_importi_confermati_nessun_numero(): void
    {
        $senza = app(FundableProjects::class)->for($this->bando(['total_budget' => null, 'min_aid_amount' => 300000, 'max_aid_amount' => 1000000]));
        $this->assertNull($senza['result']);
        $this->assertSame(['la dotazione'], $senza['missing']);

        $program = $this->bando(['total_budget' => 12600000, 'min_aid_amount' => null, 'max_aid_amount' => 1000000]);
        $reading = GrantProgramReading::query()->create(['tenant_id' => 'default', 'grant_program_id' => $program->id, 'status' => GrantProgramReading::TO_CONFIRM]);
        GrantProgramField::query()->create([
            'tenant_id' => 'default', 'grant_program_id' => $program->id, 'grant_program_reading_id' => $reading->id,
            'field' => 'min_aid_amount', 'value' => 300000, 'status' => GrantProgramField::PROPOSED,
        ]);

        $letto = app(FundableProjects::class)->for($program->fresh());
        $this->assertNull($letto['result']);
        $this->assertStringContainsString('da confermare', $letto['missing'][0]);
    }

    public function test_il_contributo_medio_si_cambia_senza_riaprire_la_validazione(): void
    {
        $program = $this->bando(['total_budget' => 12600000, 'min_aid_amount' => 300000, 'max_aid_amount' => 1000000]);

        $this->actingAs($this->admin)->post(route('grant-programs.expected-aid', $program), ['expected_aid_amount' => '420.000,00'])
            ->assertSessionHasNoErrors();

        $program->refresh();
        $this->assertSame(30, app(FundableProjects::class)->for($program)['result']['central']);
        $this->assertSame(ValidationState::Validata, $program->validation_state);

        $this->actingAs(User::factory()->editor()->create(['must_change_password' => false]))
            ->post(route('grant-programs.expected-aid', $program), ['expected_aid_amount' => 1])->assertForbidden();
    }

    public function test_le_pratiche_dello_studio_si_contano_e_propongono_la_media_reale(): void
    {
        $program = $this->bando(['total_budget' => 12600000, 'min_aid_amount' => 300000, 'max_aid_amount' => 1000000]);

        foreach ([['in_preparazione', 400000], ['presentata', 600000], ['rinunciata', 999999]] as [$status, $amount]) {
            GrantApplication::query()->create([
                'tenant_id' => 'default', 'client_id' => $this->azienda()->id, 'grant_program_id' => $program->id,
                'title' => 'Pratica', 'status' => $status, 'requested_aid_amount' => $amount,
            ]);
        }

        $result = app(FundableProjects::class)->for($program);

        $this->assertSame(['in_progress' => 1, 'submitted' => 1], $result['practices']);
        $this->assertSame(['average' => 500000.0, 'count' => 2], $result['real']);
        $this->assertSame(19, $result['result']['central'], 'la media reale si propone, non si applica');
    }

    // --- Confronto ---

    public function test_senza_fonte_la_cumulabilita_resta_da_verificare(): void
    {
        $a = $this->bando(['name' => 'A', 'cumulation_notes' => 'Cumulabile con altri aiuti.', 'cumulation_source' => 'Avviso, art. 9']);
        $b = $this->bando(['name' => 'B', 'cumulation_notes' => 'Cumulabile con tutto.']);
        $azienda = $this->azienda();
        $url = route('grant-programs.compare', ['bandi' => [$a->id, $b->id], 'azienda' => $azienda->id]);

        $this->actingAs($this->admin)->get($url)->assertOk()->assertInertia(fn ($page) => $page
            ->component('Grants/Fit/Compare')
            ->has('comparison.columns', 2)
            ->where('comparison.columns.0.cumulation.documented', true)
            ->where('comparison.columns.1.cumulation.documented', false)
            ->where('comparison.columns.0.fit.outcome', 'compatibile')
            ->where('comparison.cumulation.state', 'to_verify')
            ->where('comparison.cumulation.text', fn (string $text) => str_starts_with($text, 'Da verificare') && str_contains($text, '«B»')));

        // Anche con tutte le fonti, la pagina rimanda ai testi: non decide.
        $b->update(['cumulation_source' => 'Avviso, art. 4']);
        $this->actingAs($this->admin)->get($url)->assertInertia(fn ($page) => $page
            ->where('comparison.cumulation.text', fn (string $text) => ! str_contains(mb_strtolower($text), 'sono cumulabili')));
    }

    public function test_il_confronto_non_apre_l_azienda_di_un_altro(): void
    {
        $editor = User::factory()->editor()->create(['must_change_password' => false]);

        $this->actingAs($editor)->get(route('grant-programs.compare', ['azienda' => $this->azienda()->id]))->assertNotFound();
    }

    // --- Avvisi ---

    public function test_nessun_avviso_senza_conferma(): void
    {
        $azienda = $this->azienda();
        $this->persona($azienda);
        $program = $this->bando();

        $this->actingAs($this->admin)->get(route('grant-programs.fit', $program))->assertOk();
        $this->avvisa($program, [$azienda->id], ['confirmed' => false])->assertSessionHasErrors('confirmed');

        $this->assertSame(0, GrantOpportunity::query()->count());
        $this->assertSame(0, ClientNotification::query()->count());
    }

    public function test_l_avviso_confermato_arriva_una_volta_sola(): void
    {
        $azienda = $this->azienda();
        $persona = $this->persona($azienda);
        $program = $this->bando();

        $this->avvisa($program, [$azienda->id])->assertSessionHas('success');
        $this->avvisa($program, [$azienda->id])->assertSessionHas('error');

        $this->assertSame(OpportunityStatus::InviataCliente, GrantOpportunity::query()->sole()->status);
        $this->assertSame($persona->id, ClientNotification::query()->sole()->user_id);
    }

    public function test_chi_si_e_disiscritto_non_riceve_niente(): void
    {
        $azienda = $this->azienda();
        $this->persona($azienda, avvisi: false);
        $program = $this->bando();

        $this->avvisa($program, [$azienda->id])->assertSessionHas('error');
        $this->assertSame(0, ClientNotification::query()->count());
        $this->assertSame(0, GrantOpportunity::query()->count());

        // Con un collega ancora iscritto, l'avviso va solo a lui.
        $collega = $this->persona($azienda);
        $this->avvisa($program, [$azienda->id])->assertSessionHas('success');
        $this->assertSame([$collega->id], ClientNotification::query()->pluck('user_id')->all());
    }

    public function test_anche_l_invio_a_una_sola_azienda_rispetta_la_disiscrizione_e_lo_dice(): void
    {
        $azienda = $this->azienda();
        $this->persona($azienda, avvisi: false);
        $opportunity = GrantOpportunity::query()->create([
            'tenant_id' => 'default', 'client_id' => $azienda->id, 'grant_program_id' => $this->bando()->id,
            'score' => 1, 'reasons' => [], 'status' => OpportunityStatus::ApprovataStaff,
        ]);

        $this->actingAs($this->admin)->post(route('clients.opportunities.send', [$azienda, $opportunity]), ['client_message' => 'Un bando per voi.'])
            ->assertSessionHas('success', fn (string $text): bool => str_contains($text, 'senza avviso'));

        $this->assertSame(0, ClientNotification::query()->count());
    }

    public function test_la_persona_si_disiscrive_dalla_sua_area(): void
    {
        $persona = $this->persona($this->azienda());

        $this->actingAs($persona)->post(route('client-area.notifications.grants'), ['grant_notices_enabled' => false])->assertSessionHasNoErrors();

        $this->assertFalse($persona->fresh()?->grant_notices_enabled);
        $this->assertTrue($persona->fresh()?->email_digest_enabled);
    }

    public function test_si_ripete_solo_per_una_riapertura_o_una_proroga(): void
    {
        $azienda = $this->azienda();
        $this->persona($azienda);
        $program = $this->bando();
        $this->avvisa($program, [$azienda->id]);

        $cambio = fn (string $field, string $old, string $new) => GrantProgramChange::query()->create([
            'tenant_id' => 'default', 'grant_program_id' => $program->id, 'field' => $field, 'old_value' => $old, 'new_value' => $new,
        ]);

        $this->travel(1)->days();
        $cambio('deadline', '30/12/2030', '30/11/2030');
        $this->avvisa($program, [$azienda->id])->assertSessionHas('error');

        $this->travel(1)->days();
        $cambio('deadline', '30/11/2030', '31/01/2031');
        $this->avvisa($program, [$azienda->id], ['message' => 'C\'è più tempo.'])->assertSessionHas('success');

        $this->travel(1)->minutes();
        $this->avvisa($program, [$azienda->id])->assertSessionHas('error');

        $this->assertSame(2, ClientNotification::query()->count());
        $this->assertSame('C\'è più tempo.', GrantOpportunity::query()->sole()->client_message);
    }

    public function test_dopo_un_rifiuto_una_novita_si_puo_segnalare_di_nuovo(): void
    {
        $azienda = $this->azienda();
        $this->persona($azienda);
        $program = $this->bando();
        $this->avvisa($program, [$azienda->id]);
        GrantOpportunity::query()->sole()->update(['status' => OpportunityStatus::Rifiutata, 'client_decision_at' => now(), 'client_decision_note' => 'Non ora']);

        $this->travel(1)->days();
        GrantProgramChange::query()->create([
            'tenant_id' => 'default', 'grant_program_id' => $program->id, 'field' => 'status',
            'old_value' => GrantProgramStatus::Closed->label(), 'new_value' => GrantProgramStatus::Open->label(),
        ]);
        $this->avvisa($program, [$azienda->id])->assertSessionHas('success');

        $opportunity = GrantOpportunity::query()->sole();
        $this->assertSame(OpportunityStatus::InviataCliente, $opportunity->status);
        $this->assertNull($opportunity->client_decision_at);
    }

    public function test_non_si_avvisa_chi_non_ha_i_requisiti_ne_da_un_bando_chiuso(): void
    {
        $fuori = $this->azienda(['ateco_code' => '56.10.11']);
        $this->persona($fuori);
        $this->avvisa($this->bando(), [$fuori->id])->assertSessionHas('error');

        $dentro = $this->azienda();
        $this->persona($dentro);
        $this->avvisa($this->bando(['status' => GrantProgramStatus::Closed]), [$dentro->id])->assertSessionHas('error');

        $this->assertSame(0, ClientNotification::query()->count());
    }

    public function test_chi_legge_soltanto_non_avvisa_e_chi_scrive_solo_le_sue(): void
    {
        $azienda = $this->azienda();
        $this->persona($azienda);
        $program = $this->bando();

        $this->avvisa($program, [$azienda->id], as: User::factory()->viewer()->create(['must_change_password' => false]))->assertForbidden();
        $this->avvisa($program, [$azienda->id], as: User::factory()->editor()->create(['must_change_password' => false]));

        $this->assertSame(0, ClientNotification::query()->count());
    }

    #[DataProvider('messaggi')]
    public function test_il_messaggio_non_promette_il_contributo(string $message, bool $refused): void
    {
        $this->assertSame($refused, app(GrantNoticeService::class)->promises($message));
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function messaggi(): array
    {
        return [
            'garantito' => ['Un contributo garantito per voi.', true],
            'è assicurato' => ['Il finanziamento è assicurato.', true],
            'diritto' => ['Avete diritto al 50%.', true],
            'ammessi' => ['Siete già ammessi al bando.', true],
            'riceverete' => ['Riceverete il contributo in primavera.', true],
            'prudente' => ['Potreste avere i requisiti: verifichiamolo insieme.', false],
            'negazione' => ['Il contributo non garantito dipende dall\'ente.', false],
            'certificazione' => ['Contributi per certificazioni ambientali.', false],
        ];
    }

    public function test_la_bozza_non_promette_niente(): void
    {
        $service = app(GrantNoticeService::class);

        $this->assertFalse($service->promises($service->draft($this->bando())));
    }
}
