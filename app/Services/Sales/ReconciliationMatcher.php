<?php

namespace App\Services\Sales;

use App\Models\BankStatementLine;
use App\Models\BillableItem;
use App\Services\Mandates\CollectionService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

/**
 * Abbina una riga dell'estratto conto a una voce da incassare.
 *
 * Qui non c'è AI, e non è un'omissione
 * ------------------------------------
 * Il modello **trascrive** le righe del PDF; l'abbinamento lo fa questo
 * codice. Tre ragioni, in ordine:
 *
 * 1. **è riproducibile.** Lo stesso estratto conto dà sempre lo stesso
 *    suggerimento, e quando è sbagliato si capisce perché guardando il
 *    punteggio invece di riprovare;
 * 2. **non può inventare.** Un modello a cui si chiede «a quale fattura
 *    corrisponde questo bonifico» risponde sempre qualcosa, anche quando la
 *    risposta non c'è, e la risposta sembra buona;
 * 3. **si prova senza il modello.** Le regole di somiglianza si verificano
 *    con dei test, e questo è il punto in cui un errore costa più caro:
 *    un incasso attribuito alla fattura di un altro cliente si scopre quando
 *    quel cliente riceve un sollecito in meno.
 *
 * Gli importi sono con IVA
 * ------------------------
 * In banca arriva il lordo; le voci della piattaforma sono il compenso, cioè
 * il netto. Il lordo si ricostruisce con l'aliquota configurata
 * (`fianca.invoicing.vat_rate`), che è un dato dichiarato e **da validare**:
 * sbagliata, nessun bonifico combacia e la pagina sembra rotta.
 *
 * Si confrontano due importi per ogni voce: il lordo **intero** e il lordo del
 * **residuo**. Il secondo serve agli acconti e ai saldi, che sono la norma:
 * un saldo da 610 su una voce da 1.000 + IVA non somiglia a niente se si
 * guarda solo il totale.
 *
 * Quando due voci combaciano allo stesso modo
 * -------------------------------------------
 * Non si scegle: si dicono entrambe, e il punteggio scende. Scegliere la prima
 * darebbe un suggerimento sicuro su una base che non lo è.
 */
class ReconciliationMatcher
{
    /** Quanti candidati si riportano oltre al primo. */
    private const MAX_CANDIDATES = 4;

    /**
     * Forme societarie: non aiutano a distinguere due aziende, e la banca le
     * scrive in dieci modi diversi.
     *
     * @var array<int, string>
     */
    private const LEGAL_FORMS = [
        'SOCIETA A RESPONSABILITA LIMITATA SEMPLIFICATA',
        'SOCIETA A RESPONSABILITA LIMITATA',
        'SOCIETA COOPERATIVA',
        'SRLS', 'S R L S', 'SRL', 'S R L',
        'SPA', 'S P A',
        'SAS', 'S A S',
        'SNC', 'S N C',
        'SS', 'SC', 'SCARL', 'SCRL',
        'DI', 'E C', 'ECC',
    ];

    public function __construct(private readonly CollectionService $collections) {}

    /**
     * Il suggerimento per una riga, o null se non c'è niente di sensato.
     *
     * @return array{
     *     item_id: int,
     *     confidence: float,
     *     reason: string,
     *     others: array<int, array<string, mixed>>
     * }|null
     */
    public function suggestFor(BankStatementLine $line): ?array
    {
        if (! $line->isIncoming() || $line->amount <= 0) {
            // Le uscite si leggono e non si abbinano.
            return null;
        }

        $candidati = [];

        foreach ($this->openItems() as $voce) {
            $punteggio = $this->score($line, $voce);

            if ($punteggio === null) {
                continue;
            }

            $candidati[] = $punteggio;
        }

        if ($candidati === []) {
            return null;
        }

        usort($candidati, fn (array $a, array $b): int => $b['confidence'] <=> $a['confidence']);

        $primo = $candidati[0];
        $altri = array_slice($candidati, 1, self::MAX_CANDIDATES);

        /*
         * Pari merito: il punteggio scende.
         *
         * Due voci che combaciano allo stesso modo non sono un suggerimento
         * forte con un'alternativa: sono un'ambiguità, e presentarla come
         * certa porterebbe a confermare a caso.
         */
        $pariMerito = array_values(array_filter(
            $altri,
            fn (array $c): bool => abs($c['confidence'] - $primo['confidence']) < 5.0
        ));

        $confidenza = $pariMerito === []
            ? $primo['confidence']
            : min($primo['confidence'], 55.0);

        $motivo = $primo['reason'];

        if ($pariMerito !== []) {
            $motivo .= sprintf(
                ' Attenzione: altre %d voci combaciano allo stesso modo, quindi la scelta '
                .'non è determinata dai dati.',
                count($pariMerito)
            );
        }

        return [
            'item_id' => $primo['item_id'],
            'confidence' => round($confidenza, 2),
            'reason' => $motivo,
            'others' => array_map(
                fn (array $c): array => [
                    'item_id' => $c['item_id'],
                    'client_name' => $c['client_name'],
                    'description' => $c['description'],
                    'gross' => $c['gross'],
                    'confidence' => round($c['confidence'], 2),
                ],
                $altri
            ),
        ];
    }

