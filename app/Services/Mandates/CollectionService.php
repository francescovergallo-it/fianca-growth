<?php

namespace App\Services\Mandates;

use App\Models\BillableItem;
use App\Models\BillablePayment;
use App\Models\Mandate;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Gli incassi: chi li conferma, cosa deve ancora entrare, cosa è scaduto.
 *
 * La conferma è del supervisore
 * -----------------------------
 * Chi lavora una pratica ha un interesse a dichiararla pagata: sblocca
 * l'istruttoria, chiude una riga che dà fastidio. Il modo più semplice per non
 * mettere nessuno in quella posizione è non dargli il bottone — e per questo
 * conferma chi vede l'intero portafoglio (supervisore, amministratore,
 * superadmin), non chi esegue.
 *
 * Atteso e ricevuto
 * -----------------
 * Confermare un pagamento significa registrare **quanto** e **entro quando**;
 * l'incasso vero è un secondo atto, con la sua data. Tenere una cosa sola
 * vorrebbe dire non poter rispondere a «cosa doveva entrare questo mese e non
 * è entrato».
 */
class CollectionService
{
    /**
     * Registra un incasso atteso (o già ricevuto) su una voce da fatturare.
     *
     * @param  array<string, mixed>  $data
     */
    public function confirm(BillableItem $item, array $data, User $actor): BillablePayment
    {
        $this->assertMayConfirm($actor);

        $importo = $this->toAmount($data['amount'] ?? null);

        if ($importo === null || $importo <= 0) {
            throw new RuntimeException('Indica l\'importo dell\'incasso.');
        }

        /*
         * Non si incassa più di quanto è maturato.
         *
         * Un importo più alto della voce non è un pagamento generoso: è un
         * errore di digitazione o la riga sbagliata, e lasciato passare
         * falserebbe l'incassato di tutto lo studio.
         */
        $residuo = $this->outstandingFor($item);

        if ($importo - $residuo > 0.009) {
            throw new RuntimeException(sprintf(
                'L\'importo supera il residuo di questa voce (%s): controlla la riga o l\'importo.',
                $this->euro($residuo)
            ));
        }

        return DB::transaction(function () use ($item, $data, $actor, $importo): BillablePayment {
            $pagamento = BillablePayment::query()->create([
                'tenant_id' => $item->tenant_id,
                'billable_item_id' => $item->id,
                'client_id' => $item->client_id,
                'amount' => $importo,
                'due_at' => $this->toDate($data['due_at'] ?? null),
                'received_at' => $this->toDate($data['received_at'] ?? null),
                'method' => $data['method'] ?? null,
                'reference' => $data['reference'] ?? null,
                'notes' => $data['notes'] ?? null,
                'confirmed_by' => $actor->id,
                'confirmed_at' => Carbon::now(),
            ]);

            $this->refreshStatus($item);

            return $pagamento;
        });
    }

    /**
     * Il denaro è arrivato.
     */
    public function markReceived(BillablePayment $payment, User $actor, ?Carbon $date = null): BillablePayment
    {
        $this->assertMayConfirm($actor);

        $payment->update([
            'received_at' => $date ?? Carbon::today(),
            'confirmed_by' => $actor->id,
            'confirmed_at' => Carbon::now(),
        ]);

        $item = $payment->item;

        if ($item !== null) {
            $this->refreshStatus($item);
        }

        return $payment->refresh();
    }

    public function delete(BillablePayment $payment, User $actor): void
    {
        $this->assertMayConfirm($actor);

        $item = $payment->item;

        $payment->delete();

        if ($item !== null) {
            $this->refreshStatus($item);
        }
    }

    // ------------------------------------------------------------------
    // Letture
    // ------------------------------------------------------------------

    /**
     * Quanto resta da incassare su una voce.
     */
    public function outstandingFor(BillableItem $item): float
    {
        $registrato = (float) BillablePayment::query()
            ->where('billable_item_id', $item->id)
            ->sum('amount');

        return round(max(0, (float) $item->amount - $registrato), 2);
    }

    /**
     * L'istruttoria di questo mandato risulta incassata?
     *
     * È la domanda che decide se si può iniziare a lavorare, quando il
     * vincolo è acceso. Guarda i soldi **ricevuti**, non quelli attesi: una
     * scadenza di incasso fissata non è un incasso.
     */
    public function setupFeeCollected(Mandate $mandate): bool
    {
        $voce = BillableItem::query()
            ->where('mandate_id', $mandate->id)
            ->where('kind', BillableItem::KIND_SETUP)
            ->first();

        if ($voce === null) {
            // Nessuna istruttoria dovuta: non c'è niente da incassare.
            return true;
        }

        $incassato = (float) BillablePayment::query()
            ->where('billable_item_id', $voce->id)
            ->whereNotNull('received_at')
            ->sum('amount');

        return $incassato + 0.009 >= (float) $voce->amount;
    }

