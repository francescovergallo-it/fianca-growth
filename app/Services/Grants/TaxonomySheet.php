<?php

namespace App\Services\Grants;

use App\Enums\ExpenseNature;
use App\Models\ExpenseTaxonomyCategory;
use App\Models\ExpenseTaxonomyItem;
use App\Models\ExpenseTaxonomySubcategory;
use App\Models\GrantExpenseCategory;
use App\Models\GrantExpenseCategoryMapping;
use App\Models\GrantProgram;
use App\Models\User;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;

/**
 * Il censimento su foglio: esportazione e importazione.
 *
 * Perché passa da Excel
 * ---------------------
 * Il censimento lo compila la consulente, e lo compila su un foglio: è il
 * modo in cui lavora, e pretendere centinaia di voci inserite una per una in
 * un'interfaccia web significherebbe non averle. Il foglio esce dalla
 * piattaforma già strutturato, si riempie, e torna.
 *
 * Le tre regole che tengono in piedi l'andata e ritorno
 * -----------------------------------------------------
 * 1. **il codice è la chiave.** Reimportare lo stesso foglio aggiorna, non
 *    duplica. Senza, il secondo import creerebbe un catalogo doppio e nessuno
 *    saprebbe quale riga è quella buona;
 * 2. **si legge per intestazione, non per posizione.** Chi compila aggiunge
 *    una colonna, sposta le sue note, riordina: leggere la terza colonna
 *    perché «è la terza» produce dati sbagliati che sembrano giusti;
 * 3. **l'import dice che cosa ha fatto, riga per riga.** Un import che
 *    risponde «fatto» senza un conteggio nasconde le righe scartate, e le
 *    righe scartate sono esattamente quelle su cui c'era un problema.
 *
 * Un import non è una validazione
 * -------------------------------
 * Tutto quello che entra resta `da_validare`, anche se il foglio arriva dalla
 * consulente. Il foglio dice cosa, non dice «verificato su fonte»: quello è
 * un atto separato, con un nome e una data.
 */
class TaxonomySheet
{
    public function __construct(private readonly ExpenseTaxonomyService $taxonomy) {}

    /** Intestazioni del foglio delle sottocategorie: l'ordine è solo estetico. */
    private const COLONNE_TASSONOMIA = [
        'Categoria (codice)',
        'Categoria',
        'Sottocategoria (codice)',
        'Sottocategoria',
        'Natura',
        'Titoli tecnici possibili',
        'Tolleranza in euro',
        'Tolleranza in %',
        'Beni o servizi tipo',
        'Sinonimi e parole chiave',
        'Attiva',
        'Note',
        'Stato',
    ];

    private const COLONNE_AMMISSIBILITA = [
        'Bando',
        'Capitolo di spesa del bando',
        'Categoria (codice)',
        'Sottocategoria (codice)',
        'Ammissibile',
        'Nota',
        'Fonte (articolo dell\'Avviso)',
        'Stato',
    ];

    // ------------------------------------------------------------------
    // Esportazione
    // ------------------------------------------------------------------

    /**
     * Scrive il foglio del censimento, da compilare o da rileggere.
     */
    public function export(string $destinazione, ?int $grantProgramId = null): string
    {
        $libro = new Spreadsheet;
        $libro->getProperties()
            ->setTitle('Censimento delle spese — FIANCA Growth')
            ->setDescription(
                'Tassonomia comune delle spese e ammissibilità per bando. '
                .'Il codice è la chiave: reimportando lo stesso foglio le righe si aggiornano.'
            );

        $this->foglioIstruzioni($libro->getActiveSheet());
        $this->foglioTassonomia($libro->createSheet());
        $this->foglioAmmissibilita($libro->createSheet(), $grantProgramId);
        $this->foglioNature($libro->createSheet());

        $libro->setActiveSheetIndex(0);

        $cartella = dirname($destinazione);

        if (! is_dir($cartella) && ! mkdir($cartella, 0775, true) && ! is_dir($cartella)) {
            throw new RuntimeException("Non riesco a creare la cartella {$cartella}.");
        }

        (new Xlsx($libro))->save($destinazione);

        return $destinazione;
    }

