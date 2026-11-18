<?php

namespace App\Services\Grants;

use App\Models\GrantApplication;
use App\Models\GrantExpenseCategory;
use App\Models\InvestmentPlanVersion;
use App\Models\User;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use Throwable;

/**
 * Il piano investimenti da un foglio Excel.
 *
 * I piani nascono quasi sempre in Excel: il cliente lo manda, il consulente lo
 * rimaneggia, e poi qualcuno lo ricopia a mano nella piattaforma. Ricopiare
 * trenta righe di importi è il punto del processo dove entrano gli errori che
 * nessuno rilegge.
 *
 * Tre regole, e sono tutte della stessa famiglia
 * ----------------------------------------------
 * **Il capitolo non si indovina.** Una riga il cui capitolo non corrisponde a
 * nessuno di quelli del bando NON viene importata, e compare nell'elenco di
 * ciò che è stato lasciato fuori. Assegnarla al capitolo «più simile»
 * metterebbe una spesa nel posto sbagliato, e una spesa nel capitolo sbagliato
 * non si scopre fino alla rendicontazione.
 *
 * **Un importo che non è un numero non diventa zero.** La riga si scarta e si
 * dichiara: uno zero silenzioso toglie soldi dal piano senza che nessuno veda
 * sparire niente.
 *
 * **L'import crea una BOZZA.** Diventa il piano vigente solo quando una
 * persona la conferma: un foglio sbagliato non deve poter sostituire il piano
 * su cui si sta lavorando.
 */
class InvestmentPlanImporter
{
    /**
     * Le intestazioni riconosciute, per colonna.
     *
     * Più varianti per campo perché i fogli arrivano da persone diverse:
     * pretendere un'intestazione esatta significherebbe far fallire l'import
     * sul 90% dei file veri.
     *
     * @var array<string, array<int, string>>
     */
    private const HEADERS = [
        'category' => ['capitolo', 'categoria', 'capitolo di spesa', 'voce di spesa', 'codice capitolo'],
        'description' => ['descrizione', 'voce', 'bene', 'oggetto', 'descrizione della spesa'],
        'amount' => ['importo', 'importo previsto', 'spesa', 'imponibile', 'costo', 'importo (euro)'],
        'supplier' => ['fornitore', 'ragione sociale fornitore'],
        'quote' => ['preventivo', 'rif. preventivo', 'riferimento preventivo', 'numero preventivo'],
        'date' => ['data prevista', 'data fattura prevista', 'data'],
        'notes' => ['note', 'annotazioni'],
    ];

    public function __construct(private readonly InvestmentPlanService $plans) {}

    /**
     * Legge il foglio senza scrivere niente.
     *
     * Serve a mostrare cosa succederebbe **prima** di toccare il piano: un
     * import che si scopre sbagliato dopo averlo eseguito costa la ricostruzione
     * della versione precedente.
     *
     * @return array<string, mixed>
     */
    public function preview(GrantApplication $application, string $path): array
    {
        $categorie = $this->categories($application);

        if ($categorie === []) {
            throw new RuntimeException(
                'Il bando non ha capitoli di spesa configurati: senza, non si può '
                .'collocare nessuna riga del foglio.'
            );
        }

        $righe = $this->readRows($path);

        if ($righe === []) {
            throw new RuntimeException(
                'Nel foglio non è stata trovata nessuna riga con intestazioni riconoscibili. '
                .'Servono almeno le colonne «Capitolo», «Descrizione» e «Importo».'
            );
        }

        $importabili = [];
        $scartate = [];
        $totale = 0.0;

        foreach ($righe as $riga) {
            $esito = $this->resolveRow($riga, $categorie);

            if ($esito['item'] === null) {
                $scartate[] = [
                    'row' => $riga['row'],
                    'raw' => $riga['raw'],
                    'reason' => $esito['reason'],
                ];

                continue;
            }

            $importabili[] = $esito['item'];
            $totale += (float) $esito['item']['planned_amount'];
        }

        return [
            'items' => $importabili,
            'skipped' => $scartate,
            'total' => round($totale, 2),
            'categories' => array_map(
                fn (GrantExpenseCategory $category): array => [
                    'id' => $category->id,
                    'code' => $category->code,
                    'name' => $category->name,
                ],
                array_values($categorie['by_id'])
            ),
        ];
    }

