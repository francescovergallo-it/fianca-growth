<?php

namespace App\Services\Grants;

use App\Models\Expense;
use App\Models\ExpenseLine;
use App\Models\ExpenseLineAllocation;
use App\Models\ExpenseTaxonomySubcategory;
use App\Models\InvestmentPlanItem;
use App\Models\Procurement;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * L'abbinamento fra il progetto e i documenti.
 *
 * Il riferimento è **la voce prevista nel progetto**
 * --------------------------------------------------
 * Ogni documento si confronta con quella voce: contratto, fattura, pagamento.
 * L'abbinamento atteso è uno a uno, e qualsiasi discordanza produce un avviso.
 * Non si dà per scontato che un documento si classifichi da sé.
 *
 * Tre regole che il servizio non piega
 * ------------------------------------
 * 1. **vale solo da confermato.** Una proposta — dell'AI, del cliente, delle
 *    parole chiave — non imputa niente. Se imputasse, la responsabilità della
 *    rendicontazione finirebbe su un modello;
 * 2. **la somma delle imputazioni non supera la riga.** Il resto non imputato
 *    resta visibile come tale: azzerarlo d'ufficio o ripartirlo in proporzione
 *    produrrebbe un totale che quadra su numeri che nessuno ha scelto;
 * 3. **una discordanza entro tolleranza resta una discordanza dichiarata.**
 *    «Entro tolleranza» non è «uguale»: è una differenza che si è deciso di
 *    accettare, e la differenza si legge.
 */
class MatchingService
{
    public function __construct(private readonly VariationSimulator $tolerances) {}

    // ------------------------------------------------------------------
    // Classificazione della riga
    // ------------------------------------------------------------------

    /**
     * Registra la classificazione di una riga: che cosa è questo bene.
     *
     * Separata dall'imputazione: sapere *che cosa* è un bene e sapere *su
     * quale voce* va sono due informazioni diverse, e tenerle insieme
     * obbligherebbe a inventare una voce di piano per poter classificare.
     */
    public function classify(
        ExpenseLine $riga,
        ExpenseTaxonomySubcategory $sotto,
        string $origine = ExpenseLineAllocation::SOURCE_MANUAL,
        ?float $confidenza = null,
    ): ExpenseLine {
        $riga->update([
            'expense_taxonomy_subcategory_id' => $sotto->id,
            'classification_source' => $origine,
            'classification_confidence' => $confidenza,
        ]);

        return $riga->refresh();
    }

    // ------------------------------------------------------------------
    // Imputazione
    // ------------------------------------------------------------------

    /**
     * Propone un'imputazione, senza che valga.
     *
     * È la porta per l'AI, per il cliente e per il riconoscimento a parole
     * chiave: scrive una riga con `confirmed_at` nullo, che compare nella coda
     * «da abbinare» e non entra in nessun conto.
     *
     * @param  array<string, mixed>  $dati
     */
    public function propose(ExpenseLine $riga, array $dati, ?User $attore = null): ExpenseLineAllocation
    {
        $importo = $this->importoValido($riga, $dati);

        $allocazione = new ExpenseLineAllocation([
            'expense_line_id' => $riga->id,
            'investment_plan_item_id' => $dati['investment_plan_item_id'] ?? null,
            'procurement_id' => $dati['procurement_id'] ?? null,
            'expense_taxonomy_subcategory_id' => $dati['expense_taxonomy_subcategory_id'] ?? null,
            'amount' => $importo,
            'source' => $dati['source'] ?? ExpenseLineAllocation::SOURCE_AI,
            'confidence' => $dati['confidence'] ?? null,
            'explanation' => $dati['explanation'] ?? null,
            'proposed_by' => $attore?->id,
            'notes' => $dati['notes'] ?? null,
        ]);

        $allocazione->save();

        return $allocazione;
    }