    private function foglioIstruzioni(Worksheet $foglio): void
    {
        $foglio->setTitle('Istruzioni');

        $righe = [
            ['Censimento delle spese — come si compila'],
            [''],
            ['Due domande diverse, e solo la seconda è una regola:'],
            ['• «che cosa è questo bene?» — risposta uguale su ogni bando, foglio «Tassonomia»;'],
            ['• «è ammissibile?» — risposta che cambia da avviso ad avviso, foglio «Ammissibilità».'],
            [''],
            ['Tenerle separate è il punto: mescolate, una voce classificata sembra anche'],
            ['verificata ammissibile, e nessuno rilegge l\'Avviso.'],
            [''],
            ['Come funziona l\'andata e ritorno'],
            ['1. il CODICE è la chiave. Reimportando lo stesso foglio le righe si aggiornano,'],
            ['   non si duplicano. Il codice si può lasciare vuoto: lo genera il sistema dal nome.'],
            ['2. le colonne si leggono per INTESTAZIONE: si possono spostare, e si possono'],
            ['   aggiungere colonne proprie senza rompere l\'import.'],
            ['3. l\'import riporta quante righe ha creato, aggiornate e scartate, e perché.'],
            [''],
            ['Cosa NON fa l\'import'],
            ['Non valida niente. Tutto quello che entra resta «da validare», anche se il foglio'],
            ['arriva da chi se ne occupa: il foglio dice cosa, non dice «verificato su fonte».'],
            ['La validazione è un atto separato, con un nome e una data.'],
            [''],
            ['Le colonne obbligatorie'],
            ['Tassonomia: «Categoria» e «Sottocategoria» (i nomi bastano).'],
            ['Ammissibilità: «Bando», «Capitolo di spesa del bando», «Categoria (codice)»,'],
            ['«Ammissibile» (sì/no). La sottocategoria si lascia vuota per dire «tutta la categoria».'],
            [''],
            ['Un avvertimento sulle tolleranze'],
            ['Le colonne di tolleranza si lasciano VUOTE se nessuno ha deciso una soglia.'],
            ['Vuoto significa «ogni scostamento è rilevante», che è il verso prudente.'],
            ['Un numero messo a caso fa passare in silenzio differenze che nessuno ha accettato.'],
        ];

        foreach ($righe as $i => $riga) {
            $foglio->fromArray($riga, null, 'A'.($i + 1));
        }

        $foglio->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $foglio->getColumnDimension('A')->setWidth(95);
        $foglio->getStyle('A1:A'.count($righe))->getAlignment()->setWrapText(false);
    }

    private function foglioTassonomia(Worksheet $foglio): void
    {
        $foglio->setTitle('Tassonomia');
        $this->intestazione($foglio, self::COLONNE_TASSONOMIA);

        $riga = 2;

        $categorie = ExpenseTaxonomyCategory::query()
            ->with(['subcategories.items'])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        foreach ($categorie as $categoria) {
            if ($categoria->subcategories->isEmpty()) {
                // Una categoria senza sottocategorie esce comunque: è una riga
                // da compilare, e se non uscisse sembrerebbe inesistente.
                $foglio->fromArray([
                    $categoria->code,
                    $categoria->name,
                    '',
                    '',
                    '',
                    '',
                    '',
                    '',
                    '',
                    '',
                    $categoria->is_active ? 'sì' : 'no',
                    '',
                    $categoria->validation_state?->value,
                ], null, 'A'.$riga);

                $riga++;

                continue;
            }

            foreach ($categoria->subcategories as $sotto) {
                $foglio->fromArray([
                    $categoria->code,
                    $categoria->name,
                    $sotto->code,
                    $sotto->name,
                    $sotto->nature->value,
                    implode('; ', $sotto->potentialTechnicalRequirements()),
                    $sotto->default_tolerance_amount,
                    $sotto->default_tolerance_percent,
                    $sotto->items->pluck('name')->implode('; '),
                    $sotto->items
                        ->flatMap(fn (ExpenseTaxonomyItem $v): array => array_merge(
                            (array) ($v->synonyms ?? []),
                            (array) ($v->keywords ?? [])
                        ))
                        ->unique()
                        ->implode('; '),
                    $sotto->is_active ? 'sì' : 'no',
                    $sotto->notes,
                    $sotto->validation_state?->value,
                ], null, 'A'.$riga);

                $riga++;
            }
        }

        $this->larghezze($foglio, [18, 30, 20, 30, 14, 28, 16, 14, 40, 40, 8, 30, 14]);
    }

