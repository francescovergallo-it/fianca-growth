<?php

namespace App\Services\Sales;

use App\Models\BankStatement;
use App\Models\BankStatementLine;
use App\Models\BillableItem;
use App\Models\User;
use App\Services\Mandates\CollectionService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * L'estratto conto: dalla riga letta all'incasso registrato.
 *
 * Tre passaggi, e restano tre
 * ---------------------------
 * 1. **trascrizione** — l'AI legge il PDF e produce righe (data, descrizione,
 *    importo, segno). Nient'altro: non sa cosa sono le nostre fatture;
 * 2. **abbinamento** — `ReconciliationMatcher`, in PHP, propone una voce con
 *    un punteggio e una spiegazione;
 * 3. **conferma** — il supervisore. Finché non conferma, **non esiste nessun
 *    incasso**.
 *
 * L'incasso non si registra qui
 * -----------------------------
 * La conferma chiama `CollectionService`, che è l'unico posto in cui il denaro
 * entra in piattaforma. Scrivere una seconda strada — un `BillablePayment`
 * creato da qui — avrebbe prodotto due modi di incassare, con due controlli
 * diversi: il residuo non superabile, lo stato della voce, chi può farlo.
 * Quello che vale per un incasso inserito a mano vale per uno riconciliato.
 *
 * Il doppio incasso
 * -----------------
 * Due difese, perché è l'errore che costa: lo stesso file non si carica due
 * volte (indice unico sull'hash), e una riga già confermata non si conferma
 * di nuovo.
 */
class StatementReconciliationService
{
    public function __construct(
        private readonly ReconciliationMatcher $matcher,
        private readonly CollectionService $collections,
    ) {}

    /**
     * Scrive le righe lette e calcola i suggerimenti.
     *
     * @param  array<int, array<string, mixed>>  $righe
     */
    public function storeLines(BankStatement $statement, array $righe): int
    {
        $scritte = 0;

        DB::transaction(function () use ($statement, $righe, &$scritte): void {
            foreach ($righe as $riga) {
                $importo = $this->amount($riga['amount'] ?? null);

                if ($importo === null) {
                    // Una riga senza importo non è un movimento: è rumore
                    // della trascrizione, e scriverla riempirebbe la pagina
                    // di cose su cui non si può decidere niente.
                    continue;
                }

                $descrizione = trim((string) ($riga['description'] ?? ''));

                if ($descrizione === '') {
                    $descrizione = 'movimento senza descrizione';
                }

                $linea = BankStatementLine::query()->create([
                    'tenant_id' => $statement->tenant_id,
                    'bank_statement_id' => $statement->id,
                    'value_date' => $this->date($riga['date'] ?? null),
                    'description' => $descrizione,
                    'amount' => abs($importo),
                    'direction' => $importo >= 0
                        ? BankStatementLine::DIRECTION_IN
                        : BankStatementLine::DIRECTION_OUT,
                    'status' => BankStatementLine::STATUS_UNMATCHED,
                ]);

                $this->refreshSuggestion($linea);

                $scritte++;
            }

            $statement->update([
                'status' => BankStatement::STATUS_READ,
                'lines_count' => $scritte,
                'read_at' => Carbon::now(),
            ]);
        });

        return $scritte;
    }

    /**
     * Ricalcola il suggerimento di una riga.
     *
     * Si richiama quando cambia il quadro — una voce nuova, un incasso
     * registrato a mano — perché un suggerimento calcolato una volta sola
     * invecchia: la riga resterebbe «senza abbinamento» anche dopo che la
     * fattura a cui corrisponde è stata emessa.
     */
    public function refreshSuggestion(BankStatementLine $line): BankStatementLine
    {
        if ($line->isConfirmed() || $line->status === BankStatementLine::STATUS_IGNORED) {
            return $line;
        }

        $suggerimento = $this->matcher->suggestFor($line);

        $line->update($suggerimento === null
            ? [
                'status' => BankStatementLine::STATUS_UNMATCHED,
                'suggested_item_id' => null,
                'suggestion_confidence' => null,

                /*
                 * Si dice che non si è trovato niente, e non si lascia vuoto.
                 *
                 * «Nessun abbinamento» è un'informazione: è un bonifico che
                 * non sappiamo a chi attribuire, e va guardato. Una riga muta
                 * si confonde con una non ancora elaborata.
                 */
                'suggestion_reason' => 'Nessuna voce da incassare combacia con questo importo '
                    .'(IVA inclusa). Può essere un incasso già registrato, un pagamento che '
                    .'non riguarda i nostri compensi, o una voce non ancora emessa.',
                'other_candidates' => null,
            ]
            : [
                'status' => BankStatementLine::STATUS_SUGGESTED,
                'suggested_item_id' => $suggerimento['item_id'],
                'suggestion_confidence' => $suggerimento['confidence'],
                'suggestion_reason' => $suggerimento['reason'],
                'other_candidates' => $suggerimento['others'],
            ]);

        return $line->refresh();
    }

    /**
     * Il supervisore conferma: l'incasso si registra per davvero.
     *
     * `$item` permette di confermare su una voce **diversa** da quella
     * suggerita: è il caso in cui il suggerimento ha sbagliato, e correggerlo
     * deve costare meno che inserire l'incasso a mano da un'altra pagina —
     * altrimenti si inserisce a mano e la riga resta lì a sembrare da fare.
     */
    public function confirm(
        BankStatementLine $line,
        User $actor,
        ?BillableItem $item = null,
    ): BankStatementLine {
        if (! $this->collections->mayConfirm($actor)) {
            throw new RuntimeException(
                'Gli incassi li conferma chi vede l\'intero portafoglio: supervisore o '
                .'amministratore.'
            );
        }

        if ($line->isConfirmed()) {
            throw new RuntimeException(
                'Questa riga è già stata confermata: confermarla di nuovo registrerebbe '
                .'l\'incasso due volte.'
            );
        }

        if (! $line->isIncoming()) {
            throw new RuntimeException('Questa riga è un\'uscita: non c\'è niente da incassare.');
        }

        $voce = $item ?? $line->suggestedItem;

        if ($voce === null) {
            throw new RuntimeException(
                'Non c\'è una voce a cui attribuire questo incasso: scegline una.'
            );
        }

        return DB::transaction(function () use ($line, $voce, $actor): BankStatementLine {
            /*
             * L'importo che si registra è il NETTO.
             *
             * In banca è arrivato il lordo, ma le voci da fatturare sono il
             * compenso: registrando il lordo, la voce risulterebbe incassata
             * per più del suo valore e il residuo andrebbe negativo. Il
             * controllo del residuo in CollectionService lo rifiuterebbe, e il
             * messaggio parlerebbe di un errore di digitazione che non c'è.
             */
            $netto = $this->net((float) $line->amount);

            $pagamento = $this->collections->confirm($voce, [
                'amount' => $netto,
                'received_at' => $line->value_date?->toDateString() ?? Carbon::today()->toDateString(),
                'method' => 'bonifico',
                'reference' => mb_strimwidth($line->description, 0, 190, ''),
                'notes' => sprintf(
                    'Riconciliato dall\'estratto conto del %s (lordo %s).',
                    $line->statement?->periodLabel() ?? 'periodo non indicato',
                    number_format((float) $line->amount, 2, ',', '.').' €'
                ),
            ], $actor);

            $line->update([
                'status' => BankStatementLine::STATUS_CONFIRMED,
                'suggested_item_id' => $voce->id,
                'billable_payment_id' => $pagamento->id,
                'confirmed_by' => $actor->id,
                'confirmed_at' => Carbon::now(),
            ]);

            return $line->refresh();
        });
    }

    /**
     * Mette da parte una riga che non riguarda i compensi.
     *
     * Commissioni, giroconti, stipendi: senza un modo di metterle via la
     * pagina resta piena di cose da guardare, che è il modo più sicuro di non
     * guardarla più.
     */
    public function ignore(BankStatementLine $line, User $actor): BankStatementLine
    {
        if (! $this->collections->mayConfirm($actor)) {
            throw new RuntimeException('Serve il permesso del supervisore.');
        }

        if ($line->isConfirmed()) {
            throw new RuntimeException(
                'Questa riga ha già un incasso registrato: per annullarlo si elimina '
                .'l\'incasso dalla pagina della contabilità.'
            );
        }

        $line->update(['status' => BankStatementLine::STATUS_IGNORED]);

        return $line->refresh();
    }

    /**
     * Il netto di un importo lordo.
     */
    public function net(float $gross): float
    {
        $aliquota = (float) config('fianca.invoicing.vat_rate', 22);

        return round($gross / (1 + $aliquota / 100), 2);
    }

    /**
     * Il quadro di un estratto conto.
     *
     * @return array<string, mixed>
     */
    public function board(BankStatement $statement): array
    {
        $righe = $statement->lines()
            ->with(['suggestedItem.client:id,company_name', 'suggestedItem:id,client_id,description,amount,status'])
            ->orderByDesc('direction')
            ->orderBy('value_date')
            ->get();

        return [
            'statement' => [
                'id' => $statement->id,
                'filename' => $statement->original_filename,
                'period' => $statement->periodLabel(),
                'status' => $statement->status,
                'status_label' => $statement->statusLabel(),
                'error' => $statement->error,
                'lines_count' => $statement->lines_count,
            ],

            'lines' => $righe->map(fn (BankStatementLine $riga): array => [
                'id' => $riga->id,
                'value_date' => $riga->value_date?->toDateString(),
                'description' => $riga->description,
                'amount' => $riga->amount,
                'direction' => $riga->direction,
                'status' => $riga->status,
                'confidence' => $riga->suggestion_confidence,
                'confidence_label' => $riga->confidenceLabel(),
                'reason' => $riga->suggestion_reason,
                'suggested' => $riga->suggestedItem === null ? null : [
                    'id' => $riga->suggestedItem->id,
                    'client_name' => $riga->suggestedItem->client->company_name ?? '—',
                    'description' => $riga->suggestedItem->description,
                    'net' => $riga->suggestedItem->amount,
                    'gross' => $this->matcher->gross((float) $riga->suggestedItem->amount),
                ],
                'others' => $riga->other_candidates ?? [],
            ])->values()->all(),

            'summary' => [
                'to_decide' => $righe->whereIn('status', [
                    BankStatementLine::STATUS_UNMATCHED,
                    BankStatementLine::STATUS_SUGGESTED,
                ])->where('direction', BankStatementLine::DIRECTION_IN)->count(),
                'confirmed' => $righe->where('status', BankStatementLine::STATUS_CONFIRMED)->count(),
                'ignored' => $righe->where('status', BankStatementLine::STATUS_IGNORED)->count(),
            ],

            /*
             * Si dice con che aliquota si è ragionato.
             *
             * È il numero che decide se i bonifici combaciano: sbagliato, la
             * pagina non trova niente e sembra rotta. Scritto in chiaro, si
             * capisce dove guardare.
             */
            'vat_rate' => (float) config('fianca.invoicing.vat_rate', 22),
        ];
    }

    private function amount(mixed $valore): ?float
    {
        if ($valore === null || $valore === '') {
            return null;
        }

        if (is_numeric($valore)) {
            return round((float) $valore, 2);
        }

        $pulito = str_replace([' ', "\u{a0}", '€', 'EUR'], '', (string) $valore);
        $pulito = str_replace('.', '', $pulito);
        $pulito = str_replace(',', '.', $pulito);

        return is_numeric($pulito) ? round((float) $pulito, 2) : null;
    }

    private function date(mixed $valore): ?Carbon
    {
        if (blank($valore)) {
            return null;
        }

        try {
            return Carbon::parse((string) $valore)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }
}
