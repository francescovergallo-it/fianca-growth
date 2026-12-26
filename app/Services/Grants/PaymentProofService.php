<?php

namespace App\Services\Grants;

use App\Models\Expense;
use App\Models\ExpensePayment;
use App\Models\GrantApplication;
use App\Models\LeaseInstalment;
use App\Models\Procurement;
use App\Models\User;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * La prova del pagamento eseguito, e il piano canoni.
 *
 * La condizione che non si negozia
 * --------------------------------
 * Un pagamento si verifica solo se ha un **riferimento di esecuzione** —
 * CRO/TRN per un bonifico. Lo assegna la banca *dopo* l'esecuzione, ed è
 * l'unico dato che distingue una disposizione da un pagamento avvenuto: una
 * disposizione può essere revocata, può non avere fondi, può restare sospesa.
 *
 * Rendicontare una disposizione significa dichiarare una spesa che forse non è
 * mai partita, e la differenza si scopre al controllo — quando il termine per
 * rifare il bonifico è passato.
 *
 * Quello che il servizio NON pretende
 * -----------------------------------
 * Il CUP o il riferimento alla fattura in causale **non si pretendono per
 * impostazione predefinita**: il CUP si indica sulla pratica, il riferimento
 * alla fattura sul bando, e i campi sono nulli finché nessuno li compila. Un controllo su una regola
 * inventata farebbe risultare non verificabili pagamenti in regola, e dopo il
 * secondo falso allarme l'avviso si ignora.
 */
class PaymentProofService
{
    /**
     * Verifica un pagamento, se si può.
     */
    public function verify(ExpensePayment $pagamento, User $attore, ?string $nota = null): ExpensePayment
    {
        if (! $pagamento->mayBeVerified()) {
            throw new RuntimeException(
                (string) $pagamento->missingForVerification()
            );
        }

        $pagamento->update([
            'verification_status' => ExpensePayment::VERIFICATION_VERIFIED,
            'verified_by' => $attore->id,
            'verified_at' => Carbon::now(),
            'verification_note' => $nota,
        ]);

        return $pagamento->refresh();
    }

    /**
     * Respinge un pagamento, con il motivo.
     *
     * Il motivo è obbligatorio: «respinto» senza spiegazione manda chi deve
     * rimediare a indovinare, e di solito a ricaricare lo stesso file.
     */
    public function reject(ExpensePayment $pagamento, User $attore, string $motivo): ExpensePayment
    {
        if (trim($motivo) === '') {
            throw new RuntimeException(
                'Serve il motivo del rifiuto: senza, chi deve rimediare ricarica lo stesso file.'
            );
        }

        $pagamento->update([
            'verification_status' => ExpensePayment::VERIFICATION_REJECTED,
            'verified_by' => $attore->id,
            'verified_at' => Carbon::now(),
            'verification_note' => $motivo,
        ]);

        return $pagamento->refresh();
    }

    /**
     * Che cosa manca a un pagamento per essere una prova completa.
     *
     * @return array<string, mixed>
     */
    public function review(ExpensePayment $pagamento, ?GrantApplication $pratica = null): array
    {
        $bando = $pratica?->program;
        $problemi = [];

        if (! $pagamento->hasExecutionReference()) {
            $problemi[] = [
                'key' => 'cro',
                'severity' => 'blocking',
                'message' => (string) $pagamento->missingForVerification(),
            ];
        }

        if (blank($pagamento->payer_name) || blank($pagamento->beneficiary_name)) {
            $problemi[] = [
                'key' => 'parti',
                'severity' => 'warning',
                'message' => 'Ordinante o beneficiario non registrati: un bonifico pagato da un '
                    .'conto che non è dell\'impresa, o a un soggetto che non è il fornitore, '
                    .'non è ammissibile, e senza i due nomi il controllo non si può fare.',
            ];
        }

        /*
         * Il CUP in causale si pretende SOLO se lo dice la pratica.
         *
         * Nullo = nessuno l'ha indicato, e non si pretende. Il
         * controllo lo dichiara non fatto invece di tacere o di inventarlo.
         */
        $cup = $pratica?->requires_cup_in_payment_reason;

        if ($cup === true && ! $pagamento->has_grant_reference) {
            $problemi[] = [
                'key' => 'cup',
                'severity' => 'warning',
                'message' => 'Per questa pratica il CUP va nella causale, e la causale registrata '
                    .'non lo riporta. Rifare il bonifico dopo è impossibile: va verificato subito.',
            ];
        }

        $fattura = $bando?->requires_invoice_in_payment_reason;

        if ($fattura === true && ! $pagamento->has_invoice_reference) {
            $problemi[] = [
                'key' => 'riferimento_fattura',
                'severity' => 'warning',
                'message' => 'Questo bando pretende il riferimento alla fattura in causale.',
            ];
        }

        return [
            'may_be_verified' => $pagamento->mayBeVerified(),
            'is_verified' => $pagamento->isVerified(),
            'problems' => $problemi,

            /*
             * Quali controlli NON sono stati fatti, e perché.
             *
             * Un elenco di problemi vuoto su controlli mai eseguiti è
             * indistinguibile da un elenco vuoto su controlli superati: la
             * differenza va scritta, altrimenti «nessun problema» significa
             * due cose opposte.
             */
            'not_checked' => array_values(array_filter([
                $cup === null
                    ? 'CUP in causale: sulla pratica non è indicato se serve.'
                    : null,
                $fattura === null
                    ? 'Riferimento alla fattura in causale: il bando non dichiara se lo pretende.'
                    : null,
            ])),
        ];
    }