    /**
     * Le voci su cui si può incassare qualcosa.
     *
     * @return Collection<int, BillableItem>
     */
    private function openItems()
    {
        return BillableItem::query()
            ->whereIn('status', [BillableItem::STATUS_PENDING, BillableItem::STATUS_INVOICED])
            ->with('client:id,company_name')
            ->get();
    }

    /**
     * Il punteggio di una voce rispetto a una riga, o null se non c'entra.
     *
     * @return array<string, mixed>|null
     */
    private function score(BankStatementLine $line, BillableItem $item): ?array
    {
        $tolleranza = (float) config('fianca.invoicing.match_tolerance', 0.02);

        $lordoIntero = $this->gross((float) $item->amount);
        $residuo = $this->collections->outstandingFor($item);
        $lordoResiduo = $this->gross($residuo);

        $importoCombacia = null;

        if (abs($line->amount - $lordoIntero) <= $tolleranza) {
            $importoCombacia = 'intero';
        } elseif ($residuo > 0.009 && abs($line->amount - $lordoResiduo) <= $tolleranza) {
            $importoCombacia = 'residuo';
        }

        if ($importoCombacia === null) {
            /*
             * Senza l'importo non si abbina, nemmeno con il nome giusto.
             *
             * Un bonifico dello stesso cliente per un importo diverso è
             * un'altra cosa — un acconto non previsto, un rimborso, una
             * fattura che non è nostra — e attribuirlo alla voce aperta
             * falserebbe l'incassato senza che nessuno se ne accorga.
             */
            return null;
        }

        $somiglianza = $this->nameSimilarity(
            $line->description,
            (string) ($item->client->company_name ?? '')
        );

        $finestra = $this->withinWindow($line, $item);

        // L'importo da solo vale poco: due clienti con lo stesso compenso
        // sono la norma, non l'eccezione.
        $confidenza = 35.0
            + ($somiglianza * 55.0)
            + ($finestra ? 10.0 : 0.0);

        $motivi = [];

        $motivi[] = $importoCombacia === 'intero'
            ? sprintf('importo uguale al lordo della voce (%s)', $this->euro($lordoIntero))
            : sprintf('importo uguale al residuo da incassare (%s)', $this->euro($lordoResiduo));

        $motivi[] = match (true) {
            $somiglianza >= 0.85 => sprintf(
                'la descrizione contiene «%s»',
                $item->client->company_name ?? ''
            ),
            $somiglianza >= 0.5 => sprintf(
                'la descrizione somiglia a «%s»',
                $item->client->company_name ?? ''
            ),
            default => 'la descrizione NON somiglia alla ragione sociale',
        };

        if (! $finestra) {
            $motivi[] = 'la data è fuori dal periodo atteso';
        }

        return [
            'item_id' => (int) $item->id,
            'client_name' => $item->client->company_name ?? '—',
            'description' => (string) $item->description,
            'gross' => round($importoCombacia === 'intero' ? $lordoIntero : $lordoResiduo, 2),
            'confidence' => min(100.0, $confidenza),
            'reason' => ucfirst(implode('; ', $motivi)).'.',
        ];
    }