    private function foglioAmmissibilita(Worksheet $foglio, ?int $grantProgramId): void
    {
        $foglio->setTitle('Ammissibilità');
        $this->intestazione($foglio, self::COLONNE_AMMISSIBILITA);

        $riga = 2;

        $mappature = GrantExpenseCategoryMapping::query()
            ->whereHas('grantCategory.program')
            ->with(['grantCategory.program', 'taxonomyCategory', 'taxonomySubcategory'])
            ->when(
                $grantProgramId !== null,
                fn ($q) => $q->whereHas(
                    'grantCategory',
                    fn ($qq) => $qq->where('grant_program_id', $grantProgramId)
                )
            )
            ->get();

        foreach ($mappature as $mappatura) {
            $foglio->fromArray([
                $mappatura->grantCategory?->program?->name,
                $mappatura->grantCategory?->name,
                $mappatura->taxonomyCategory?->code,
                $mappatura->taxonomySubcategory?->code,
                $mappatura->is_eligible ? 'sì' : 'no',
                $mappatura->eligibility_note,
                $mappatura->source_reference,
                $mappatura->validation_state?->value,
            ], null, 'A'.$riga);

            $riga++;
        }

        /*
         * Un foglio vuoto non si consegna vuoto.
         *
         * Se non c'è ancora nessuna mappatura si scrivono i capitoli dei
         * bandi attivi con l'ammissibilità da compilare: un foglio con le sole
         * intestazioni fa pensare che non ci sia niente da fare.
         */
        if ($mappature->isEmpty()) {
            $capitoli = GrantExpenseCategory::query()
                // I capitoli non hanno uno studio: lo prendono dal bando.
                ->whereHas('program')
                ->with('program')
                ->when(
                    $grantProgramId !== null,
                    fn ($q) => $q->where('grant_program_id', $grantProgramId)
                )
                ->orderBy('grant_program_id')
                ->orderBy('sort_order')
                ->get();

            foreach ($capitoli as $capitolo) {
                $foglio->fromArray([
                    $capitolo->program?->name,
                    $capitolo->name,
                    '',
                    '',
                    '',
                    '',
                    '',
                    '',
                ], null, 'A'.$riga);

                $riga++;
            }
        }

        $this->larghezze($foglio, [26, 34, 20, 22, 12, 40, 30, 14]);
    }

    private function foglioNature(Worksheet $foglio): void
    {
        $foglio->setTitle('Valori ammessi');
        $this->intestazione($foglio, ['Natura', 'Significato', 'Serve la prova di consegna?']);

        $riga = 2;

        foreach (ExpenseNature::cases() as $natura) {
            $foglio->fromArray([
                $natura->value,
                $natura->label(),
                $natura->requiresDeliveryProof() ? 'sì (DDT o fattura accompagnatoria)' : 'no',
            ], null, 'A'.$riga);

            $riga++;
        }

        $foglio->fromArray([''], null, 'A'.($riga + 1));
        $foglio->fromArray(
            ['La natura decide quali documenti chiede il ciclo documentale.'],
            null,
            'A'.($riga + 2)
        );
        $foglio->fromArray(
            ['Pretendere il DDT anche per un software insegnerebbe a marcare «non applicabile» senza guardare.'],
            null,
            'A'.($riga + 3)
        );

        $this->larghezze($foglio, [18, 30, 40]);
    }

    /**
     * @param  array<int, string>  $colonne
     */
    private function intestazione(Worksheet $foglio, array $colonne): void
    {
        $foglio->fromArray($colonne, null, 'A1');

        // PhpSpreadsheet 5 non ha piu' getCellByColumnAndRow: la lettera di
        // colonna si calcola dall'indice.
        $ultima = Coordinate::stringFromColumnIndex(count($colonne)).'1';

        $foglio->getStyle('A1:'.$ultima)->getFont()->setBold(true);
        $foglio->getStyle('A1:'.$ultima)->getFill()
            ->setFillType(Fill::FILL_SOLID)
            ->getStartColor()->setRGB('EEF2FF');
        $foglio->getStyle('A1:'.$ultima)->getAlignment()
            ->setVertical(Alignment::VERTICAL_CENTER)
            ->setWrapText(true);

        $foglio->freezePane('A2');
    }

    /**
     * @param  array<int, int>  $larghezze
     */
    private function larghezze(Worksheet $foglio, array $larghezze): void
    {
        foreach ($larghezze as $i => $larghezza) {
            $foglio->getColumnDimension(Coordinate::stringFromColumnIndex($i + 1))
                ->setWidth($larghezza);
        }
    }

