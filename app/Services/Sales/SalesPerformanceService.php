<?php

namespace App\Services\Sales;

use App\Models\BillableItem;
use App\Models\BillablePayment;
use App\Models\SalesTarget;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Fatturato per persona, e confronto con gli obiettivi.
 *
 * Due numeri, sempre entrambi
 * ---------------------------
 * **Maturato**: le voci da fatturare nate nell'anno, attribuite a quella
 * persona. **Incassato**: i pagamenti ricevuti nell'anno sulle voci
 * attribuite a lei. Si mostrano affiancati perché misurano due cose diverse, e
 * sceglierne uno solo avrebbe risposto a metà: chi vende bene e incassa male e
 * chi incassa bene e vende poco si somigliano soltanto se si guarda un numero
 * alla volta.
 *
 * L'obiettivo si confronta con quello dichiarato nella sua `measure`.
 *
 * Le date che contano
 * -------------------
 * Il maturato si conta sulla data in cui la voce è nata, non sulla scadenza:
 * una success fee maturata a dicembre con scadenza a gennaio è fatturato
 * dell'anno in cui è stata guadagnata. L'incassato si conta su `received_at`,
 * il giorno in cui il denaro è arrivato — l'unica data che la banca conferma.
 *
 * Quello che non si vede qui
 * --------------------------
 * Il fatturato **senza attribuzione** non sparisce: ha una riga sua. Senza,
 * la somma delle performance sarebbe più bassa del conto economico e nessuno
 * saprebbe perché.
 */
class SalesPerformanceService
{
    /**
     * Il quadro di un anno: per persona, più i senza-padrone e i totali.
     *
     * @return array<string, mixed>
     */
    public function overview(int $year, ?Carbon $reference = null): array
    {
        $oggi = $reference ?? Carbon::today();

        $maturato = $this->accruedByUser($year);
        $incassato = $this->collectedByUser($year);

        $obiettivi = SalesTarget::query()
            ->where('year', $year)
            ->with('user:id,name')
            ->get()
            ->keyBy(fn (SalesTarget $t): string => ($t->user_id ?? 0).':'.$t->measure);

        $ids = array_values(array_filter(array_unique(array_merge(
            array_keys($maturato),
            array_keys($incassato),
            $obiettivi->pluck('user_id')->filter()->map(fn ($id): int => (int) $id)->all()
        ))));

        $persone = User::query()
            ->whereIn('id', $ids)
            ->orderBy('name')
            ->get(['id', 'name']);

        $righe = [];

        foreach ($persone as $persona) {
            $righe[] = $this->row(
                (int) $persona->id,
                (string) $persona->name,
                (float) ($maturato[$persona->id] ?? 0),
                (float) ($incassato[$persona->id] ?? 0),
                $obiettivi,
                $oggi
            );
        }

        usort($righe, fn (array $a, array $b): int => $b['accrued'] <=> $a['accrued']);

        return [
            'year' => $year,
            'people' => $righe,

            /*
             * Il fatturato senza attribuzione, dichiarato.
             *
             * È la differenza fra la somma delle performance e il conto
             * economico: taciuta, fa sembrare che manchino dei soldi.
             */
            'unattributed' => [
                'accrued' => round((float) ($maturato[0] ?? 0), 2),
                'collected' => round((float) ($incassato[0] ?? 0), 2),
            ],

            'totals' => $this->row(
                null,
                'Studio',
                (float) array_sum($maturato),
                (float) array_sum($incassato),
                $obiettivi,
                $oggi
            ),

            'note' => 'Maturato: voci nate nell\'anno. Incassato: denaro ricevuto nell\'anno, '
                .'anche su voci di anni precedenti. I due numeri non devono quadrare fra loro.',
        ];
    }