    /**
     * Il lordo di un compenso.
     *
     * L'aliquota è configurata e **da validare**: sbagliata, nessun bonifico
     * combacia e la pagina sembra rotta invece di sembrare mal configurata.
     */
    public function gross(float $net): float
    {
        $aliquota = (float) config('fianca.invoicing.vat_rate', 22);

        return round($net * (1 + $aliquota / 100), 2);
    }

    /**
     * Quanto la descrizione della banca somiglia alla ragione sociale.
     *
     * Da 0 a 1. Due passaggi, e il primo conta più del secondo:
     *
     * 1. **contenimento**: la banca scrive «BONIFICO DA ALFA SRL PER FATTURA
     *    12/2026», e il nome sta dentro la frase. Cercare il nome normalizzato
     *    nella descrizione normalizzata risolve la maggior parte dei casi;
     * 2. **somiglianza parola per parola**, per le abbreviazioni e i nomi
     *    tagliati dal tracciato della banca.
     *
     * Le forme societarie si buttano: non distinguono due aziende, e la banca
     * le scrive in dieci modi diversi.
     */
    public function nameSimilarity(string $description, string $companyName): float
    {
        $azienda = $this->normalize($companyName);
        $riga = $this->normalize($description);

        if ($azienda === '' || $riga === '') {
            return 0.0;
        }

        if (str_contains($riga, $azienda)) {
            return 1.0;
        }

        $paroleAzienda = array_values(array_filter(
            explode(' ', $azienda),
            fn (string $p): bool => mb_strlen($p) >= 3
        ));

        if ($paroleAzienda === []) {
            return 0.0;
        }

        $trovate = 0;

        foreach ($paroleAzienda as $parola) {
            if (str_contains($riga, $parola)) {
                $trovate++;
            }
        }

        return round($trovate / count($paroleAzienda), 3);
    }

    /**
     * Normalizza un nome: maiuscolo, senza punteggiatura, senza forme
     * societarie, senza spazi doppi.
     */
    private function normalize(string $testo): string
    {
        $pulito = mb_strtoupper(trim($testo));

        // Accenti e punteggiatura: la banca non li scrive come l'anagrafica.
        $pulito = str_replace(
            ['À', 'È', 'É', 'Ì', 'Ò', 'Ù'],
            ['A', 'E', 'E', 'I', 'O', 'U'],
            $pulito
        );

        $pulito = (string) preg_replace('/[^A-Z0-9 ]+/u', ' ', $pulito);
        $pulito = (string) preg_replace('/\s+/', ' ', $pulito);
        $pulito = trim($pulito);

        foreach (self::LEGAL_FORMS as $forma) {
            $pulito = (string) preg_replace('/(^| )'.preg_quote($forma, '/').'( |$)/', ' ', $pulito);
        }

        return trim((string) preg_replace('/\s+/', ' ', $pulito));
    }

    /**
     * La data del movimento è nel periodo in cui quella voce poteva essere
     * pagata?
     *
     * Non è un requisito, è un indizio: si paga anche in ritardo di mesi, e
     * scartare per la data farebbe perdere gli incassi che più interessano,
     * cioè quelli vecchi. Però un bonifico arrivato **prima** che la voce
     * esistesse non può essere suo, e quello conta.
     */
    private function withinWindow(BankStatementLine $line, BillableItem $item): bool
    {
        if ($line->value_date === null) {
            return false;
        }

        $nascita = $item->created_at;

        if ($nascita !== null && $line->value_date->lt($nascita->copy()->subDays(7))) {
            return false;
        }

        $giorni = (int) config('fianca.invoicing.match_window_days', 180);

        $scadenza = $item->due_at ?? $nascita;

        if ($scadenza === null) {
            return true;
        }

        return $line->value_date->between(
            $scadenza->copy()->subDays($giorni),
            $scadenza->copy()->addDays($giorni)
        );
    }

    private function euro(float $valore): string
    {
        return number_format($valore, 2, ',', '.').' €';
    }

    /**
     * Oggi, come riferimento per i test.
     */
    public function today(): Carbon
    {
        return Carbon::today();
    }
}
