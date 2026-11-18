<?php

namespace App\Services\Mandates;

use App\Models\Client;
use App\Models\FeeBracket;
use App\Models\FeeSchedule;
use App\Models\GrantApplication;
use App\Models\Mandate;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Il mandato: nasce dal listino, si firma, e da quel momento copre le pratiche.
 *
 * Le condizioni si congelano
 * --------------------------
 * Alla creazione il mandato **copia** dentro di sé le condizioni del listino,
 * scaglioni compresi. Se le leggesse dal listino a ogni calcolo, ritoccare un
 * listino cambierebbe retroattivamente quanto deve un cliente che ha firmato
 * un anno fa — e la differenza si scoprirebbe in sede di contestazione, cioè
 * quando non si può più sistemare.
 *
 * Firmato non vuol dire valido per sempre
 * ---------------------------------------
 * Un mandato scaduto resta firmato ma non copre più niente, e un mandato
 * singolo copre un bando solo. `Mandate::isActiveOn()` e `covers()` tengono
 * separate le due domande: usarne una sola farebbe lavorare su pratiche
 * scoperte.
 */
class MandateService
{
    public function __construct(
        private readonly FeeCalculator $fees,
        private readonly BillingLedger $billing,
    ) {}

    /**
     * Crea un mandato partendo dal listino applicabile.
     *
     * @param  array<string, mixed>  $data
     */
    public function create(Client $client, array $data, User $actor): Mandate
    {
        $programId = $data['grant_program_id'] ?? null;
        $scope = $data['scope'] ?? Mandate::SCOPE_FRAMEWORK;

        /*
         * Un mandato singolo senza bando non copre niente.
         *
         * Lasciarlo passare creerebbe un documento che sembra valido e non
         * sblocca nessuna pratica: il tipo di errore che si scopre il giorno
         * della presentazione.
         */
        if ($scope === Mandate::SCOPE_SINGLE && blank($programId)) {
            throw new RuntimeException(
                'Un mandato per singola misura deve indicare il bando: senza, non copre nessuna pratica.'
            );
        }

        $listino = $this->scheduleFor($client, $programId !== null ? (int) $programId : null);

        return DB::transaction(function () use ($client, $data, $actor, $programId, $scope, $listino): Mandate {
            $mandate = new Mandate([
                'tenant_id' => $client->tenant_id ?? 'default',
                'client_id' => $client->id,
                'code' => Mandate::nextCode(),
                'scope' => $scope,
                'grant_program_id' => $programId,
                'status' => Mandate::STATUS_DRAFT,
                'valid_from' => $data['valid_from'] ?? Carbon::today(),
                'valid_until' => $data['valid_until'] ?? null,
                'conditions_note' => $data['conditions_note'] ?? null,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);

            $this->applyConditions($mandate, $listino, $data);

            $mandate->save();

            return $mandate->refresh();
        });
    }

    /**
     * Aggiorna le condizioni economiche di una bozza.
     *
     * Solo in bozza: le condizioni di un mandato già mandato al cliente non si
     * cambiano sotto il naso di chi lo sta leggendo, e quelle di uno firmato
     * sono un contratto.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateConditions(Mandate $mandate, array $data, User $actor): Mandate
    {
        if ($mandate->status !== Mandate::STATUS_DRAFT) {
            throw new RuntimeException(
                'Le condizioni si modificano solo in bozza. Per cambiarle dopo l\'invio, '
                .'annulla questo mandato e creane uno nuovo: così resta traccia di entrambe le versioni.'
            );
        }

        $listino = $mandate->feeSchedule;

        $this->applyConditions($mandate, $listino, $data);

        $mandate->updated_by = $actor->id;
        $mandate->conditions_note = $data['conditions_note'] ?? $mandate->conditions_note;
        $mandate->save();

        return $mandate->refresh();
    }

    public function markSent(Mandate $mandate, User $actor): Mandate
    {
        if ($mandate->status !== Mandate::STATUS_DRAFT) {
            throw new RuntimeException('Solo una bozza si può inviare.');
        }

        $mandate->update([
            'status' => Mandate::STATUS_SENT,
            'sent_at' => Carbon::now(),
            'updated_by' => $actor->id,
        ]);

        return $mandate->refresh();
    }

    /**
     * Firmato.
     *
     * @param  array<string, mixed>  $data
     */
    public function sign(Mandate $mandate, array $data, User $actor): Mandate
    {
        if (in_array($mandate->status, [Mandate::STATUS_SIGNED, Mandate::STATUS_CANCELLED], true)) {
            throw new RuntimeException('Questo mandato non si può firmare: è già '.$mandate->statusLabel().'.');
        }

        /*
         * La data di firma non si inventa.
         *
         * È la data da cui il mandato copre le pratiche e da cui decorre la
         * fatturazione dell'istruttoria: metterci «oggi» quando il cliente ha
         * firmato la settimana scorsa sposta entrambe le cose.
         */
        $firma = filled($data['signed_at'] ?? null)
            ? Carbon::parse((string) $data['signed_at'])
            : Carbon::now();

        $mandate->update([
            'status' => Mandate::STATUS_SIGNED,
            'signed_at' => $firma,
            'signed_by_name' => $data['signed_by_name'] ?? null,
            'signature_method' => $data['signature_method'] ?? Mandate::SIGNATURE_PAPER,
            'document_id' => $data['document_id'] ?? $mandate->document_id,
            'valid_from' => $mandate->valid_from ?? $firma->copy()->startOfDay(),
            'updated_by' => $actor->id,
        ]);

        $mandate->refresh();

        /*
         * L'istruttoria matura qui.
         *
         * Non si emette nessuna fattura - quella sta nell'hub - ma l'importo
         * si congela adesso, con le condizioni di questo mandato. Calcolarlo
         * mesi dopo su un listino cambiato darebbe un numero diverso che
         * nessuno riconosce.
         */
        $this->billing->onMandateSigned($mandate, $actor);

        return $mandate;
    }

    public function decline(Mandate $mandate, User $actor, ?string $reason = null): Mandate
    {
        $mandate->update([
            'status' => Mandate::STATUS_DECLINED,
            'resolution_note' => $reason,
            'updated_by' => $actor->id,
        ]);

        return $mandate->refresh();
    }

    public function cancel(Mandate $mandate, User $actor, ?string $reason = null): Mandate
    {
        $mandate->update([
            'status' => Mandate::STATUS_CANCELLED,
            'resolution_note' => $reason,
            'updated_by' => $actor->id,
        ]);

        return $mandate->refresh();
    }

    // ------------------------------------------------------------------
    // Copertura
    // ------------------------------------------------------------------

    /**
     * Il mandato attivo che copre questa pratica, se c'è.
     *
     * Cerca prima quello già collegato: se una pratica è stata agganciata a un
     * mandato preciso, è quello che conta anche se nel frattempo ne esistono
     * altri. Cambiare mandato a una pratica in corso è una decisione, non un
     * effetto collaterale di una query ordinata per data.
     */
    public function coveringMandate(GrantApplication $application, ?Carbon $date = null): ?Mandate
    {
        if ($application->mandate_id !== null) {
            $collegato = Mandate::query()->find($application->mandate_id);

            if ($collegato !== null && $collegato->isActiveOn($date)) {
                return $collegato;
            }

            return null;
        }

        return Mandate::query()
            ->where('client_id', $application->client_id)
            ->signed()
            ->get()
            ->first(fn (Mandate $mandate): bool => $mandate->isActiveOn($date)
                && $mandate->covers($application->grant_program_id));
    }

    /**
     * Collega la pratica al mandato che la copre.
     *
     * Serve a congelare il legame: da qui in poi la pratica fa riferimento a
     * quelle condizioni, anche se il cliente firmerà altri mandati.
     */
    public function attach(GrantApplication $application, Mandate $mandate): GrantApplication
    {
        if ((int) $mandate->client_id !== (int) $application->client_id) {
            throw new RuntimeException('Il mandato è di un\'altra azienda.');
        }

        if (! $mandate->covers($application->grant_program_id)) {
            throw new RuntimeException(
                'Questo mandato non copre il bando della pratica: è un mandato per una singola misura diversa.'
            );
        }

        $application->update(['mandate_id' => $mandate->id]);

        return $application->refresh();
    }

    // ------------------------------------------------------------------
    // Listino
    // ------------------------------------------------------------------

    /**
     * Il listino applicabile: quello del bando, altrimenti il predefinito.
     *
     * Restituisce null quando non ce n'è nessuno: il mandato si crea lo
     * stesso, con le condizioni a zero e da compilare a mano. Bloccare la
     * creazione costringerebbe a configurare un listino nel momento meno
     * adatto — davanti al cliente.
     */
    public function scheduleFor(Client $client, ?int $programId): ?FeeSchedule
    {
        $query = FeeSchedule::query()->where('is_active', true)->with('brackets');

        if ($programId !== null) {
            $delBando = (clone $query)->where('grant_program_id', $programId)->first();

            if ($delBando !== null) {
                return $delBando;
            }
        }

        return $query->whereNull('grant_program_id')->first();
    }

    /**
     * Il quadro economico di un mandato, con la spiegazione dei conti.
     *
     * @return array<string, mixed>
     */
    public function economics(Mandate $mandate, ?float $grantedAmount = null): array
    {
        return $this->fees->forMandate($mandate, $grantedAmount ?? 0.0);
    }

    /**
     * Copia le condizioni dal listino, lasciando sovrascrivere quelle
     * concordate in appuntamento.
     *
     * @param  array<string, mixed>  $data
     */
    private function applyConditions(Mandate $mandate, ?FeeSchedule $schedule, array $data): void
    {
        $mandate->fee_schedule_id = $schedule?->id;

        $mandate->setup_fee = array_key_exists('setup_fee', $data) && $data['setup_fee'] !== null
            ? (float) $data['setup_fee']
            : (float) ($schedule->setup_fee ?? 0);

        $mandate->success_fee_minimum = array_key_exists('success_fee_minimum', $data) && $data['success_fee_minimum'] !== null
            ? (float) $data['success_fee_minimum']
            : (float) ($schedule->success_fee_minimum ?? 0);

        $mandate->bracket_mode = $data['bracket_mode']
            ?? $schedule->bracket_mode
            ?? FeeSchedule::MODE_ON_TOTAL;

        $mandate->reporting_included = array_key_exists('reporting_included', $data)
            ? $data['reporting_included']
            : ($schedule->reporting_included ?? null);

        $mandate->reporting_fee = array_key_exists('reporting_fee', $data)
            ? $data['reporting_fee']
            : ($schedule->reporting_fee ?? null);

        /*
         * Gli scaglioni si copiano, non si collegano.
         *
         * È la stessa ragione del resto: un listino ritoccato non deve
         * cambiare un contratto già firmato.
         */
        $mandate->brackets = array_key_exists('brackets', $data) && is_array($data['brackets'])
            ? $this->normalizeBrackets($data['brackets'])
            : $this->bracketsFrom($schedule);
    }

    /**
     * @return array<int, array<string, float|null>>
     */
    private function bracketsFrom(?FeeSchedule $schedule): array
    {
        if ($schedule === null) {
            return [];
        }

        return $schedule->brackets
            ->map(fn (FeeBracket $bracket): array => [
                'from' => (float) $bracket->from_amount,
                'to' => $bracket->to_amount === null ? null : (float) $bracket->to_amount,
                'percent' => (float) $bracket->percent,
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $brackets
     * @return array<int, array<string, float|null>>
     */
    private function normalizeBrackets(array $brackets): array
    {
        $puliti = [];

        foreach ($brackets as $bracket) {
            $percentuale = $bracket['percent'] ?? null;

            if (! is_numeric($percentuale)) {
                continue;
            }

            $puliti[] = [
                'from' => (float) ($bracket['from'] ?? 0),
                'to' => blank($bracket['to'] ?? null) ? null : (float) $bracket['to'],
                'percent' => (float) $percentuale,
            ];
        }

        usort($puliti, fn (array $a, array $b): int => $a['from'] <=> $b['from']);

        return $puliti;
    }
}