    /**
     * Importa, creando una **bozza**.
     *
     * @return array<string, mixed>
     */
    public function import(GrantApplication $application, string $path, User $actor): array
    {
        $anteprima = $this->preview($application, $path);

        if ($anteprima['items'] === []) {
            throw new RuntimeException(
                'Nessuna riga importabile: '.$this->skippedSummary($anteprima['skipped'])
            );
        }

        $version = $this->plans->createVersion(
            application: $application,
            kind: InvestmentPlanVersion::KIND_SUBMITTED,
            items: $anteprima['items'],
            actor: $actor,
            reason: sprintf('Importato da foglio Excel (%d righe).', count($anteprima['items'])),
            source: InvestmentPlanVersion::SOURCE_EXCEL,

            /*
             * Sempre bozza.
             *
             * Un foglio sbagliato non deve poter sostituire il piano su cui si
             * sta lavorando: chi importa guarda e conferma.
             */
            isDraft: true,
        );

        return [
            'version' => $version,
            'imported' => count($anteprima['items']),
            'skipped' => $anteprima['skipped'],
            'total' => $anteprima['total'],
        ];
    }

    /**
     * Il modello da far compilare: intestazioni giuste e capitoli del bando.
     *
     * Esiste perché l'alternativa è spiegare le colonne per telefono ogni
     * volta, e un foglio con le colonne sbagliate fa fallire l'import senza
     * che chi l'ha scritto capisca cosa manca.
     */
    public function template(GrantApplication $application): Spreadsheet
    {
        $spreadsheet = new Spreadsheet;

        $foglio = $spreadsheet->getActiveSheet();
        $foglio->setTitle('Piano investimenti');

        $intestazioni = ['Capitolo', 'Descrizione', 'Importo', 'Fornitore', 'Preventivo', 'Data prevista', 'Note'];
        $foglio->fromArray($intestazioni, null, 'A1');

        $foglio->getStyle('A1:G1')->getFont()->setBold(true);
        $foglio->getStyle('A1:G1')->getFill()
            ->setFillType(Fill::FILL_SOLID)
            ->getStartColor()->setRGB('E5E7EB');

        foreach (range('A', 'G') as $colonna) {
            $foglio->getColumnDimension($colonna)->setAutoSize(true);
        }

        $foglio->getStyle('C')->getNumberFormat()->setFormatCode('#,##0.00');

        // Seconda scheda: i capitoli ammessi, con il codice da ricopiare.
        $capitoli = $spreadsheet->createSheet();
        $capitoli->setTitle('Capitoli ammessi');
        $capitoli->fromArray(['Codice', 'Capitolo'], null, 'A1');
        $capitoli->getStyle('A1:B1')->getFont()->setBold(true);

        $riga = 2;

        foreach ($this->categories($application)['by_id'] as $category) {
            $capitoli->setCellValue('A'.$riga, $category->code);
            $capitoli->setCellValue('B'.$riga, $category->name);
            $riga++;
        }

        $capitoli->getColumnDimension('A')->setAutoSize(true);
        $capitoli->getColumnDimension('B')->setAutoSize(true);
        $capitoli->getStyle('A1:B'.max(2, $riga - 1))
            ->getAlignment()->setVertical(Alignment::VERTICAL_TOP);

        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }

    public function writeTemplate(GrantApplication $application, string $path): void
    {
        (new Xlsx($this->template($application)))->save($path);
    }

    // ------------------------------------------------------------------
    // Lettura
    // ------------------------------------------------------------------

    /**
     * Le righe del foglio, con l'indice di riga per poterle nominare.
     *
     * @return array<int, array{row: int, raw: array<string, string>}>
     */
    private function readRows(string $path): array
    {
        try {
            $spreadsheet = IOFactory::load($path);
        } catch (Throwable $exception) {
            throw new RuntimeException(
                'Il file non si legge come foglio di calcolo: '.$exception->getMessage()
            );
        }

        $foglio = $spreadsheet->getActiveSheet();
        $righe = $foglio->toArray(null, true, false, false);

        if ($righe === []) {
            return [];
        }

        $mappa = null;
        $risultato = [];

        foreach ($righe as $indice => $riga) {
            if ($mappa === null) {
                $mappa = $this->headerMap($riga);

                continue;
            }

            $valori = [];

            foreach ($mappa as $campo => $colonna) {
                $valori[$campo] = trim((string) ($riga[$colonna] ?? ''));
            }

            // Riga completamente vuota: le code dei fogli ne hanno sempre.
            if (implode('', $valori) === '') {
                continue;
            }

            $risultato[] = ['row' => $indice + 1, 'raw' => $valori];
        }

        return $mappa === null ? [] : $risultato;
    }