    /**
     * Il quadro contabile di uno studio (o di un cliente).
     *
     * @return array<string, mixed>
     */
    public function accounting(?int $clientId = null, ?Carbon $reference = null): array
    {
        $reference ??= Carbon::today();

        $voci = BillableItem::query()
            ->when($clientId !== null, fn ($query) => $query->where('client_id', $clientId))
            ->where('status', '!=', BillableItem::STATUS_CANCELLED)
            ->with(['client:id,company_name', 'payments'])
            ->get();

        $maturato = 0.0;
        $incassato = 0.0;
        $atteso = 0.0;
        $scaduto = 0.0;
        $senzaPiano = 0.0;

        $scadenze = [];

        foreach ($voci as $voce) {
            $maturato += (float) $voce->amount;
            $registrato = 0.0;

            foreach ($voce->payments as $pagamento) {
                $registrato += (float) $pagamento->amount;

                if ($pagamento->isReceived()) {
                    $incassato += (float) $pagamento->amount;

                    continue;
                }

                $atteso += (float) $pagamento->amount;

                if ($pagamento->isOverdue($reference)) {
                    $scaduto += (float) $pagamento->amount;
                }

                $scadenze[] = [
                    'id' => $pagamento->id,
                    'item_id' => $voce->id,
                    'client_name' => $voce->client->company_name ?? '—',
                    'description' => $voce->description,
                    'amount' => (float) $pagamento->amount,
                    'amount_formatted' => $this->euro((float) $pagamento->amount),
                    'due_at' => $pagamento->due_at?->toDateString(),
                    'is_overdue' => $pagamento->isOverdue($reference),
                ];
            }

            /*
             * Maturato e mai pianificato: è il buco che si vede solo qui.
             *
             * Una voce senza nessun incasso registrato non è «da incassare fra
             * poco»: è denaro di cui nessuno si è ancora occupato, e senza
             * questa riga si confonderebbe con quello che ha una scadenza.
             */
            if ($registrato <= 0.009) {
                $senzaPiano += (float) $voce->amount;
            }
        }

        usort(
            $scadenze,
            fn (array $a, array $b): int => ($a['due_at'] ?? '9999') <=> ($b['due_at'] ?? '9999')
        );

        return [
            'accrued' => round($maturato, 2),
            'accrued_formatted' => $this->euro($maturato),
            'collected' => round($incassato, 2),
            'collected_formatted' => $this->euro($incassato),
            'expected' => round($atteso, 2),
            'expected_formatted' => $this->euro($atteso),
            'overdue' => round($scaduto, 2),
            'overdue_formatted' => $this->euro($scaduto),
            'unscheduled' => round($senzaPiano, 2),
            'unscheduled_formatted' => $this->euro($senzaPiano),
            'schedule' => array_slice($scadenze, 0, 50),

            /*
             * Si dice da dove vengono i numeri.
             *
             * «Incassato» qui significa «registrato come ricevuto in
             * piattaforma», non «visto sul conto»: senza dirlo, questa pagina
             * verrebbe usata per quadrare la banca, e non quadrerebbe mai.
             */
            'note' => 'Importi registrati in piattaforma: maturato dai mandati, incassi '
                .'confermati dal supervisore. Non è la contabilità ufficiale.',
        ];
    }

    /**
     * Chi può confermare un incasso.
     */
    public function mayConfirm(?User $user): bool
    {
        return $user?->role?->seesFullPortfolio() ?? false;
    }

    private function assertMayConfirm(User $actor): void
    {
        if (! $this->mayConfirm($actor)) {
            throw new RuntimeException(
                'Gli incassi li conferma chi vede l\'intero portafoglio: supervisore o '
                .'amministratore. Chi lavora la pratica non conferma i propri pagamenti.'
            );
        }
    }

    /**
     * Allinea lo stato della voce a quanto è stato incassato.
     */
    private function refreshStatus(BillableItem $item): void
    {
        $incassato = (float) BillablePayment::query()
            ->where('billable_item_id', $item->id)
            ->whereNotNull('received_at')
            ->sum('amount');

        $nuovo = $incassato + 0.009 >= (float) $item->amount
            ? BillableItem::STATUS_PAID
            : BillableItem::STATUS_PENDING;

        if ($item->status !== $nuovo && $item->status !== BillableItem::STATUS_CANCELLED) {
            $item->update(['status' => $nuovo]);
        }
    }

    private function toAmount(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_numeric($value)) {
            return round((float) $value, 2);
        }

        $pulito = str_replace([' ', '€'], '', (string) $value);
        $pulito = str_replace('.', '', $pulito);
        $pulito = str_replace(',', '.', $pulito);

        return is_numeric($pulito) ? round((float) $pulito, 2) : null;
    }

    private function toDate(mixed $value): ?Carbon
    {
        if (blank($value)) {
            return null;
        }

        if ($value instanceof Carbon) {
            return $value->copy()->startOfDay();
        }

        try {
            return Carbon::parse((string) $value)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    private function euro(float $value): string
    {
        return number_format($value, 2, ',', '.').' €';
    }
}