    /**
     * Conferma un'imputazione: da qui vale.
     *
     * È l'unico punto in cui un abbinamento diventa valido, e porta un nome e
     * una data. Un abbinamento senza autore non si può ricondurre a nessuna
     * decisione — e in un controllo è la prima cosa che si chiede.
     */
    public function confirm(ExpenseLineAllocation $allocazione, User $attore): ExpenseLineAllocation
    {
        if ($allocazione->isConfirmed()) {
            return $allocazione;
        }

        /*
         * La quadratura si verifica al momento della conferma, non della
         * proposta.
         *
         * Le proposte possono essere più di una e sovrapporsi - due ipotesi
         * sulla stessa riga sono normali. È confermandole che si decide, e lì
         * la somma deve stare dentro il totale della riga.
         */
        $riga = $allocazione->line;

        if ($riga === null) {
            throw new RuntimeException('L\'imputazione non è collegata a nessuna riga di fattura.');
        }

        $giaImputato = $riga->allocatedAmount();
        $totale = (float) ($riga->total ?? 0);

        if ($giaImputato + (float) $allocazione->amount > $totale + 0.009) {
            throw new RuntimeException(sprintf(
                'Confermando questa imputazione la riga risulterebbe imputata per %s € su un '
                .'totale di %s €. La somma delle imputazioni non può superare la riga: '
                .'correggi gli importi.',
                number_format($giaImputato + (float) $allocazione->amount, 2, ',', '.'),
                number_format($totale, 2, ',', '.')
            ));
        }

        $allocazione->update([
            'confirmed_by' => $attore->id,
            'confirmed_at' => Carbon::now(),
        ]);

        return $allocazione->refresh();
    }

    /**
     * Imputa e conferma in un passo, per l'inserimento a mano.
     *
     * @param  array<string, mixed>  $dati
     */
    public function allocate(ExpenseLine $riga, array $dati, User $attore): ExpenseLineAllocation
    {
        return DB::transaction(function () use ($riga, $dati, $attore): ExpenseLineAllocation {
            $dati['source'] = $dati['source'] ?? ExpenseLineAllocation::SOURCE_MANUAL;

            $allocazione = $this->propose($riga, $dati, $attore);

            return $this->confirm($allocazione, $attore);
        });
    }

    /**
     * Ripartisce una riga su più voci, in un colpo solo.
     *
     * @param  array<int, array<string, mixed>>  $quote
     * @return array<int, ExpenseLineAllocation>
     */
    public function split(ExpenseLine $riga, array $quote, User $attore): array
    {
        $somma = 0.0;

        foreach ($quote as $quota) {
            $somma += (float) ($quota['amount'] ?? 0);
        }

        $totale = (float) ($riga->total ?? 0);

        if ($somma > $totale + 0.009) {
            throw new RuntimeException(sprintf(
                'La ripartizione somma %s € su una riga da %s €.',
                number_format($somma, 2, ',', '.'),
                number_format($totale, 2, ',', '.')
            ));
        }

        return DB::transaction(function () use ($riga, $quote, $attore): array {
            /*
             * Le imputazioni precedenti si cancellano.
             *
             * Una ripartizione che si sommasse a quelle già presenti
             * sfonderebbe il totale al secondo salvataggio, e l'operatore
             * vedrebbe un errore su una ripartizione che ha scritto giusta.
             */
            $riga->allocations()->delete();

            $fatte = [];

            foreach ($quote as $quota) {
                $fatte[] = $this->allocate($riga->refresh(), $quota, $attore);
            }

            return $fatte;
        });
    }

    /**
     * @param  array<string, mixed>  $dati
     */
    private function importoValido(ExpenseLine $riga, array $dati): float
    {
        $importo = (float) ($dati['amount'] ?? $riga->total ?? 0);

        if ($importo <= 0) {
            throw new RuntimeException('Un\'imputazione a zero non imputa niente.');
        }

        if ($importo > (float) ($riga->total ?? 0) + 0.009) {
            throw new RuntimeException(sprintf(
                'Non si possono imputare %s € su una riga da %s €.',
                number_format($importo, 2, ',', '.'),
                number_format((float) ($riga->total ?? 0), 2, ',', '.')
            ));
        }

        return round($importo, 2);
    }

    // ------------------------------------------------------------------
    // La quadratura della fattura
    // ------------------------------------------------------------------