    /**
     * Trova le colonne dalle intestazioni.
     *
     * @param  array<int, mixed>  $riga
     * @return array<string, int>|null
     */
    private function headerMap(array $riga): ?array
    {
        $mappa = [];

        foreach ($riga as $colonna => $valore) {
            $testo = $this->normalize((string) $valore);

            if ($testo === '') {
                continue;
            }

            foreach (self::HEADERS as $campo => $varianti) {
                if (isset($mappa[$campo])) {
                    continue;
                }

                foreach ($varianti as $variante) {
                    if ($testo === $this->normalize($variante)) {
                        $mappa[$campo] = (int) $colonna;

                        break 2;
                    }
                }
            }
        }

        // Senza le tre colonne essenziali non è la riga di intestazione.
        $essenziali = ['category', 'description', 'amount'];

        foreach ($essenziali as $campo) {
            if (! isset($mappa[$campo])) {
                return null;
            }
        }

        return $mappa;
    }

    /**
     * Una riga del foglio diventa una voce di piano, o viene scartata.
     *
     * @param  array{row: int, raw: array<string, string>}  $riga
     * @param  array{by_id: array<int, GrantExpenseCategory>, index: array<string, int>}  $categorie
     * @return array{item: array<string, mixed>|null, reason: string}
     */
    private function resolveRow(array $riga, array $categorie): array
    {
        $raw = $riga['raw'];

        $descrizione = trim($raw['description'] ?? '');

        if ($descrizione === '') {
            return ['item' => null, 'reason' => 'descrizione vuota'];
        }

        $categoryId = $categorie['index'][$this->normalize($raw['category'] ?? '')] ?? null;

        if ($categoryId === null) {
            return [
                'item' => null,
                'reason' => sprintf(
                    'capitolo «%s» non previsto dal bando',
                    $raw['category'] ?? ''
                ),
            ];
        }

        $importo = $this->toAmount($raw['amount'] ?? '');

        if ($importo === null) {
            return [
                'item' => null,
                'reason' => sprintf('importo «%s» non è un numero', $raw['amount'] ?? ''),
            ];
        }

        if ($importo <= 0) {
            return ['item' => null, 'reason' => 'importo a zero'];
        }

        return [
            'item' => [
                'grant_expense_category_id' => $categoryId,
                'description' => $descrizione,
                'planned_amount' => $importo,
                'quote_reference' => $this->nullIfEmpty($raw['quote'] ?? ''),
                'expected_invoice_date' => $this->toDate($raw['date'] ?? ''),

                /*
                 * Il fornitore resta un testo nelle note.
                 *
                 * Crearne uno in anagrafica da una stringa di un foglio
                 * produrrebbe duplicati con nomi scritti in quattro modi, e
                 * l'anagrafica fornitori serve proprio a non averli. Si
                 * collega a mano dopo, sulla voce.
                 */
                'notes' => $this->composeNotes($raw),
            ],
            'reason' => '',
        ];
    }

    /**
     * @param  array<string, string>  $raw
     */
    private function composeNotes(array $raw): ?string
    {
        $parti = [];

        if (filled($raw['supplier'] ?? '')) {
            $parti[] = 'Fornitore indicato nel foglio: '.$raw['supplier'];
        }

        if (filled($raw['notes'] ?? '')) {
            $parti[] = $raw['notes'];
        }

        return $parti === [] ? null : implode(' — ', $parti);
    }