    /**
     * Una riga del quadro, con l'obiettivo se c'è.
     *
     * @param  Collection<string, SalesTarget>  $obiettivi
     * @return array<string, mixed>
     */
    private function row(
        ?int $userId,
        string $name,
        float $accrued,
        float $collected,
        Collection $obiettivi,
        Carbon $oggi,
    ): array {
        $riga = [
            'user_id' => $userId,
            'name' => $name,
            'accrued' => round($accrued, 2),
            'collected' => round($collected, 2),
            'target' => null,
        ];

        foreach ([SalesTarget::MEASURE_ACCRUED, SalesTarget::MEASURE_COLLECTED] as $misura) {
            $obiettivo = $obiettivi->get(($userId ?? 0).':'.$misura);

            if ($obiettivo === null) {
                continue;
            }

            $fatto = $misura === SalesTarget::MEASURE_ACCRUED ? $accrued : $collected;
            $atteso = $obiettivo->expectedByNow($oggi);

            $riga['target'] = [
                'measure' => $misura,
                'measure_label' => $obiettivo->measureLabel(),
                'amount' => round((float) $obiettivo->amount, 2),
                'done' => round($fatto, 2),

                'percent' => $obiettivo->amount > 0
                    ? round($fatto / (float) $obiettivo->amount * 100, 1)
                    : null,

                /*
                 * «Dove dovrei essere oggi», solo se le tappe esistono.
                 *
                 * Senza tappe non si inventa una proporzione sul tempo
                 * passato: su un anno in cui i bandi aprono a settembre,
                 * «siamo a maggio quindi dovresti essere al 42%» è un numero
                 * preciso che non significa niente — e detto così verrebbe
                 * creduto.
                 */
                'expected_by_now' => $atteso,
                'behind_by' => $atteso === null ? null : round(max(0, $atteso - $fatto), 2),
                'on_track' => $atteso === null ? null : $fatto + 0.009 >= $atteso,

                'milestones' => $obiettivo->cumulativeMilestones(),

                /*
                 * Le tappe che non sommano al totale si dichiarano.
                 *
                 * Non è un errore — un anno stagionale ha trimestri
                 * diversissimi — ma chi legge «obiettivo 100.000» e vede tappe
                 * che arrivano a 80.000 deve saperlo, altrimenti crede che una
                 * delle due cifre sia sbagliata.
                 */
                'milestones_mismatch' => $this->milestonesMismatch($obiettivo),
            ];

            break;
        }

        return $riga;
    }

    private function milestonesMismatch(SalesTarget $target): ?float
    {
        $cumulato = $target->cumulativeMilestones();
        $finale = $cumulato[4];

        if ($finale === null) {
            return null;
        }

        $scarto = round((float) $target->amount - $finale, 2);

        return abs($scarto) < 1.0 ? null : $scarto;
    }

    /**
     * Maturato per persona: chiave 0 = senza attribuzione.
     *
     * @return array<int, float>
     */
    private function accruedByUser(int $year): array
    {
        $righe = BillableItem::query()
            ->where('status', '!=', BillableItem::STATUS_CANCELLED)
            ->whereYear('created_at', $year)
            ->get(['credited_to', 'amount']);

        $totali = [];

        foreach ($righe as $riga) {
            $chiave = (int) ($riga->credited_to ?? 0);
            $totali[$chiave] = ($totali[$chiave] ?? 0) + (float) $riga->amount;
        }

        return $totali;
    }

    /**
     * Incassato per persona, sull'anno in cui il denaro è arrivato.
     *
     * @return array<int, float>
     */
    private function collectedByUser(int $year): array
    {
        $righe = BillablePayment::query()
            ->whereNotNull('received_at')
            ->whereYear('received_at', $year)
            ->with('item:id,credited_to')
            ->get();

        $totali = [];

        foreach ($righe as $riga) {
            $chiave = (int) ($riga->item->credited_to ?? 0);
            $totali[$chiave] = ($totali[$chiave] ?? 0) + (float) $riga->amount;
        }

        return $totali;
    }

    /**
     * Crea o aggiorna un obiettivo.
     *
     * @param  array<string, mixed>  $data
     */
    public function setTarget(array $data, User $actor, ?User $person = null): SalesTarget
    {
        if (! ($actor->role?->seesFullPortfolio() ?? false)) {
            throw new RuntimeException(
                'Gli obiettivi li fissa chi vede l\'intero portafoglio: supervisore o '
                .'amministratore. Non si fissa il proprio.'
            );
        }

        $misura = (string) ($data['measure'] ?? SalesTarget::MEASURE_ACCRUED);

        if (! array_key_exists($misura, SalesTarget::MEASURE_LABELS)) {
            throw new RuntimeException('Misura dell\'obiettivo non riconosciuta.');
        }

        $importo = (float) ($data['amount'] ?? 0);

        if ($importo <= 0) {
            throw new RuntimeException('Un obiettivo a zero non è un obiettivo.');
        }

        /*
         * Una riga per persona, anno e misura.
         *
         * `updateOrCreate` e non `create`: due obiettivi sullo stesso anno
         * mostrerebbero due percentuali di avanzamento diverse senza che si
         * capisca quale vale. A database il vincolo non copre l'obiettivo
         * dello studio, dove `user_id` è nullo e MariaDB ammette più NULL.
         */
        return SalesTarget::query()->updateOrCreate(
            [
                'user_id' => $person?->id,
                'year' => (int) $data['year'],
                'measure' => $misura,
            ],
            [
                'tenant_id' => (string) config('fianca.default_tenant', 'default'),
                'amount' => $importo,
                'q1_amount' => $this->optional($data['q1_amount'] ?? null),
                'q2_amount' => $this->optional($data['q2_amount'] ?? null),
                'q3_amount' => $this->optional($data['q3_amount'] ?? null),
                'q4_amount' => $this->optional($data['q4_amount'] ?? null),
                'notes' => $data['notes'] ?? null,
                'created_by' => $actor->id,
            ]
        );
    }

    private function optional(mixed $valore): ?float
    {
        if ($valore === null || $valore === '') {
            return null;
        }

        return round((float) $valore, 2);
    }
}