    /**
     * Quanto di una fattura è imputato, e quanto no.
     *
     * Le righe **non imputate** restano visibili come «importo non imputato»:
     * è il numero che dice se la fattura è davvero abbinata, e nasconderlo
     * farebbe sembrare completa una rendicontazione a metà.
     *
     * @return array<string, mixed>
     */
    public function reconcile(Expense $fattura): array
    {
        $righe = $fattura->lines()->with('allocations')->get();

        if ($righe->isEmpty()) {
            /*
             * Una fattura senza righe non è «quadrata».
             *
             * Non si può dire che tutto sia imputato quando non c'è niente da
             * imputare: l'imponibile di testata esiste e non è stato
             * assegnato. Dirlo quadrato farebbe passare la fattura come
             * abbinata.
             */
            return [
                'has_lines' => false,
                'taxable_amount' => (float) $fattura->taxable_amount,
                'allocated' => 0.0,
                'unallocated' => (float) $fattura->taxable_amount,
                'balanced' => false,
                'lines' => [],
                'message' => 'La fattura non ha righe: l\'imponibile non è imputato a nessuna '
                    .'voce. Va spezzata in righe oppure imputata a testata.',
            ];
        }

        $imputato = 0.0;
        $sommaRighe = 0.0;
        $dettaglio = [];

        foreach ($righe as $riga) {
            $imputatoRiga = $riga->allocatedAmount();
            $imputato += $imputatoRiga;
            $sommaRighe += (float) ($riga->total ?? 0);

            $dettaglio[] = [
                'line_id' => $riga->id,
                'description' => $riga->description,
                'total' => (float) ($riga->total ?? 0),
                'allocated' => $imputatoRiga,
                'unallocated' => $riga->unallocatedAmount(),
                'fully_allocated' => $riga->isFullyAllocated(),
                'subcategory' => $riga->subcategory?->name,
                'classification_source' => $riga->classification_source,
                'proposals' => $riga->allocations()->proposed()->count(),
            ];
        }

        $nonImputato = round($sommaRighe - $imputato, 2);

        return [
            'has_lines' => true,
            'taxable_amount' => (float) $fattura->taxable_amount,
            'lines_total' => round($sommaRighe, 2),
            'allocated' => round($imputato, 2),
            'unallocated' => $nonImputato,
            'balanced' => abs($nonImputato) < 0.005,

            /*
             * Lo scarto fra la somma delle righe e l'imponibile di testata.
             *
             * Succede con le fatture importate: una riga non letta, uno sconto
             * a piè di fattura. Si dichiara invece di preferire uno dei due
             * numeri, perché scegliere in silenzio significa rendicontare un
             * importo che non sta sul documento.
             */
            'header_mismatch' => abs(round($sommaRighe - (float) $fattura->taxable_amount, 2)) >= 0.005
                ? round($sommaRighe - (float) $fattura->taxable_amount, 2)
                : null,

            'lines' => $dettaglio,
            'message' => abs($nonImputato) < 0.005
                ? null
                : sprintf(
                    '%s € non imputati a nessuna voce di piano.',
                    number_format(abs($nonImputato), 2, ',', '.')
                ),
        ];
    }

    // ------------------------------------------------------------------
    // La vista affiancata
    // ------------------------------------------------------------------