    // ------------------------------------------------------------------
    // Importazione
    // ------------------------------------------------------------------

    /**
     * Legge un foglio compilato e aggiorna il censimento.
     *
     * @return array<string, mixed>
     */
    public function import(string $percorso, ?User $attore = null, bool $dryRun = false): array
    {
        if (! is_file($percorso)) {
            throw new RuntimeException("File non trovato: {$percorso}");
        }

        $libro = IOFactory::load($percorso);

        $esito = [
            'dry_run' => $dryRun,
            'taxonomy' => ['created' => 0, 'updated' => 0, 'skipped' => 0, 'problems' => []],
            'eligibility' => ['created' => 0, 'updated' => 0, 'skipped' => 0, 'problems' => []],
        ];

        $foglioTassonomia = $libro->getSheetByName('Tassonomia');

        if ($foglioTassonomia !== null) {
            $esito['taxonomy'] = $this->importaTassonomia($foglioTassonomia, $dryRun, $attore);
        } else {
            $esito['taxonomy']['problems'][] = 'Foglio «Tassonomia» non trovato.';
        }

        $foglioAmmissibilita = $libro->getSheetByName('Ammissibilità');

        if ($foglioAmmissibilita !== null) {
            $esito['eligibility'] = $this->importaAmmissibilita($foglioAmmissibilita, $dryRun);
        }

        return $esito;
    }

    /**
     * @return array<string, mixed>
     */
    private function importaTassonomia(Worksheet $foglio, bool $dryRun, ?User $attore = null): array
    {
        $righe = $foglio->toArray(null, true, false, false);
        $mappa = $this->mappaColonne(array_shift($righe) ?? []);

        $creati = 0;
        $aggiornati = 0;
        $scartati = 0;
        $problemi = [];

        $numeroRiga = 1;

        foreach ($righe as $riga) {
            $numeroRiga++;

            $nomeCategoria = trim((string) $this->valore($riga, $mappa, 'categoria'));
            $codiceCategoria = trim((string) $this->valore($riga, $mappa, 'categoria (codice)'));
            $nomeSotto = trim((string) $this->valore($riga, $mappa, 'sottocategoria'));

            if ($nomeCategoria === '' && $codiceCategoria === '') {
                // Riga vuota: si salta senza contarla come problema, altrimenti
                // ogni foglio con una riga bianca sembrerebbe difettoso.
                continue;
            }

            try {
                $categoria = $dryRun
                    ? ExpenseTaxonomyCategory::query()
                        ->where('code', $this->taxonomy->normalizeCode($codiceCategoria ?: $nomeCategoria))
                        ->first()
                    : $this->taxonomy->upsertCategory([
                        'code' => $codiceCategoria ?: $nomeCategoria,
                        'name' => $nomeCategoria ?: $codiceCategoria,
                    ]);

                if ($nomeSotto === '') {
                    // Riga di sola categoria: legittima, non è un errore.
                    $categoria === null ? $creati++ : $aggiornati++;

                    continue;
                }

                if ($dryRun) {
                    $codice = $this->taxonomy->normalizeCode(
                        trim((string) $this->valore($riga, $mappa, 'sottocategoria (codice)')) ?: $nomeSotto
                    );

                    ExpenseTaxonomySubcategory::query()->where('code', $codice)->exists()
                        ? $aggiornati++
                        : $creati++;

                    continue;
                }

                $codiceSotto = trim((string) $this->valore($riga, $mappa, 'sottocategoria (codice)'));
                $esisteva = $codiceSotto !== '' && ExpenseTaxonomySubcategory::query()
                    ->where('code', $this->taxonomy->normalizeCode($codiceSotto))
                    ->exists();

                $sotto = $this->taxonomy->upsertSubcategory($categoria, [
                    'code' => $codiceSotto ?: $nomeSotto,
                    'name' => $nomeSotto,
                    'nature' => $this->valore($riga, $mappa, 'natura'),
                    'potential_technical_requirements' => $this->valore($riga, $mappa, 'titoli tecnici possibili'),
                    'default_tolerance_amount' => $this->valore($riga, $mappa, 'tolleranza in euro'),
                    'default_tolerance_percent' => $this->valore($riga, $mappa, 'tolleranza in %'),
                    'is_active' => $this->booleano($this->valore($riga, $mappa, 'attiva'), true),
                    'notes' => $this->valore($riga, $mappa, 'note'),
                ], $attore);

                $esisteva ? $aggiornati++ : $creati++;

                $this->importaVoci($sotto, $riga, $mappa);
            } catch (RuntimeException $errore) {
                $scartati++;
                $problemi[] = sprintf('riga %d: %s', $numeroRiga, $errore->getMessage());
            }
        }

        return [
            'created' => $creati,
            'updated' => $aggiornati,
            'skipped' => $scartati,
            'problems' => $problemi,
        ];
    }

