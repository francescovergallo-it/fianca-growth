<?php

namespace Tests\Feature\Grants;

use App\Enums\ExpenseNature;
use App\Models\ExpenseTaxonomyCategory;
use App\Models\ExpenseTaxonomySubcategory;
use App\Models\GrantExpenseCategory;
use App\Models\GrantExpenseCategoryMapping;
use App\Models\GrantProgram;
use App\Models\User;
use App\Services\Grants\ExpenseTaxonomyService;
use App\Services\Grants\TaxonomySheet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/**
 * Il censimento delle spese: catalogo comune e ammissibilità per bando.
 *
 * Due domande, e solo la seconda è una regola. «Che cosa è questo bene?» ha la
 * stessa risposta su ogni bando e la dà la tassonomia. «È ammissibile?» cambia
 * da avviso ad avviso e sta nella mappatura, con la nota e l'articolo.
 *
 * Tenerle separate è il punto di questa fase: mescolate, la prima risposta
 * eredita l'autorevolezza della seconda — una voce «classificata» sembra anche
 * verificata ammissibile, e nessuno rilegge l'Avviso.
 *
 * Il test con più peso è `test_l_ammissibilita_non_registrata_non_e_un_si`:
 * restituire «ammissibile» per assenza di divieto farebbe entrare spese che il
 * bando non copre, con la faccia di un dato verificato.
 */
class ExpenseTaxonomyTest extends TestCase
{
    use RefreshDatabase;

    private ExpenseTaxonomyService $taxonomy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        User::factory()->admin()->create();