    /**
     * Progetto ↔ contratto ↔ fatture ↔ pagamenti, con gli scostamenti.
     *
     * È la vista del §5.2. Ogni confronto porta uno di quattro esiti:
     * corrispondente, entro tolleranza, scostamento rilevante, mancante — e
     * «entro tolleranza» **non** è «corrispondente»: è una differenza che si è
     * deciso di accettare, e resta leggibile.
     *
     * @return array<string, mixed>
     */
    public function comparison(Procurement $acquisto): array
    {
        $voce = $acquisto->planItem;
        $programmaId = $acquisto->application?->grant_program_id;
        $sotto = $acquisto->subcategory;

        $previsto = $voce === null ? null : (float) $voce->planned_amount;
        $contrattuale = $acquisto->contract_amount === null ? null : (float) $acquisto->contract_amount;
        $fatturato = $acquisto->invoicedAmount();
        $pagato = $acquisto->paidAmount();

        $confronti = [];

        // --- progetto ↔ contratto ---
        $confronti[] = $this->confronto(
            'progetto_contratto',
            'Progetto → contratto',
            $previsto,
            $contrattuale,
            $programmaId,
            $sotto,
            'Nel piano la voce vale %s, il contratto %s.'
        );

        // --- contratto ↔ fatture ---
        $confronti[] = $this->confronto(
            'contratto_fatture',
            'Contratto → fatture',
            $contrattuale,
            $fatturato > 0 ? $fatturato : null,
            $programmaId,
            $sotto,
            'Il contratto vale %s, le fatture %s.'
        );

        // --- fatture ↔ pagamenti ---
        // IVA inclusa: il bonifico comprende l'IVA, e confrontarlo con
        // l'imponibile darebbe un pagamento parziale per corrispondente.
        $fatturatoTotale = $acquisto->invoicedTotalAmount();

        $confronti[] = $this->confronto(
            'fatture_pagamenti',
            'Fatture → pagamenti',
            $fatturatoTotale > 0 ? $fatturatoTotale : null,
            $pagato > 0 ? $pagato : null,
            $programmaId,
            $sotto,
            'Le fatture valgono %s IVA inclusa, i pagamenti %s.'
        );

        // --- fornitore ---
        $confronti[] = $this->confrontoFornitore($acquisto, $voce);

        // --- bene o servizio ---
        $confronti[] = $this->confrontoBene($acquisto, $voce);

        return [
            'procurement_id' => $acquisto->id,
            'plan_item' => $voce === null ? null : [
                'id' => $voce->id,
                'description' => $voce->description,
                'category' => $voce->category?->label(),
                'planned_amount' => (float) $voce->planned_amount,
                'supplier' => $voce->supplier?->name,
            ],

            /*
             * Senza voce di piano il confronto non si fa, e lo si dice.
             *
             * Il riferimento del controllo È la voce prevista: senza, non c'è
             * niente con cui confrontare, e dire «tutto corrisponde»
             * significherebbe confrontare un documento con se stesso.
             */
            'plan_item_missing' => $voce === null,

            'amounts' => [
                'planned' => $previsto,
                'contract' => $contrattuale,
                'invoiced' => round($fatturato, 2),
                'paid' => round($pagato, 2),
            ],

            'comparisons' => $confronti,
            /*
             * Le cose da sistemare: scostamenti rilevanti e documenti
             * mancanti. NON `non_confrontabile`, che è l'assenza di un termine
             * di confronto: elencarlo riempirebbe la lista di righe su cui non
             * c'è niente da fare, e una lista così si smette di leggere.
             */
            'relevant_issues' => array_values(array_filter(
                $confronti,
                fn (array $c): bool => in_array(
                    $c['status'],
                    ['scostamento_rilevante', 'mancante'],
                    true
                )
            )),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function confronto(
        string $chiave,
        string $etichetta,
        ?float $atteso,
        ?float $effettivo,
        ?int $programmaId,
        ?ExpenseTaxonomySubcategory $sotto,
        string $formato,
    ): array {
        if ($atteso === null || $effettivo === null) {
            return [
                'key' => $chiave,
                'label' => $etichetta,

                /*
                 * Due assenze diverse, e confonderle costa attenzione.
                 *
                 * `non_confrontabile`: il termine di confronto non esiste, non
                 * c'è niente da fare. Metterlo fra le cose da sistemare
                 * farebbe sembrare problematico ogni acquisto a cui manca un
                 * dato che nessuno ha mai inserito nel piano.
                 *
                 * `mancante`: il confronto si potrebbe fare e il documento non
                 * c'è. Quello sì è da fare.
                 */
                'status' => $atteso === null ? 'non_confrontabile' : 'mancante',

                'expected' => $atteso,
                'actual' => $effettivo,
                'delta' => null,
                'message' => $atteso === null
                    ? 'Il termine di confronto non c\'è: il controllo non si può fare.'
                    : 'Il documento non c\'è ancora.',
            ];
        }

        $esito = $this->tolerances->compare($atteso, $effettivo, $programmaId, $sotto);

        return [
            'key' => $chiave,
            'label' => $etichetta,
            'status' => $esito['status'],
            'expected' => round($atteso, 2),
            'actual' => round($effettivo, 2),
            'delta' => $esito['delta'],
            'tolerance' => $esito['tolerance'],
            'message' => $esito['status'] === 'corrispondente'
                ? null
                : sprintf(
                    $formato.' %s',
                    number_format($atteso, 2, ',', '.').' €',
                    number_format($effettivo, 2, ',', '.').' €',
                    (string) $esito['message']
                ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function confrontoFornitore(Procurement $acquisto, ?InvestmentPlanItem $voce): array
    {
        $previsto = $voce?->supplier_id;
        $effettivo = $acquisto->supplier_id;

        if ($previsto === null || $effettivo === null) {
            return [
                'key' => 'fornitore',
                'label' => 'Fornitore',
                'status' => $previsto === null ? 'non_confrontabile' : 'mancante',
                'message' => $previsto === null
                    ? 'Nel piano non è indicato un fornitore previsto: non c\'è niente da confrontare.'
                    : 'L\'acquisto non ha ancora un fornitore.',
            ];
        }

        $uguale = (int) $previsto === (int) $effettivo;

        return [
            'key' => 'fornitore',
            'label' => 'Fornitore',

            /*
             * Un fornitore diverso è INFORMATIVO, non un errore.
             *
             * Cambiare fornitore a parità di bene è normale e in molti bandi
             * non richiede niente. Trattarlo come uno scostamento rilevante
             * riempirebbe la pagina di allarmi su fatti regolari, e dopo il
             * terzo nessuno guarderebbe più nemmeno quelli veri.
             */
            'status' => $uguale ? 'corrispondente' : 'informativo',
            'expected' => $voce->supplier?->name,
            'actual' => $acquisto->supplier?->name,
            'message' => $uguale
                ? null
                : sprintf(
                    'Il fornitore è cambiato: nel piano «%s», sull\'acquisto «%s». '
                    .'Non è un errore in sé, ma in alcuni bandi va comunicato.',
                    (string) $voce->supplier?->name,
                    (string) $acquisto->supplier?->name
                ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function confrontoBene(Procurement $acquisto, ?InvestmentPlanItem $voce): array
    {
        if ($voce === null) {
            return [
                'key' => 'bene',
                'label' => 'Bene o servizio',
                'status' => 'mancante',
                'message' => 'Senza voce di piano non c\'è niente con cui confrontare.',
            ];
        }

        /*
         * Il confronto fra descrizioni NON si fa a macchina.
         *
         * «Scaffalatura metallica 5 ripiani» e «scaffali magazzino» sono lo
         * stesso bene; «server» e «servizio» si somigliano e non lo sono.
         * Qualunque soglia di somiglianza produrrebbe sia falsi allarmi sia
         * silenzi, e di una classificazione sbagliata nessuno saprebbe il
         * perché. Si affianca il testo e lo guarda una persona.
         */
        return [
            'key' => 'bene',
            'label' => 'Bene o servizio',
            'status' => 'da_verificare',
            'expected' => $voce->description,
            'actual' => $acquisto->description,
            'message' => 'Il confronto fra le descrizioni lo fa una persona: nomi diversi '
                .'possono indicare lo stesso bene, e nomi simili beni diversi.',
        ];
    }

    // ------------------------------------------------------------------
    // La coda «da abbinare»
    // ------------------------------------------------------------------

    /**
     * Le righe che aspettano una decisione.
     *
     * Ci finiscono tre casi, e il terzo è quello che il brief chiede di non
     * perdere: una proposta dell'AI e una classificazione di chi ha caricato
     * che **non coincidono**. Scegliere una delle due in automatico
     * significherebbe decidere nel punto in cui si sa di non sapere.
     *
     * @return array<int, array<string, mixed>>
     */
    public function pendingQueue(?int $grantApplicationId = null, int $limite = 100): array
    {
        $righe = ExpenseLine::query()
            ->with(['expense', 'allocations', 'subcategory'])
            ->when(
                $grantApplicationId !== null,
                fn ($q) => $q->whereHas(
                    'expense',
                    fn ($qq) => $qq->where('grant_application_id', $grantApplicationId)
                )
            )
            ->whereHas('allocations', fn ($q) => $q->whereNull('confirmed_at'))
            ->orWhere(function ($q) use ($grantApplicationId): void {
                // Righe senza nessuna imputazione: non le ha guardate nessuno.
                $q->whereDoesntHave('allocations')
                    ->when(
                        $grantApplicationId !== null,
                        fn ($qq) => $qq->whereHas(
                            'expense',
                            fn ($qqq) => $qqq->where('grant_application_id', $grantApplicationId)
                        )
                    );
            })
            ->limit($limite)
            ->get();

        return $righe->map(function (ExpenseLine $riga): array {
            $proposte = $riga->allocations()->proposed()->with(['planItem', 'subcategory'])->get();

            $sottoProposte = $proposte
                ->pluck('expense_taxonomy_subcategory_id')
                ->filter()
                ->unique();

            return [
                'line_id' => $riga->id,
                'expense_id' => $riga->expense_id,
                'invoice_number' => $riga->expense?->invoice_number,
                'description' => $riga->description,
                'total' => (float) ($riga->total ?? 0),
                'unallocated' => $riga->unallocatedAmount(),

                'declared_subcategory' => $riga->subcategory?->name,
                'declared_source' => $riga->classification_source,

                'proposals' => $proposte->map(fn (ExpenseLineAllocation $a): array => [
                    'id' => $a->id,
                    'amount' => (float) $a->amount,
                    'source' => $a->source,
                    'source_label' => $a->sourceLabel(),
                    'confidence' => $a->confidence,
                    'low_confidence' => $a->isLowConfidence(),
                    'explanation' => $a->explanation,
                    'plan_item' => $a->planItem?->description,
                    'subcategory' => $a->subcategory?->name,
                ])->values()->all(),

                /*
                 * Il motivo per cui questa riga è in coda.
                 *
                 * Dirlo cambia il lavoro: «nessuno l'ha guardata» si risolve
                 * guardandola, «due proposte diverse» si risolve scegliendo, e
                 * «confidenza bassa» si risolve controllando il documento.
                 */
                'reason' => match (true) {
                    $proposte->isEmpty() => 'nessuna proposta: va classificata',
                    $sottoProposte->count() > 1 => 'proposte in disaccordo: vanno confrontate',
                    $proposte->contains(fn (ExpenseLineAllocation $a): bool => $a->isLowConfidence()) => 'confidenza bassa: va controllato il documento',
                    default => 'da confermare',
                },
            ];
        })->values()->all();
    }

    /**
     * Quanto funziona la classificazione assistita.
     *
     * Serve a decidere **dopo la prova** se tenere la funzione: senza numeri,
     * la decisione si prenderebbe sull'impressione dell'ultimo caso andato
     * male.
     *
     * @return array<string, mixed>
     */
    public function statistics(?int $grantApplicationId = null): array
    {
        $query = ExpenseLineAllocation::query()
            ->when(
                $grantApplicationId !== null,
                fn ($q) => $q->whereHas(
                    'line.expense',
                    fn ($qq) => $qq->where('grant_application_id', $grantApplicationId)
                )
            );

        $totali = (clone $query)->count();
        $confermate = (clone $query)->confirmed()->count();

        $perOrigine = [];

        foreach (array_keys(ExpenseLineAllocation::SOURCES) as $origine) {
            $diOrigine = (clone $query)->where('source', $origine);
            $quante = (clone $diOrigine)->count();

            if ($quante === 0) {
                continue;
            }

            $perOrigine[$origine] = [
                'label' => ExpenseLineAllocation::SOURCES[$origine],
                'proposed' => $quante,
                'confirmed' => (clone $diOrigine)->confirmed()->count(),
            ];
        }

        /*
         * Il tempo di chiusura della coda: dalla proposta alla conferma.
         *
         * In ore e come mediana, non come media: una proposta rimasta un mese
         * in coda alzerebbe la media fino a farla sembrare il caso tipico.
         */
        $ore = (clone $query)->confirmed()
            ->get(['created_at', 'confirmed_at'])
            ->map(fn (ExpenseLineAllocation $a): float => $a->created_at === null || $a->confirmed_at === null
                ? 0.0
                : max(0.0, $a->created_at->diffInMinutes($a->confirmed_at) / 60))
            ->sort()
            ->values();

        $mediana = $ore->isEmpty()
            ? null
            : round((float) ($ore->count() % 2 === 1
                ? $ore[intdiv($ore->count(), 2)]
                : ($ore[$ore->count() / 2 - 1] + $ore[$ore->count() / 2]) / 2), 1);

        return [
            'total' => $totali,
            'confirmed' => $confermate,
            'pending' => $totali - $confermate,
            'by_source' => $perOrigine,
            'median_hours_to_confirm' => $mediana,

            /*
             * La percentuale si calcola solo con numeri abbastanza grandi.
             *
             * «Il 100% delle proposte accettate» su due proposte è vero e non
             * significa niente: pubblicarlo farebbe decidere di tenere una
             * funzione su due casi.
             */
            'acceptance_rate' => $totali >= 20
                ? round($confermate / $totali * 100, 1)
                : null,
            'rate_note' => $totali >= 20
                ? null
                : sprintf(
                    'Troppe poche proposte (%d) per una percentuale che voglia dire qualcosa: '
                    .'ne servono almeno 20.',
                    $totali
                ),
        ];
    }
}