    /**
     * I beni e servizi tipo, dalla colonna con i punti e virgola.
     *
     * @param  array<int, mixed>  $riga
     * @param  array<string, int>  $mappa
     */
    private function importaVoci(ExpenseTaxonomySubcategory $sotto, array $riga, array $mappa): void
    {
        $nomi = $this->lista($this->valore($riga, $mappa, 'beni o servizi tipo'));

        if ($nomi === []) {
            return;
        }

        /*
         * I sinonimi stanno in una colonna sola, per tutta la riga.
         *
         * Non si può sapere quale sinonimo appartiene a quale bene, quindi si
         * attribuiscono a tutti: in classificazione una parola chiave in più
         * su una voce vicina costa un suggerimento da scartare, mentre
         * perderla costa una riga che finisce nella coda da abbinare.
         */
        $sinonimi = $this->lista($this->valore($riga, $mappa, 'sinonimi e parole chiave'));

        foreach ($nomi as $indice => $nome) {
            $this->taxonomy->upsertItem($sotto, [
                'name' => $nome,
                'keywords' => $sinonimi,
                'sort_order' => $indice,
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function importaAmmissibilita(Worksheet $foglio, bool $dryRun): array
    {
        $righe = $foglio->toArray(null, true, false, false);
        $mappa = $this->mappaColonne(array_shift($righe) ?? []);

        $creati = 0;
        $aggiornati = 0;
        $scartati = 0;
        $problemi = [];
        $numeroRiga = 1;

        foreach ($righe as $riga) {
            $numeroRiga++;

            $bando = trim((string) $this->valore($riga, $mappa, 'bando'));
            $capitolo = trim((string) $this->valore($riga, $mappa, 'capitolo di spesa del bando'));
            $codiceCategoria = trim((string) $this->valore($riga, $mappa, 'categoria (codice)'));
            $ammissibile = $this->valore($riga, $mappa, 'ammissibile');

            if ($bando === '' && $capitolo === '') {
                continue;
            }

            /*
             * Una riga senza risposta si SCARTA, non si assume ammissibile.
             *
             * È la riga che qualcuno non ha compilato: trattarla come un «sì»
             * farebbe entrare nel sistema un'ammissibilità che nessuno ha
             * dichiarato, e con la faccia di un dato verificato.
             */
            if (trim((string) $ammissibile) === '') {
                $scartati++;
                $problemi[] = sprintf(
                    'riga %d: «Ammissibile» non compilata per «%s» → la riga non entra. '
                    .'Vuoto non vuol dire ammissibile.',
                    $numeroRiga,
                    $capitolo !== '' ? $capitolo : $bando
                );

                continue;
            }

            $programma = GrantProgram::query()->where('name', $bando)->first();

            if ($programma === null) {
                $scartati++;
                $problemi[] = sprintf('riga %d: bando «%s» non trovato in catalogo.', $numeroRiga, $bando);

                continue;
            }

            $capitoloModello = GrantExpenseCategory::query()
                ->where('grant_program_id', $programma->id)
                ->where(fn ($q) => $q->where('name', $capitolo)->orWhere('code', $capitolo))
                ->first();

            if ($capitoloModello === null) {
                $scartati++;
                $problemi[] = sprintf(
                    'riga %d: capitolo «%s» non trovato sul bando «%s».',
                    $numeroRiga,
                    $capitolo,
                    $bando
                );

                continue;
            }

            $categoria = ExpenseTaxonomyCategory::query()
                ->where('code', $this->taxonomy->normalizeCode($codiceCategoria))
                ->first();

            if ($categoria === null) {
                $scartati++;
                $problemi[] = sprintf(
                    'riga %d: categoria «%s» non presente nella tassonomia: importa prima il foglio Tassonomia.',
                    $numeroRiga,
                    $codiceCategoria
                );

                continue;
            }

            $codiceSotto = trim((string) $this->valore($riga, $mappa, 'sottocategoria (codice)'));
            $sotto = null;

            if ($codiceSotto !== '') {
                $sotto = ExpenseTaxonomySubcategory::query()
                    ->where('code', $this->taxonomy->normalizeCode($codiceSotto))
                    ->first();

                if ($sotto === null) {
                    $scartati++;
                    $problemi[] = sprintf(
                        'riga %d: sottocategoria «%s» non presente nella tassonomia.',
                        $numeroRiga,
                        $codiceSotto
                    );

                    continue;
                }
            }

            $esisteva = GrantExpenseCategoryMapping::query()
                ->where('grant_expense_category_id', $capitoloModello->id)
                ->where('expense_taxonomy_category_id', $categoria->id)
                ->where('expense_taxonomy_subcategory_id', $sotto?->id)
                ->exists();

            if ($dryRun) {
                $esisteva ? $aggiornati++ : $creati++;

                continue;
            }

            try {
                $this->taxonomy->setEligibility($capitoloModello, $categoria, $sotto, [
                    'is_eligible' => $this->booleano($ammissibile, true),
                    'eligibility_note' => $this->valore($riga, $mappa, 'nota'),
                    'source_reference' => $this->valore($riga, $mappa, 'fonte (articolo dell\'avviso)'),
                ]);

                $esisteva ? $aggiornati++ : $creati++;
            } catch (RuntimeException $errore) {
                $scartati++;
                $problemi[] = sprintf('riga %d: %s', $numeroRiga, $errore->getMessage());
            }
        }

        return [
            'created' => $creati,
            'updated' => $aggiornati,
            'skipped' => $scartati,
            'problems' => $problemi,
        ];
    }

    // ------------------------------------------------------------------
    // Lettura tollerante
    // ------------------------------------------------------------------

    /**
     * Intestazione → indice di colonna, normalizzata.
     *
     * Si legge per nome e non per posizione: chi compila sposta le colonne e
     * ne aggiunge delle sue, e leggere «la terza colonna» produce dati
     * sbagliati che sembrano giusti.
     *
     * @param  array<int, mixed>  $intestazioni
     * @return array<string, int>
     */
    private function mappaColonne(array $intestazioni): array
    {
        $mappa = [];

        foreach ($intestazioni as $indice => $testo) {
            $chiave = $this->normalizzaIntestazione((string) $testo);

            if ($chiave !== '' && ! isset($mappa[$chiave])) {
                $mappa[$chiave] = (int) $indice;
            }
        }

        return $mappa;
    }

    private function normalizzaIntestazione(string $testo): string
    {
        $testo = mb_strtolower(trim($testo));
        $testo = str_replace(['à', 'è', 'é', 'ì', 'ò', 'ù'], ['a', 'e', 'e', 'i', 'o', 'u'], $testo);

        return (string) preg_replace('/\s+/', ' ', $testo);
    }

    /**
     * @param  array<int, mixed>  $riga
     * @param  array<string, int>  $mappa
     */
    private function valore(array $riga, array $mappa, string $intestazione): mixed
    {
        $chiave = $this->normalizzaIntestazione($intestazione);
        $indice = $mappa[$chiave] ?? null;

        if ($indice === null) {
            return null;
        }

        return $riga[$indice] ?? null;
    }

    /**
     * @return array<int, string>
     */
    private function lista(mixed $valore): array
    {
        if (! is_string($valore) || trim($valore) === '') {
            return [];
        }

        $pezzi = preg_split('/[;\n]+/', $valore) ?: [];
        $lista = [];

        foreach ($pezzi as $pezzo) {
            $pezzo = trim($pezzo);

            if ($pezzo !== '') {
                $lista[$pezzo] = $pezzo;
            }
        }

        return array_values($lista);
    }

    /**
     * «sì», «si», «x», «1», «true» sono tutti sì.
     *
     * Chi compila un foglio scrive quello che gli viene: pretendere una sola
     * forma significa scartare righe compilate bene.
     */
    private function booleano(mixed $valore, bool $predefinito): bool
    {
        if ($valore === null || trim((string) $valore) === '') {
            return $predefinito;
        }

        $testo = mb_strtolower(trim((string) $valore));

        if (in_array($testo, ['si', 'sì', 'x', '1', 'true', 'vero', 'y', 'yes'], true)) {
            return true;
        }

        if (in_array($testo, ['no', '0', 'false', 'falso', 'n'], true)) {
            return false;
        }

        return $predefinito;
    }
}