        $this->taxonomy = app(ExpenseTaxonomyService::class);
    }

    private function categoria(string $nome): ExpenseTaxonomyCategory
    {
        return $this->taxonomy->upsertCategory(['code' => $nome, 'name' => $nome]);
    }

    private function sotto(
        ExpenseTaxonomyCategory $categoria,
        string $nome,
        ExpenseNature $natura = ExpenseNature::BeneFisico,
    ): ExpenseTaxonomySubcategory {
        return $this->taxonomy->upsertSubcategory($categoria, [
            'code' => $nome,
            'name' => $nome,
            'nature' => $natura->value,
        ]);
    }

    private function capitolo(string $nomeBando = 'MiniPIA'): GrantExpenseCategory
    {
        $programma = GrantProgram::query()->create([
            'tenant_id' => 'default',
            'name' => $nomeBando,
            'authority' => 'Regione Puglia',
            'is_active' => true,
        ]);

        return GrantExpenseCategory::query()->create([
            'grant_program_id' => $programma->id,
            'code' => 'macchinari',
            'name' => 'Macchinari, impianti e attrezzature',
            'sort_order' => 1,
            'is_active' => true,
        ]);
    }

    // ------------------------------------------------------------------
    // Il catalogo
    // ------------------------------------------------------------------

    public function test_il_codice_e_la_chiave_e_non_si_duplica(): void
    {
        $prima = $this->taxonomy->upsertCategory(['name' => 'Macchinari e attrezzature']);

        // Scritta diversa, stessa cosa: dal foglio arrivano entrambe.
        $dopo = $this->taxonomy->upsertCategory(['name' => 'Macchinari  e  Attrezzature']);

        /*
         * Senza la normalizzazione il primo import creerebbe tre categorie
         * identiche e nessuno saprebbe quale è quella buona.
         */
        $this->assertSame($prima->id, $dopo->id);
        $this->assertSame(1, ExpenseTaxonomyCategory::query()->count());
    }

    public function test_quello_che_entra_resta_da_validare(): void
    {
        $categoria = $this->categoria('Hardware');
        $sotto = $this->sotto($categoria, 'Computer');

        // Il foglio dice cosa, non dice «verificato su fonte».
        $this->assertSame('da_validare', $categoria->validation_state?->value);
        $this->assertSame('da_validare', $sotto->validation_state?->value);
    }

    public function test_la_natura_decide_se_serve_la_prova_di_consegna(): void
    {
        $categoria = $this->categoria('Hardware');

        $bene = $this->sotto($categoria, 'Computer', ExpenseNature::BeneFisico);
        $software = $this->sotto($categoria, 'Licenze', ExpenseNature::Software);

        /*
         * È la domanda per cui l'enum esiste: pretendere il DDT anche per un
         * software insegnerebbe a marcare «non applicabile» senza guardare,
         * che è il modo in cui una checklist smette di servire.
         */
        $this->assertTrue($bene->nature->requiresDeliveryProof());
        $this->assertFalse($software->nature->requiresDeliveryProof());
    }

    public function test_i_titoli_tecnici_sono_possibilita_e_non_requisiti(): void
    {
        $categoria = $this->categoria('Opere murarie');

        $sotto = $this->taxonomy->upsertSubcategory($categoria, [
            'name' => 'Vetrate divisorie',
            'nature' => ExpenseNature::Opera->value,
            'potential_technical_requirements' => 'SCIA (possibile); autorizzazione paesaggistica',
        ]);

        /*
         * «Possibile SCIA», non «SCIA»: le stesse vetrate possono stare in
         * edilizia libera, e un requisito aperto da sé aprirebbe pratiche
         * edilizie su interventi che non le richiedono.
         */
        $this->assertSame(
            ['SCIA (possibile)', 'autorizzazione paesaggistica'],
            $sotto->potentialTechnicalRequirements()
        );
    }

    // ------------------------------------------------------------------
    // Le tolleranze
    // ------------------------------------------------------------------

    public function test_senza_tolleranza_dichiarata_ogni_scostamento_e_rilevante(): void
    {
        $sotto = $this->sotto($this->categoria('Arredi'), 'Arredi generici');

        /*
         * Null non vuol dire «va bene tutto»: vuol dire che nessuno ha deciso
         * una soglia, e finché non la decide ogni differenza va guardata.
         */
        $this->assertFalse($sotto->hasTolerance());
        $this->assertFalse($sotto->withinTolerance(1000.0, 1000.01));
        $this->assertTrue($sotto->withinTolerance(1000.0, 1000.0));
    }

    public function test_la_tolleranza_in_euro_vale_fino_alla_soglia(): void
    {
        $sotto = $this->taxonomy->upsertSubcategory($this->categoria('Arredi'), [
            'name' => 'Arredi generici',
            'default_tolerance_amount' => '100',
        ]);

        // L'esempio della riunione: 100 irrilevante, 101 rilevante.
        $this->assertTrue($sotto->withinTolerance(10000.0, 10100.0));
        $this->assertFalse($sotto->withinTolerance(10000.0, 10101.0));
    }

    public function test_la_tolleranza_in_percentuale_funziona_accanto_a_quella_in_euro(): void
    {
        $sotto = $this->taxonomy->upsertSubcategory($this->categoria('Opere'), [
            'name' => 'Opere varie',
            'default_tolerance_amount' => '100',
            'default_tolerance_percent' => '2',
        ]);

        // 2% di 100.000 = 2.000: la percentuale è più larga dell'importo, e
        // basta che una delle due sia rispettata.
        $this->assertTrue($sotto->withinTolerance(100000.0, 101500.0));
        $this->assertFalse($sotto->withinTolerance(100000.0, 103000.0));
    }

    public function test_il_numero_scritto_all_italiana_si_legge(): void
    {
        $sotto = $this->taxonomy->upsertSubcategory($this->categoria('Opere'), [
            'name' => 'Opere varie',
            'default_tolerance_amount' => '1.250,50',
        ]);

        // Dal foglio arriva «1.250,50»: rifiutarlo scarterebbe righe
        // compilate bene.
        $this->assertSame(1250.5, (float) $sotto->default_tolerance_amount);
    }

    public function test_dalla_rotta_la_soglia_in_euro_all_italiana_si_salva_giusta(): void
    {
        $admin = User::factory()->admin()->create(['must_change_password' => false]);
        $categoria = $this->categoria('Arredi');

        $this->actingAs($admin)
            ->post(route('taxonomy.subcategories.store', $categoria), [
                'name' => 'Arredi generici',
                'nature' => ExpenseNature::BeneFisico->value,
                'default_tolerance_amount' => '1.800,25',
            ])
            ->assertSessionHasNoErrors();

        $sotto = ExpenseTaxonomySubcategory::query()->latest('id')->firstOrFail();

        // Il doppio passaggio controller + servizio non deve moltiplicare per
        // cento: «1.800,25» è milleottocento e venticinque, non 180025.
        $this->assertEqualsWithDelta(1800.25, (float) $sotto->default_tolerance_amount, 0.001);
    }

    // ------------------------------------------------------------------
    // L'ammissibilità per bando
    // ------------------------------------------------------------------

    public function test_l_ammissibilita_non_registrata_non_e_un_si(): void
    {
        $capitolo = $this->capitolo();
        $categoria = $this->categoria('Opere murarie');
        $sotto = $this->sotto($categoria, 'Vetrate divisorie', ExpenseNature::Opera);

        $esito = $this->taxonomy->eligibility(
            (int) $capitolo->grant_program_id,
            $sotto
        );

        /*
         * Il test con più peso del file.
         *
         * Restituire «ammissibile» per assenza di divieto farebbe entrare
         * spese che il bando non copre, con la faccia di un dato verificato.
         * «Non registrata» è la risposta che manda a leggere l'Avviso.
         */
        $this->assertSame('unknown', $esito['status']);
        $this->assertStringContainsString('non è ancora stata registrata', $esito['message']);
        $this->assertStringContainsString('non vuol dire', $esito['message']);
    }

    public function test_la_riga_specifica_vince_su_quella_generica(): void
    {
        $capitolo = $this->capitolo();
        $categoria = $this->categoria('Opere murarie');
        $vetrate = $this->sotto($categoria, 'Vetrate divisorie', ExpenseNature::Opera);
        $tettoie = $this->sotto($categoria, 'Tettoie', ExpenseNature::Opera);

        // Tutta la categoria è ammissibile...
        $this->taxonomy->setEligibility($capitolo, $categoria, null, [
            'is_eligible' => true,
            'source_reference' => 'Avviso art. 7',
        ]);

        // ...tranne le vetrate.
        $this->taxonomy->setEligibility($capitolo, $categoria, $vetrate, [
            'is_eligible' => false,
            'eligibility_note' => 'escluse dall\'Avviso',
            'source_reference' => 'Avviso art. 7 c. 3',
        ]);

        $programma = (int) $capitolo->grant_program_id;

        /*
         * È il caso «la categoria sì, ma questa voce no», che è quello che fa
         * cadere le domande: se vincesse la generica, la voce esclusa
         * risulterebbe ammissibile.
         */
        $this->assertSame('not_eligible', $this->taxonomy->eligibility($programma, $vetrate)['status']);
        $this->assertSame('eligible', $this->taxonomy->eligibility($programma, $tettoie)['status']);
    }

    public function test_l_ammissibilita_di_un_bando_non_vale_per_un_altro(): void
    {
        $capitoloA = $this->capitolo('MiniPIA');
        $capitoloB = $this->capitolo('TecnoNidi');

        $categoria = $this->categoria('Comunicazione');
        $sotto = $this->sotto($categoria, 'Attività di comunicazione', ExpenseNature::Servizio);

        $this->taxonomy->setEligibility($capitoloA, $categoria, $sotto, ['is_eligible' => true]);

        $this->assertSame(
            'eligible',
            $this->taxonomy->eligibility((int) $capitoloA->grant_program_id, $sotto)['status']
        );

        // Sull'altro bando nessuno ha deciso: resta «unknown», non «sì».
        $this->assertSame(
            'unknown',
            $this->taxonomy->eligibility((int) $capitoloB->grant_program_id, $sotto)['status']
        );
    }

    public function test_una_sottocategoria_di_un_altra_categoria_non_si_mappa(): void
    {
        $capitolo = $this->capitolo();
        $hardware = $this->categoria('Hardware');
        $software = $this->categoria('Software');
        $computer = $this->sotto($hardware, 'Computer');

        /*
         * Senza il controllo si potrebbe dichiarare ammissibile «Computer»
         * sotto «Software»: la riga esisterebbe e l'ammissibilità risulterebbe
         * decisa su una coppia che non esiste.
         */
        $this->expectExceptionMessage('non appartiene alla categoria');

        $this->taxonomy->setEligibility($capitolo, $software, $computer, ['is_eligible' => true]);
    }

    // ------------------------------------------------------------------
    // Niente si cancella
    // ------------------------------------------------------------------

    public function test_una_sottocategoria_in_uso_si_disattiva_e_non_si_cancella(): void
    {
        $capitolo = $this->capitolo();
        $categoria = $this->categoria('Hardware');
        $sotto = $this->sotto($categoria, 'Computer');

        $this->taxonomy->setEligibility($capitolo, $categoria, $sotto, ['is_eligible' => true]);

        $esito = $this->taxonomy->removeSubcategory($sotto);

        /*
         * Cancellarla lascerebbe righe di fattura senza classificazione su
         * pratiche già rendicontate, e il danno si vedrebbe a un controllo.
         */
        $this->assertSame('deactivated', $esito);
        $this->assertFalse($sotto->fresh()->is_active);
        $this->assertNotNull(ExpenseTaxonomySubcategory::query()->find($sotto->id));
    }

    public function test_una_sottocategoria_mai_usata_si_elimina(): void
    {
        $sotto = $this->sotto($this->categoria('Hardware'), 'Voce sbagliata');

        $this->assertSame('deleted', $this->taxonomy->removeSubcategory($sotto));
        $this->assertNull(ExpenseTaxonomySubcategory::query()->find($sotto->id));
    }

    public function test_i_duplicati_si_uniscono_spostando_voci_e_mappature(): void
    {
        $capitolo = $this->capitolo();
        $categoria = $this->categoria('Macchinari');

        $superstite = $this->sotto($categoria, 'Scaffalature');
        $duplicata = $this->sotto($categoria, 'Scaffalature metalliche');

        $this->taxonomy->upsertItem($duplicata, ['name' => 'Scaffalatura 5 ripiani']);
        $this->taxonomy->setEligibility($capitolo, $categoria, $duplicata, ['is_eligible' => true]);

        $esito = $this->taxonomy->mergeSubcategories($superstite, $duplicata);

        $this->assertSame(1, $esito['items_moved']);
        $this->assertSame(1, $esito['mappings_moved']);
        $this->assertFalse($duplicata->fresh()->is_active);
        $this->assertStringContainsString('Unita a', (string) $duplicata->fresh()->notes);
    }

    public function test_l_unione_non_sovrascrive_una_mappatura_in_conflitto(): void
    {
        $capitolo = $this->capitolo();
        $categoria = $this->categoria('Macchinari');

        $superstite = $this->sotto($categoria, 'Scaffalature');
        $duplicata = $this->sotto($categoria, 'Scaffalature metalliche');

        // Due risposte diverse sullo stesso capitolo.
        $this->taxonomy->setEligibility($capitolo, $categoria, $superstite, ['is_eligible' => true]);
        $this->taxonomy->setEligibility($capitolo, $categoria, $duplicata, ['is_eligible' => false]);

        $esito = $this->taxonomy->mergeSubcategories($superstite, $duplicata);

        /*
         * Due righe sullo stesso capitolo darebbero un'ammissibilità che
         * dipende dall'ordine di lettura: cambierebbe senza che nessuno abbia
         * cambiato niente. Quella in conflitto si scarta e si conta.
         */
        $this->assertSame(0, $esito['mappings_moved']);
        $this->assertSame(1, $esito['mappings_skipped']);
        $this->assertSame(
            'eligible',
            $this->taxonomy->eligibility((int) $capitolo->grant_program_id, $superstite)['status']
        );
    }

    // ------------------------------------------------------------------
    // La ricerca
    // ------------------------------------------------------------------

    public function test_si_cerca_per_nome_e_per_parola_chiave(): void
    {
        $categoria = $this->categoria('Hardware');
        $sotto = $this->sotto($categoria, 'Periferiche di stampa');

        $this->taxonomy->upsertItem($sotto, [
            'name' => 'Plotter',
            'keywords' => 'plotter; stampante grande formato',
        ]);

        // Chi cerca «plotter» non sa che la sottocategoria si chiama
        // «Periferiche di stampa»: vuole la riga su cui classificare.
        $risultati = $this->taxonomy->search('plotter');

        $this->assertCount(1, $risultati);
        $this->assertSame($sotto->id, $risultati[0]['subcategory_id']);
        $this->assertSame(['Plotter'], $risultati[0]['matched_items']);
    }

    public function test_la_parola_chiave_si_confronta_su_parola_intera(): void
    {
        $sotto = $this->sotto($this->categoria('Arredi'), 'Arredi generici');

        $voce = $this->taxonomy->upsertItem($sotto, ['name' => 'Arredo', 'keywords' => 'arredo']);

        /*
         * «arredo» dentro «riarredo» non è una corrispondenza. Una
         * corrispondenza falsa costa più di una mancata: la prima passa
         * inosservata, la seconda finisce nella coda da abbinare.
         */
        $this->assertTrue($voce->matches('fornitura di arredo per ufficio'));
        $this->assertFalse($voce->matches('servizio di riarredo locali'));
    }

    public function test_le_voci_disattivate_non_si_propongono(): void
    {
        $categoria = $this->categoria('Hardware');
        $sotto = $this->sotto($categoria, 'Computer');

        $sotto->update(['is_active' => false]);

        $this->assertSame([], $this->taxonomy->search('Computer'));
    }

    // ------------------------------------------------------------------
    // Il foglio: andata e ritorno
    // ------------------------------------------------------------------

    public function test_il_foglio_esce_con_tutti_i_fogli_e_le_istruzioni(): void
    {
        $categoria = $this->categoria('Hardware');
        $this->sotto($categoria, 'Computer');

        $file = sys_get_temp_dir().'/censimento-'.uniqid().'.xlsx';

        app(TaxonomySheet::class)->export($file);

        $libro = IOFactory::load($file);

        $titoli = array_map(
            fn ($f) => $f->getTitle(),
            $libro->getAllSheets()
        );

        $this->assertSame(['Istruzioni', 'Tassonomia', 'Ammissibilità', 'Valori ammessi'], $titoli);

        // Il foglio si apre e contiene la riga: un export verificato solo dal
        // fatto che il file esiste non dice niente.
        $righe = $libro->getSheetByName('Tassonomia')->toArray(null, true, false, false);
        $this->assertSame('Computer', $righe[1][3]);

        @unlink($file);
    }

    public function test_reimportare_lo_stesso_foglio_aggiorna_e_non_duplica(): void
    {
        $categoria = $this->categoria('Hardware');
        $this->sotto($categoria, 'Computer');
        $this->sotto($categoria, 'Monitor');

        $file = sys_get_temp_dir().'/censimento-'.uniqid().'.xlsx';
        app(TaxonomySheet::class)->export($file);

        $esito = app(TaxonomySheet::class)->import($file);

        $this->assertSame(0, $esito['taxonomy']['created']);
        $this->assertSame(2, $esito['taxonomy']['updated']);
        $this->assertSame(2, ExpenseTaxonomySubcategory::query()->count());

        @unlink($file);
    }

    public function test_le_colonne_si_leggono_per_intestazione_non_per_posizione(): void
    {
        $file = $this->foglioDiProva([
            // Colonne in ordine diverso, più una colonna estranea in mezzo:
            // chi compila sposta le colonne e ne aggiunge delle sue.
            ['Sottocategoria', 'Appunti miei', 'Categoria', 'Natura'],
            ['Vetrate divisorie', 'da ricontrollare', 'Opere murarie', 'opera'],
        ]);

        $esito = app(TaxonomySheet::class)->import($file);

        $this->assertSame(1, $esito['taxonomy']['created']);

        $sotto = ExpenseTaxonomySubcategory::query()->where('name', 'Vetrate divisorie')->first();

        $this->assertNotNull($sotto);
        $this->assertSame(ExpenseNature::Opera, $sotto->nature);
        $this->assertSame('Opere murarie', $sotto->category?->name);

        @unlink($file);
    }

    public function test_una_riga_vuota_non_e_un_problema(): void
    {
        $file = $this->foglioDiProva([
            ['Categoria', 'Sottocategoria'],
            ['Hardware', 'Computer'],
            ['', ''],
            ['Hardware', 'Monitor'],
        ]);

        $esito = app(TaxonomySheet::class)->import($file);

        // Ogni foglio compilato a mano ha una riga bianca: contarla come
        // difetto farebbe sembrare difettoso ogni import.
        $this->assertSame(0, $esito['taxonomy']['skipped']);
        $this->assertSame([], $esito['taxonomy']['problems']);
        $this->assertSame(2, ExpenseTaxonomySubcategory::query()->count());

        @unlink($file);
    }

    public function test_la_prova_a_vuoto_non_scrive_niente(): void
    {
        $file = $this->foglioDiProva([
            ['Categoria', 'Sottocategoria'],
            ['Hardware', 'Computer'],
        ]);

        $esito = app(TaxonomySheet::class)->import($file, null, true);

        $this->assertTrue($esito['dry_run']);
        $this->assertSame(1, $esito['taxonomy']['created']);

        /*
         * Su un censimento di centinaia di righe, scoprire i problemi DOPO
         * averli scritti significa correggerli nel database invece che nel
         * foglio - e il foglio resta la fonte.
         */
        $this->assertSame(0, ExpenseTaxonomySubcategory::query()->count());

        @unlink($file);
    }

    public function test_l_ammissibilita_non_compilata_viene_scartata_e_spiegata(): void
    {
        $capitolo = $this->capitolo();
        $categoria = $this->categoria('Hardware');
        $this->sotto($categoria, 'Computer');

        $file = $this->foglioDiProva(
            [['Categoria', 'Sottocategoria'], ['Hardware', 'Computer']],
            [
                [
                    'Bando',
                    'Capitolo di spesa del bando',
                    'Categoria (codice)',
                    'Sottocategoria (codice)',
                    'Ammissibile',
                ],
                ['MiniPIA', $capitolo->name, 'hardware', 'computer', ''],
            ]
        );

        $esito = app(TaxonomySheet::class)->import($file);

        /*
         * La riga che qualcuno non ha compilato non diventa un «sì».
         * Trattarla come ammissibile farebbe entrare un'ammissibilità che
         * nessuno ha dichiarato, con la faccia di un dato verificato.
         */
        $this->assertSame(0, $esito['eligibility']['created']);
        $this->assertSame(1, $esito['eligibility']['skipped']);
        $this->assertStringContainsString(
            'Vuoto non vuol dire ammissibile',
            implode(' ', $esito['eligibility']['problems'])
        );
        $this->assertSame(0, GrantExpenseCategoryMapping::query()->count());

        @unlink($file);
    }

    public function test_l_ammissibilita_compilata_entra_con_fonte_e_stato(): void
    {
        $capitolo = $this->capitolo();
        $categoria = $this->categoria('Hardware');
        $this->sotto($categoria, 'Computer');

        $file = $this->foglioDiProva(
            [['Categoria', 'Sottocategoria'], ['Hardware', 'Computer']],
            [
                [
                    'Bando',
                    'Capitolo di spesa del bando',
                    'Categoria (codice)',
                    'Sottocategoria (codice)',
                    'Ammissibile',
                    'Nota',
                    'Fonte (articolo dell\'Avviso)',
                ],
                ['MiniPIA', $capitolo->name, 'hardware', 'computer', 'sì', 'entro il 20%', 'art. 7 c. 2'],
            ]
        );

        $esito = app(TaxonomySheet::class)->import($file);

        $this->assertSame(1, $esito['eligibility']['created']);

        $mappatura = GrantExpenseCategoryMapping::query()->first();

        $this->assertNotNull($mappatura);
        $this->assertTrue($mappatura->is_eligible);
        $this->assertSame('art. 7 c. 2', $mappatura->source_reference);
        $this->assertSame('da_validare', $mappatura->validation_state?->value);

        @unlink($file);
    }

    public function test_un_bando_sconosciuto_viene_scartato_con_il_motivo(): void
    {
        $file = $this->foglioDiProva(
            [['Categoria', 'Sottocategoria'], ['Hardware', 'Computer']],
            [
                ['Bando', 'Capitolo di spesa del bando', 'Categoria (codice)', 'Ammissibile'],
                ['Bando che non esiste', 'Macchinari', 'hardware', 'sì'],
            ]
        );

        $esito = app(TaxonomySheet::class)->import($file);

        $this->assertSame(1, $esito['eligibility']['skipped']);
        $this->assertStringContainsString(
            'non trovato in catalogo',
            implode(' ', $esito['eligibility']['problems'])
        );

        @unlink($file);
    }

    /**
     * Scrive un foglio di prova con le intestazioni indicate.
     *
     * @param  array<int, array<int, string>>  $tassonomia
     * @param  array<int, array<int, string>>|null  $ammissibilita
     */
    private function foglioDiProva(array $tassonomia, ?array $ammissibilita = null): string
    {
        $libro = new Spreadsheet;

        $foglio = $libro->getActiveSheet();
        $foglio->setTitle('Tassonomia');
        $foglio->fromArray($tassonomia, null, 'A1');

        if ($ammissibilita !== null) {
            $secondo = $libro->createSheet();
            $secondo->setTitle('Ammissibilità');
            $secondo->fromArray($ammissibilita, null, 'A1');
        }

        $file = sys_get_temp_dir().'/prova-'.uniqid().'.xlsx';

        (new Xlsx($libro))->save($file);

        return $file;
    }
}