    /**
     * I capitoli del bando, indicizzati per codice e per nome.
     *
     * @return array{by_id: array<int, GrantExpenseCategory>, index: array<string, int>}
     */
    private function categories(GrantApplication $application): array
    {
        $categorie = $application->program?->expenseCategories()->where('is_active', true)->get();

        if ($categorie === null || $categorie->isEmpty()) {
            return ['by_id' => [], 'index' => []];
        }

        $byId = [];
        $index = [];

        foreach ($categorie as $category) {
            $byId[$category->id] = $category;

            // Si riconosce sia dal codice sia dal nome: nei fogli veri compare
            // l'uno o l'altro, e a volte «PROD - Attivi produttivi».
            $index[$this->normalize((string) $category->code)] = (int) $category->id;
            $index[$this->normalize((string) $category->name)] = (int) $category->id;
            $index[$this->normalize($category->code.' - '.$category->name)] = (int) $category->id;
        }

        return ['by_id' => $byId, 'index' => $index];
    }

    /**
     * @param  array<int, array<string, mixed>>  $scartate
     */
    private function skippedSummary(array $scartate): string
    {
        if ($scartate === []) {
            return 'il foglio non contiene righe.';
        }

        $prime = array_slice($scartate, 0, 3);

        $testo = implode('; ', array_map(
            fn (array $riga): string => sprintf('riga %d (%s)', $riga['row'], $riga['reason']),
            $prime
        ));

        return count($scartate) > 3
            ? $testo.sprintf(' e altre %d.', count($scartate) - 3)
            : $testo.'.';
    }

    /**
     * «1.234,56», «1234.56», «€ 1.234,56» → 1234.56
     *
     * Il separatore decimale si decide da quale fra virgola e punto compare
     * **per ultimo**: è l'unico criterio che funziona sia sui fogli italiani
     * sia su quelli esportati da gestionali che scrivono all'inglese.
     */
    private function toAmount(string $value): ?float
    {
        $pulito = preg_replace('/[^0-9,.\-]/', '', $value) ?? '';

        if ($pulito === '' || $pulito === '-') {
            return null;
        }

        $ultimaVirgola = strrpos($pulito, ',');
        $ultimoPunto = strrpos($pulito, '.');

        if ($ultimaVirgola !== false && ($ultimoPunto === false || $ultimaVirgola > $ultimoPunto)) {
            $pulito = str_replace('.', '', $pulito);
            $pulito = str_replace(',', '.', $pulito);
        } elseif ($this->looksLikeThousands($pulito)) {
            /*
             * «1.500» su un foglio italiano vuol dire millecinquecento.
             *
             * Per la regola dell'ultimo separatore sarebbe uno virgola cinque:
             * un piano investimenti che diventa mille volte più piccolo. La
             * forma «un solo punto seguito da esattamente tre cifre» è
             * l'unica che si può distinguere con certezza, ed è quella che
             * compare nei fogli veri.
             *
             * Il rischio opposto esiste — chi scrive davvero 1.500 intendendo
             * uno e mezzo — ma un importo di un euro e cinquanta in un piano
             * di spesa non esiste, mentre millecinquecento è la norma. E
             * l'import crea comunque una bozza, col totale sotto gli occhi di
             * chi la conferma.
             */
            $pulito = str_replace('.', '', $pulito);
        } else {
            $pulito = str_replace(',', '', $pulito);
        }

        return is_numeric($pulito) ? round((float) $pulito, 2) : null;
    }

    /**
     * «1.500» o «12.000»: un solo punto, esattamente tre cifre dopo.
     */
    private function looksLikeThousands(string $value): bool
    {
        return preg_match('/^-?\d{1,3}\.\d{3}$/', $value) === 1;
    }

    private function toDate(string $value): ?string
    {
        $value = trim($value);

        if ($value === '') {
            return null;
        }

        // Excel tiene le date come numero seriale: un «45678» va convertito,
        // non salvato com'è.
        if (is_numeric($value)) {
            try {
                return ExcelDate::excelToDateTimeObject((float) $value)->format('Y-m-d');
            } catch (Throwable) {
                return null;
            }
        }

        foreach (['d/m/Y', 'd-m-Y', 'Y-m-d', 'd.m.Y'] as $formato) {
            $data = \DateTimeImmutable::createFromFormat($formato, $value);

            if ($data !== false) {
                return $data->format('Y-m-d');
            }
        }

        return null;
    }

    private function nullIfEmpty(string $value): ?string
    {
        $value = trim($value);

        return $value === '' ? null : $value;
    }

    private function normalize(string $value): string
    {
        $value = mb_strtolower(trim($value));
        $value = str_replace(['’', '\''], '', $value);
        $value = preg_replace('/\s+/', ' ', $value) ?? $value;

        return trim($value);
    }
}
