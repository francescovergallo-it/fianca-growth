<?php

namespace App\Services\Mandates;

use App\Models\BillableItem;
use App\Models\GrantApplication;
use App\Models\Mandate;
use App\Models\User;
use App\Services\Sales\AttributionService;
use Illuminate\Support\Carbon;

/**
 * Registra cosa è maturato, quando è maturato.
 *
 * La piattaforma **non emette fatture**: l'emissione sta nell'hub FIANCA. Qui
 * si congela l'evento — mandato firmato, agevolazione concessa — con
 * l'importo calcolato sulle condizioni di **quel** mandato.
 *
 * Perché non si aspetta l'hub
 * ---------------------------
 * Senza questo registro il mandato resterebbe un documento con dei numeri che
 * nessuno usa: la success fee si ricalcolerebbe a mano mesi dopo, su un
 * listino nel frattempo cambiato, e il numero diverso non lo noterebbe
 * nessuno. Registrarla quando l'evento accade la congela con le condizioni
 * giuste, e nel frattempo è l'elenco di ciò che va fatturato a mano.
 *
 * Idempotente per costruzione
 * ---------------------------
 * Una voce per evento: rifirmare un mandato o ripassare una pratica per
 * «ammessa» non crea una seconda riga. Due fatture per lo stesso servizio se ne
 * accorge il cliente, non noi.
 *
 * L'attribuzione commerciale si scrive QUI, quando la voce nasce
 * (`AttributionService::resolveFor`): chi ha venduto e a chi conta il
 * fatturato restano sulla riga. Risolverli in lettura avrebbe fatto cambiare
 * il fatturato di un anno chiuso il giorno in cui un cliente passa a un altro
 * collega.
 *
 * La difesa sta qui, in `firstOrCreate`, e **solo in parte** a database:
 * l'indice unico su `(mandate_id, grant_application_id, kind)` ammette più
 * NULL, quindi non copre l'istruttoria, che di pratica non ne ha. Dirlo serve:
 * un indice che sembra coprire tutto fa abbassare la guardia nel codice.
 */
class BillingLedger
{
    public function __construct(
        private readonly FeeCalculator $fees,
        private readonly AttributionService $attribution,
    ) {}

    /**
     * Il mandato è stato firmato: matura l'istruttoria.
     */
    public function onMandateSigned(Mandate $mandate, ?User $actor = null): ?BillableItem
    {
        if (! $mandate->isSigned() || $mandate->setup_fee <= 0) {
            return null;
        }

        return $this->record([
            'tenant_id' => $mandate->tenant_id,
            'client_id' => $mandate->client_id,
            'mandate_id' => $mandate->id,
            'grant_application_id' => null,
            'kind' => BillableItem::KIND_SETUP,
            ...$this->attribution->resolveFor($mandate),
            'description' => sprintf('Istruttoria — mandato %s', $mandate->code),
            'amount' => (float) $mandate->setup_fee,
            'explanation' => 'Dovuta alla firma del mandato, a prescindere dall\'esito.',
            'due_at' => $mandate->signed_at?->toDateString() ?? Carbon::today()->toDateString(),
            'created_by' => $actor?->id,
        ]);
    }

    /**
     * L'agevolazione è stata concessa: matura il compenso di successo.
     *
     * Si calcola sull'**importo concesso**, non su quello richiesto: è quello
     * che il cliente incassa, ed è su quello che si è concordata la
     * percentuale.
     */
    public function onApplicationGranted(
        GrantApplication $application,
        Mandate $mandate,
        ?User $actor = null
    ): ?BillableItem {
        $concesso = (float) ($application->granted_aid_amount ?? 0);

        if ($concesso <= 0) {
            return null;
        }

        $compenso = $this->fees->successFee(
            $concesso,
            $mandate->brackets ?? [],
            (float) $mandate->success_fee_minimum,
            (string) $mandate->bracket_mode
        );

        if ($compenso['amount'] <= 0) {
            return null;
        }

        return $this->record([
            'tenant_id' => $application->tenant_id,
            'client_id' => $application->client_id,
            'mandate_id' => $mandate->id,
            'grant_application_id' => $application->id,
            'kind' => BillableItem::KIND_SUCCESS,
            ...$this->attribution->resolveFor($mandate),
            'description' => sprintf('Compenso di successo — pratica %s', $application->code),
            'amount' => (float) $compenso['amount'],
            'explanation' => $compenso['explanation'],
            'due_at' => $application->granted_at?->toDateString() ?? Carbon::today()->toDateString(),
            'created_by' => $actor?->id,
        ]);
    }

    /**
     * Quello che resta da fatturare per un cliente.
     *
     * @return array<string, mixed>
     */
    public function pendingFor(int $clientId): array
    {
        $voci = BillableItem::query()
            ->where('client_id', $clientId)
            ->pending()
            ->orderBy('due_at')
            ->get();

        return [
            'items' => $voci->map(fn (BillableItem $item): array => [
                'id' => $item->id,
                'kind' => $item->kind,
                'kind_label' => $item->kindLabel(),
                'description' => $item->description,
                'amount' => $item->amount,
                'amount_formatted' => number_format($item->amount, 2, ',', '.').' €',
                'explanation' => $item->explanation,
                'due_at' => $item->due_at?->toDateString(),
            ])->values()->all(),
            'total' => round((float) $voci->sum('amount'), 2),
            'total_formatted' => number_format((float) $voci->sum('amount'), 2, ',', '.').' €',

            /*
             * Si dice che non si fattura da qui.
             *
             * Una pagina che elenca importi «da fatturare» senza dirlo fa
             * credere che le fatture partano da sole, e il cliente non le
             * riceve mai.
             */
            'note' => 'Queste voci sono maturate ma NON sono fatture: l\'emissione '
                .'avviene fuori dalla piattaforma.',
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function record(array $data): BillableItem
    {
        /*
         * `firstOrCreate` sulla chiave dell'evento.
         *
         * È la difesa principale, non un'ottimizzazione: l'indice unico a
         * database non copre le voci senza pratica (più NULL sono ammessi), e
         * quelle sono proprio le istruttorie.
         */
        return BillableItem::query()->firstOrCreate(
            [
                'mandate_id' => $data['mandate_id'],
                'grant_application_id' => $data['grant_application_id'],
                'kind' => $data['kind'],
            ],
            $data
        );
    }
}
