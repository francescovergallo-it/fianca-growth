<?php

namespace App\Services\Grants;

use App\Enums\AuditAction;
use App\Enums\ExpenseStatus;
use App\Models\Expense;
use App\Models\ExpensePayment;
use App\Models\GrantApplication;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Drive\DriveCopyService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Spese della pratica: registrazione, classificazione, conferma.
 *
 * La regola che non si piega: **la conferma del capitolo di spesa è sempre di
 * una persona**. Il sistema propone — con una confidenza e una motivazione
 * leggibile — ma non classifica mai da sé. Una spesa classificata male non si
 * nota fino alla rendicontazione, e a quel punto è un importo non
 * ammissibile che il cliente ha già speso.
 *
 * Una spesa si registra SEMPRE, anche se sfora una regola del bando:
 * nasconderla renderebbe la bussola inutile proprio nel momento in cui serve.
 */
class ExpenseService
{
    public function __construct(
        private readonly ExpenseCategorySuggester $suggester,
        private readonly AuditLogger $audit,
        private readonly DriveCopyService $driveCopies,
    ) {}

    /**
     * Registra una spesa.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, array<string, mixed>>  $lines
     */
    public function create(
        GrantApplication $application,
        array $data,
        User $actor,
        array $lines = [],
        string $source = Expense::SOURCE_MANUAL,
    ): Expense {
        return DB::transaction(function () use ($application, $data, $actor, $lines, $source): Expense {
            $invoiceDate = $this->toDate($data['invoice_date'] ?? null);

            $expense = $application->expenses()->create([
                'tenant_id' => $application->tenant_id ?? 'default',
                'grant_expense_category_id' => $this->nullableInt($data['grant_expense_category_id'] ?? null),
                'investment_plan_item_id' => $this->nullableInt($data['investment_plan_item_id'] ?? null),
                'supplier_id' => $this->nullableInt($data['supplier_id'] ?? null),

                'invoice_number' => $this->nullableString($data['invoice_number'] ?? null),
                'invoice_date' => $invoiceDate,
                // Denormalizzato per il riconoscimento dei duplicati.
                'invoice_year' => $invoiceDate?->year,
                'due_date' => $this->toDate($data['due_date'] ?? null),
                'cup' => $this->nullableString($data['cup'] ?? null),
                'cig' => $this->nullableString($data['cig'] ?? null),

                'taxable_amount' => (float) ($data['taxable_amount'] ?? 0),
                'vat_amount' => (float) ($data['vat_amount'] ?? 0),
                'total_amount' => (float) ($data['total_amount'] ?? 0),
                'eligible_amount' => $this->nullableFloat($data['eligible_amount'] ?? null),
                'eligible_amount_note' => $this->nullableString($data['eligible_amount_note'] ?? null),

                // Una spesa appena registrata non è confermata, nemmeno se
                // l'operatore ha già indicato il capitolo: la conferma è un
                // atto separato con un responsabile.
                'status' => ExpenseStatus::Caricata,
                'source' => $source,

                'disk' => $data['disk'] ?? null,
                'path' => $data['path'] ?? null,
                'original_filename' => $data['original_filename'] ?? null,
                'mime_type' => $data['mime_type'] ?? null,
                'size_bytes' => $data['size_bytes'] ?? null,
                'file_hash' => $data['file_hash'] ?? null,

                'notes' => $this->nullableString($data['notes'] ?? null),
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);

            foreach (array_values($lines) as $index => $line) {
                $expense->lines()->create([
                    'line_number' => $line['number'] ?? ($index + 1),
                    'description' => $line['description'] ?? null,
                    'quantity' => $line['quantity'] ?? null,
                    'unit_price' => $line['unit_price'] ?? null,
                    'total' => $line['total'] ?? null,
                    'vat_rate' => $line['vat_rate'] ?? null,
                ]);
            }

            // Il suggerimento si calcola all'ingresso, quando le righe sono
            // appena arrivate: è il momento in cui si hanno più informazioni.
            $this->suggester->suggestFor($expense->refresh());

            $this->audit->log(
                action: AuditAction::ExpenseRecorded,
                subject: $expense,
                meta: [
                    'invoice_number' => $expense->invoice_number,
                    'amount' => $expense->taxable_amount,
                    'source' => $source,
                ],
                actor: $actor,
                clientId: $application->client_id,
            );

            $this->driveCopies->request($expense);

            return $expense->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Expense $expense, array $data, User $actor): Expense
    {
        if ($expense->status === ExpenseStatus::Rendicontata) {
            throw new RuntimeException(
                'La spesa è già stata rendicontata all\'ente: non si modifica. '
                .'Se il dato è sbagliato, va corretto con una comunicazione all\'ente.'
            );
        }

        return DB::transaction(function () use ($expense, $data, $actor): Expense {
            $invoiceDate = array_key_exists('invoice_date', $data)
                ? $this->toDate($data['invoice_date'])
                : $expense->invoice_date;

            $expense->fill([
                'grant_expense_category_id' => array_key_exists('grant_expense_category_id', $data)
                    ? $this->nullableInt($data['grant_expense_category_id'])
                    : $expense->grant_expense_category_id,
                'investment_plan_item_id' => array_key_exists('investment_plan_item_id', $data)
                    ? $this->nullableInt($data['investment_plan_item_id'])
                    : $expense->investment_plan_item_id,
                'supplier_id' => array_key_exists('supplier_id', $data)
                    ? $this->nullableInt($data['supplier_id'])
                    : $expense->supplier_id,
                'invoice_number' => array_key_exists('invoice_number', $data)
                    ? $this->nullableString($data['invoice_number'])
                    : $expense->invoice_number,
                'invoice_date' => $invoiceDate,
                'invoice_year' => $invoiceDate?->year,
                'taxable_amount' => array_key_exists('taxable_amount', $data)
                    ? (float) $data['taxable_amount']
                    : $expense->taxable_amount,
                'vat_amount' => array_key_exists('vat_amount', $data)
                    ? (float) $data['vat_amount']
                    : $expense->vat_amount,
                'total_amount' => array_key_exists('total_amount', $data)
                    ? (float) $data['total_amount']
                    : $expense->total_amount,
                'eligible_amount' => array_key_exists('eligible_amount', $data)
                    ? $this->nullableFloat($data['eligible_amount'])
                    : $expense->eligible_amount,
                'eligible_amount_note' => array_key_exists('eligible_amount_note', $data)
                    ? $this->nullableString($data['eligible_amount_note'])
                    : $expense->eligible_amount_note,
                'notes' => array_key_exists('notes', $data)
                    ? $this->nullableString($data['notes'])
                    : $expense->notes,
                'updated_by' => $actor->id,
            ]);

            $changed = $expense->isDirty();

            // Non toccano importi né capitolo: la conferma resta.
            foreach (['due_date', 'cup', 'cig'] as $key) {
                if (array_key_exists($key, $data)) {
                    $expense->{$key} = $key === 'due_date' ? $this->toDate($data[$key]) : $this->nullableString($data[$key]);
                }
            }

            // Modificare una spesa già confermata la riporta in verifica: i
            // dati cambiati non li ha controllati nessuno.
            if ($changed && $expense->status === ExpenseStatus::Confermata) {
                $expense->status = ExpenseStatus::DaVerificare;
                $expense->confirmed_by = null;
                $expense->confirmed_at = null;
            }

            $expense->save();

            return $expense->refresh();
        });
    }

    /**
     * Conferma una spesa: da qui in poi conta nella bussola.
     *
     * @throws RuntimeException con l'elenco di ciò che manca
     */
    public function confirm(Expense $expense, User $actor): Expense
    {
        $blockers = $expense->blockersForConfirmation();

        if ($blockers !== []) {
            throw new RuntimeException(implode(' ', $blockers));
        }

        return DB::transaction(function () use ($expense, $actor): Expense {
            $expense->update([
                'status' => ExpenseStatus::Confermata,
                'confirmed_by' => $actor->id,
                'confirmed_at' => Carbon::now(),
                'discard_reason' => null,
                'updated_by' => $actor->id,
            ]);

            $this->audit->log(
                action: AuditAction::ExpenseConfirmed,
                subject: $expense,
                meta: [
                    'invoice_number' => $expense->invoice_number,
                    'category_id' => $expense->grant_expense_category_id,
                    'amount' => $expense->reportableAmount(),
                ],
                actor: $actor,
                clientId: $expense->application?->client_id,
            );

            return $expense->refresh();
        });
    }

    /**
     * Mette una spesa in verifica.
     *
     * Passaggio intermedio: distingue le fatture su cui un operatore ha già
     * messo mano da quelle che nessuno ha ancora guardato.
     */
    public function markForReview(Expense $expense, User $actor): Expense
    {
        $expense->update([
            'status' => ExpenseStatus::DaVerificare,
            'updated_by' => $actor->id,
        ]);

        return $expense->refresh();
    }

    /**
     * Scarta una spesa, con motivazione obbligatoria.
     *
     * Non si elimina: la fattura esiste, e sapere perché è stata esclusa serve
     * sia al cliente che in sede di controllo.
     */
    public function discard(Expense $expense, string $reason, User $actor): Expense
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new RuntimeException('Indica il motivo dello scarto: serve in sede di controllo.');
        }

        if ($expense->status === ExpenseStatus::Rendicontata) {
            throw new RuntimeException(
                'La spesa è già stata rendicontata: non si scarta senza una comunicazione all\'ente.'
            );
        }

        return DB::transaction(function () use ($expense, $reason, $actor): Expense {
            $expense->update([
                'status' => ExpenseStatus::Scartata,
                'discard_reason' => $reason,
                'confirmed_by' => null,
                'confirmed_at' => null,
                'updated_by' => $actor->id,
            ]);

            $this->audit->log(
                action: AuditAction::ExpenseDiscarded,
                subject: $expense,
                meta: [
                    'invoice_number' => $expense->invoice_number,
                    'reason' => $reason,
                ],
                actor: $actor,
                clientId: $expense->application?->client_id,
            );

            return $expense->refresh();
        });
    }

    /**
     * Accetta il suggerimento del sistema.
     *
     * Esiste come azione esplicita perché deve restare un gesto di una
     * persona: il suggerimento non si applica da sé.
     */
    public function acceptSuggestion(Expense $expense, User $actor): Expense
    {
        if ($expense->suggested_category_id === null) {
            throw new RuntimeException('Non c\'è nessun suggerimento da accettare.');
        }

        $expense->update([
            'grant_expense_category_id' => $expense->suggested_category_id,
            'updated_by' => $actor->id,
        ]);

        return $expense->refresh();
    }

    /**
     * Registra un pagamento.
     *
     * @param  array<string, mixed>  $data
     */
    public function addPayment(Expense $expense, array $data, User $actor): Expense
    {
        $amount = (float) ($data['amount'] ?? 0);

        if ($amount <= 0) {
            throw new RuntimeException('L\'importo del pagamento deve essere maggiore di zero.');
        }

        // Pagare più del totale documento è quasi sempre un errore di
        // battitura, e falserebbe il controllo «fattura non pagata».
        // I respinti non contano: altrimenti un bonifico respinto impedirebbe
        // di registrare quello giusto. I da verificare sì, perché sono soldi
        // che l'impresa dice di aver già mandato.
        $alreadyPaid = $expense->payments()
            ->where('verification_status', '!=', ExpensePayment::VERIFICATION_REJECTED)
            ->sum('amount');

        if ($expense->total_amount > 0 && $alreadyPaid + $amount > $expense->total_amount + 0.01) {
            throw new RuntimeException(sprintf(
                'I pagamenti registrati supererebbero il totale della fattura: limite %s euro, si arriverebbe a %s euro, %s euro in più. Verifica l\'importo.',
                number_format($expense->total_amount, 2, ',', '.'),
                number_format($alreadyPaid + $amount, 2, ',', '.'),
                number_format($alreadyPaid + $amount - $expense->total_amount, 2, ',', '.')
            ));
        }

        $expense->payments()->create([
            'paid_at' => $this->toDate($data['paid_at'] ?? null) ?? Carbon::today(),
            'amount' => $amount,
            'method' => $this->nullableString($data['method'] ?? null),
            'bank_reference' => $this->nullableString($data['bank_reference'] ?? null),
            'has_grant_reference' => (bool) ($data['has_grant_reference'] ?? false),
            'proof_document_id' => $this->nullableInt($data['proof_document_id'] ?? null),
            'notes' => $this->nullableString($data['notes'] ?? null),
            'created_by' => $actor->id,
        ]);

        return $expense->refresh();
    }

    /**
     * Cerca spese che sembrano la stessa fattura.
     *
     * Stesso fornitore, stesso numero, stesso anno. Non si blocca il
     * salvataggio: una nota di credito può portare lo stesso numero, e
     * impedirlo renderebbe impossibile registrarla. Si segnala e si lascia
     * decidere.
     *
     * @return Collection<int, Expense>
     */
    public function findPossibleDuplicates(GrantApplication $application, array $data, ?int $ignoreId = null)
    {
        $number = $this->nullableString($data['invoice_number'] ?? null);
        $supplierId = $this->nullableInt($data['supplier_id'] ?? null);
        $date = $this->toDate($data['invoice_date'] ?? null);
        $hash = $this->nullableString($data['file_hash'] ?? null);

        // Senza niente da confrontare il filtro qui sotto sarebbe vuoto, e ogni
        // spesa della pratica passerebbe per un doppione.
        if ($hash === null && ($number === null || $supplierId === null)) {
            return new Collection;
        }

        return Expense::query()
            ->where('grant_application_id', $application->id)
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->where(function ($query) use ($number, $supplierId, $date, $hash): void {
                // Stesso file: è lo stesso documento, senza dubbio.
                if ($hash !== null) {
                    $query->orWhere('file_hash', $hash);
                }

                // Stesso fornitore, numero e anno: molto probabile.
                if ($number !== null && $supplierId !== null) {
                    $query->orWhere(function ($inner) use ($number, $supplierId, $date): void {
                        $inner->where('invoice_number', $number)
                            ->where('supplier_id', $supplierId)
                            ->when(
                                $date !== null,
                                fn ($q) => $q->where('invoice_year', $date->year)
                            );
                    });
                }
            })
            ->get();
    }

    private function toDate(mixed $value): ?Carbon
    {
        if ($value instanceof Carbon) {
            return $value;
        }

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return Carbon::parse($value);
    }

    private function nullableInt(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    private function nullableFloat(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    private function nullableString(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $string = trim((string) $value);

        return $string === '' ? null : $string;
    }
}