    /**
     * Il saldo di una fattura: totale, pagato, residuo.
     *
     * Conta solo i pagamenti **verificati**: se contasse anche quelli da
     * verificare, una fattura risulterebbe pagata sulla parola di chi ha
     * inserito la riga, e il residuo direbbe zero su un bonifico che nessuno
     * ha visto.
     *
     * @return array<string, mixed>
     */
    public function invoiceBalance(Expense $fattura): array
    {
        $totale = (float) $fattura->taxable_amount;

        $verificato = (float) $fattura->payments()
            ->where('verification_status', ExpensePayment::VERIFICATION_VERIFIED)
            ->sum('amount');

        $registrato = (float) $fattura->payments()->sum('amount');

        return [
            'taxable_amount' => $totale,
            'paid_verified' => round($verificato, 2),
            'paid_recorded' => round($registrato, 2),
            'remaining' => round($totale - $verificato, 2),
            'fully_paid' => ($totale - $verificato) <= 0.009,

            /*
             * La differenza fra registrato e verificato, quando c'è.
             *
             * È il numero che dice «ci sono bonifici che nessuno ha ancora
             * controllato»: senza, un residuo di zero sul registrato
             * sembrerebbe una fattura chiusa.
             */
            'awaiting_verification' => round($registrato - $verificato, 2),
        ];
    }

    // ------------------------------------------------------------------
    // Il piano canoni
    // ------------------------------------------------------------------

    /**
     * Registra il piano canoni di un leasing.
     *
     * @param  array<int, array<string, mixed>>  $rate
     * @return array<int, LeaseInstalment>
     */
    public function storeLeasePlan(
        Procurement $acquisto,
        array $rate,
        ?int $documentoSorgente = null,
    ): array {
        if (! $acquisto->invoicing_mode->requiresInstalmentPlan()) {
            throw new RuntimeException(
                'Il piano canoni si registra solo su un acquisto in leasing.'
            );
        }

        /*
         * Il piano deve risultare DAL CONTRATTO.
         *
         * Senza il documento sorgente si registra comunque, ma la riga lo
         * dichiara: un piano inserito a mano senza il contratto che lo
         * conferma è una dichiarazione dell'operatore su numeri che l'ente
         * leggerà come dell'impresa.
         */
        $create = [];

        foreach ($rate as $indice => $rata) {
            $create[] = LeaseInstalment::query()->updateOrCreate(
                [
                    'procurement_id' => $acquisto->id,
                    'number' => (int) ($rata['number'] ?? $indice + 1),
                ],
                [
                    'tenant_id' => $acquisto->tenant_id ?? 'default',
                    'due_date' => $rata['due_date'] ?? null,
                    'amount' => (float) ($rata['amount'] ?? 0),
                    'status' => $rata['status'] ?? LeaseInstalment::STATUS_EXPECTED,
                    'is_eligible' => $rata['is_eligible'] ?? null,
                    'eligibility_note' => $rata['eligibility_note'] ?? null,
                    'source_document_id' => $documentoSorgente,
                    'notes' => $rata['notes'] ?? null,
                ]
            );
        }

        return $create;
    }

    /**
     * Il quadro del piano canoni.
     *
     * @return array<string, mixed>
     */
    public function leasePlan(Procurement $acquisto): array
    {
        $rate = $acquisto->leaseInstalments()->orderBy('number')->get();

        if ($rate->isEmpty()) {
            return [
                'has_plan' => false,
                'message' => 'Nessun piano canoni registrato. Il piano deve risultare dal '
                    .'contratto di leasing: senza, non si sa quanti canoni ci si aspetta '
                    .'né quali siano rendicontabili.',
                'instalments' => [],
            ];
        }

        $senzaContratto = $rate->whereNull('source_document_id')->count();
        $daDecidere = $rate->whereNull('is_eligible')->count();

        return [
            'has_plan' => true,
            'count' => $rate->count(),
            'total' => round((float) $rate->sum('amount'), 2),

            /*
             * L'ammissibilità dei canoni NON si assume.
             *
             * Dare per ammissibile ogni canone gonfierebbe la
             * rendicontazione con quote che il bando esclude (interessi,
             * maxicanone, riscatto). Quelli da decidere si contano.
             */
            'eligible_total' => round(
                (float) $rate->where('is_eligible', true)->sum('amount'),
                2
            ),
            'undecided_count' => $daDecidere,

            'paid_total' => round(
                (float) $rate->where('status', LeaseInstalment::STATUS_PAID)->sum('amount'),
                2
            ),

            'without_contract' => $senzaContratto,

            'message' => match (true) {
                $senzaContratto > 0 => sprintf(
                    '%d canoni su %d non hanno il contratto come fonte: il piano deve '
                    .'risultare dal contratto.',
                    $senzaContratto,
                    $rate->count()
                ),
                $daDecidere > 0 => sprintf(
                    '%d canoni su %d senza ammissibilità decisa: quali canoni siano '
                    .'rendicontabili dipende dal bando, e non si assume.',
                    $daDecidere,
                    $rate->count()
                ),
                default => null,
            },

            'instalments' => $rate->map(fn (LeaseInstalment $r): array => [
                'id' => $r->id,
                'number' => $r->number,
                'due_date' => $r->due_date?->toDateString(),
                'amount' => (float) $r->amount,
                'status' => $r->status,
                'is_eligible' => $r->is_eligible,
                'eligibility_note' => $r->eligibility_note,
                'has_source' => $r->source_document_id !== null,
                'is_overdue' => $r->isOverdue(),
            ])->values()->all(),
        ];
    }
}
