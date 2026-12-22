<?php

namespace App\Services\Work;

use App\Models\Client;
use App\Models\GrantApplication;
use App\Models\User;
use App\Models\WorkItem;
use App\Models\WorkItemHandover;
use App\Models\WorkItemTemplate;
use App\Services\Grants\GrantProgramDates;
use App\Services\Mandates\CollectionService;
use App\Services\Mandates\MandateService;
use App\Services\Users\UserProvisioningService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Il lavoro di una pratica: generarlo, assegnarlo, farlo avanzare.
 *
 * Perché la pratica si rompe in pezzi
 * -----------------------------------
 * Una pratica assegnata a una persona sola è una scatola chiusa: chi la segue
 * sa cosa resta da fare e nessun altro lo sa. Se si blocca, il blocco è
 * visibile solo a chi lo subisce — e il carico dello studio resta una
 * sensazione.
 *
 * Le scadenze vanno a ritroso
 * ---------------------------
 * La cascata parte dalla **data di riferimento** — la chiusura dello
 * sportello, il protocollo — e sottrae i giorni di ciascuna attività. È
 * l'unico verso in cui le date di un'istruttoria hanno senso: nessuno decide
 * quando iniziare, si decide entro quando bisogna aver finito.
 *
 * Una scadenza **forzata a mano non si ricalcola**: ricalcolare una data che
 * qualcuno ha scelto apposta è il modo più rapido per far ignorare le date.
 */
class WorkItemService
{
    public function __construct(
        private readonly GrantProgramDates $dates,
        private readonly MandateService $mandates,
        private readonly CollectionService $collections,
        private readonly UserProvisioningService $provisioning,
        private readonly WorkAssignmentAlerts $assignmentAlerts,
    ) {}

    /**
     * Si puo' iniziare a lavorare questa pratica?
     *
     * Il brief del committente e' esplicito: l'istruttoria parte **a
     * pagamento ricevuto**, non all'emissione della fattura. La differenza
     * non e' formale - fra le due cose passano settimane, e sono settimane di
     * lavoro fatto su una promessa.
     *
     * Dietro un interruttore perche' le pratiche gia' in corso non hanno
     * incassi registrati in piattaforma: acceso su un archivio esistente
     * bloccherebbe tutto il lavoro in essere.
     *
     * @return array{allowed: bool, reason: string|null}
     */
    public function readiness(GrantApplication $application): array
    {
        if (! (bool) config('fianca.work.requires_paid_setup', false)) {
            return ['allowed' => true, 'reason' => null];
        }

        $mandato = $this->mandates->coveringMandate($application);

        if ($mandato === null) {
            return [
                'allowed' => false,
                'reason' => 'Manca un mandato firmato e valido: senza, non c\'e\' nemmeno '
                    .'un\'istruttoria da incassare.',
            ];
        }

        if (! $this->collections->setupFeeCollected($mandato)) {
            return [
                'allowed' => false,
                'reason' => 'L\'istruttoria del mandato '.$mandato->code.' non risulta incassata. '
                    .'L\'incasso lo conferma il supervisore.',
            ];
        }

        return ['allowed' => true, 'reason' => null];
    }

    /**
     * Genera le attività di una pratica dai modelli.
     *
     * Non duplica: le attività già presenti restano com'è. Rigenerare non
     * deve poter cancellare il lavoro fatto, e un doppione di «controllo
     * documenti» non si distingue dall'originale finché qualcuno non ne chiude
     * uno a caso.
     *
     * @return Collection<int, WorkItem>
     */
    public function generate(GrantApplication $application, User $actor, ?Carbon $reference = null): Collection
    {
        $prontezza = $this->readiness($application);

        if (! $prontezza['allowed']) {
            throw new RuntimeException((string) $prontezza['reason']);
        }

        $modelli = $this->templatesFor($application);

        if ($modelli->isEmpty()) {
            throw new RuntimeException(
                'Nessun modello di attività per questo bando né per lo studio: '
                .'configurane uno, oppure aggiungi le attività a mano.'
            );
        }

        $riferimento = $reference ?? $this->dates->referenceFor($application);

        $esistenti = WorkItem::query()
            ->where('grant_application_id', $application->id)
            ->pluck('work_item_template_id')
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->all();

        $create = collect();

        DB::transaction(function () use ($modelli, $application, $actor, $riferimento, $esistenti, $create): void {
            foreach ($modelli as $modello) {
                if (in_array((int) $modello->id, $esistenti, true)) {
                    continue;
                }

                $scadenza = $this->dueFrom($riferimento, $modello->days_before_reference);

                $create->push(WorkItem::query()->create([
                    'tenant_id' => $application->tenant_id ?? 'default',
                    'client_id' => $application->client_id,
                    'grant_application_id' => $application->id,
                    'work_item_template_id' => $modello->id,
                    'title' => $modello->title,
                    'description' => $modello->description,
                    'category' => $modello->category,
                    'weight' => $modello->weight,
                    'status' => WorkItem::STATUS_TODO,
                    // Un'attività non nasce già in ritardo: se il giorno
                    // calcolato è passato, la data la decide chi la segue.
                    'due_at' => $this->isPast($scadenza) ? null : $scadenza,
                    'due_source' => WorkItem::DUE_DERIVED,
                    'sort_order' => $modello->sort_order,
                    'created_by' => $actor->id,
                ]));
            }
        });

        return $create;
    }

    /**
     * Ricalcola le scadenze derivate dopo che la data di riferimento è
     * cambiata.
     *
     * Tocca **solo** quelle derivate: chi ha forzato una data l'ha fatto
     * sapendo qualcosa che il calcolo non sa.
     *
     * @return int quante ne ha spostate
     */
    public function recalculateDueDates(GrantApplication $application, ?Carbon $reference = null): int
    {
        $riferimento = $reference ?? $this->dates->referenceFor($application);

        if ($riferimento === null) {
            return 0;
        }

        $spostate = 0;

        $items = WorkItem::query()
            ->where('grant_application_id', $application->id)
            ->where('due_source', WorkItem::DUE_DERIVED)
            ->with('template')
            ->get();

        foreach ($items as $item) {
            $giorni = $item->template?->days_before_reference;

            if ($giorni === null) {
                continue;
            }

            $nuova = $this->dueFrom($riferimento, $giorni);

            // Nata senza scadenza perché il giorno era passato: resta così
            // finché il calcolo non dà una data ancora utile.
            if ($item->due_at === null && $this->isPast($nuova)) {
                continue;
            }

            if ($nuova !== null && (string) $item->due_at?->toDateString() !== $nuova->toDateString()) {
                $item->update(['due_at' => $nuova]);
                $spostate++;
            }
        }

        return $spostate;
    }

    /**
     * Scadenza decisa a mano: da qui in poi il ricalcolo non la tocca, nemmeno
     * quando la si toglie.
     */
    public function reschedule(WorkItem $item, ?Carbon $dueAt): void
    {
        $item->update(['due_at' => $dueAt, 'due_source' => WorkItem::DUE_MANUAL]);
    }

    // ------------------------------------------------------------------
    // Assegnazione
    // ------------------------------------------------------------------

    /**
     * Assegna un'attività, registrando il passaggio di consegna.
     */
    public function assign(WorkItem $item, ?User $assignee, User $actor, ?string $reason = null): WorkItemAssignmentResult
    {
        $precedente = $item->assigned_to;

        $client = $item->application?->client;

        $this->assertAssignable($assignee, $client);

        $accessGranted = false;

        DB::transaction(function () use ($item, $assignee, $actor, $reason, $precedente, $client, &$accessGranted): void {
            $item->update([
                'assigned_to' => $assignee?->id,
                'assigned_at' => $assignee === null ? null : Carbon::now(),
                'assigned_by' => $actor->id,
            ]);

            /*
             * Il passaggio si registra solo se cambia davvero qualcosa.
             *
             * Riassegnare alla stessa persona non è un passaggio di consegna,
             * e scriverlo riempirebbe lo storico di righe che non raccontano
             * niente - rendendo invisibili quelle che contano.
             */
            if ((int) $precedente !== ($assignee === null ? 0 : $assignee->id)) {
                WorkItemHandover::query()->create([
                    'work_item_id' => $item->id,
                    'from_user_id' => $precedente,
                    'to_user_id' => $assignee?->id,
                    'performed_by' => $actor->id,
                    'reason' => $reason,
                ]);
            }

            /*
             * Chi riceve il lavoro deve vederlo. Un operatore vede solo i
             * clienti assegnati: senza questo, l'attività finirebbe nelle sue
             * mani su un cliente e una pratica che non può aprire.
             *
             * Al passaggio di consegna NON si toglie l'accesso a chi l'aveva:
             * potrebbe averne altre ragioni (altre pratiche, un'assegnazione
             * messa a mano), e toglierlo di nascosto è peggio del lasciarlo.
             * Lo revoca l'amministratore quando decide.
             */
            if ($assignee !== null && $client !== null) {
                $accessGranted = $this->provisioning->grantClientAccess($assignee, $client, $actor);
            }
        });

        /*
         * Gli avvisi di lavoro si allineano FUORI dalla transazione: un
         * problema nello scrivere un avviso non deve disfare l'assegnazione.
         * Chi riceve l'attività ottiene (o aggiorna) il suo filo; chi la
         * aveva, se non gli resta nulla sulla pratica, lo perde.
         */
        $application = $item->application;

        if ($application !== null) {
            $this->assignmentAlerts->sync($application, $assignee, $actor);

            if ((int) $precedente !== ($assignee === null ? 0 : (int) $assignee->id) && $precedente !== null) {
                $this->assignmentAlerts->sync($application, User::query()->find($precedente), $actor);
            }
        }

        return new WorkItemAssignmentResult($item->refresh(), $accessGranted);
    }

    // ------------------------------------------------------------------
    // Avanzamento
    // ------------------------------------------------------------------

    public function start(WorkItem $item, User $actor): WorkItem
    {
        $item->update([
            'status' => WorkItem::STATUS_IN_PROGRESS,
            'started_at' => $item->started_at ?? Carbon::now(),
            'blocked_reason' => null,
            'assigned_to' => $item->assigned_to ?? $actor->id,
        ]);

        return $item->refresh();
    }

    /**
     * Ferma l'attività dicendo **perché**.
     *
     * La motivazione è obbligatoria: un'attività bloccata senza motivo e una
     * lenta si somigliano, e il supervisore se ne accorge alla scadenza.
     */
    public function block(WorkItem $item, User $actor, string $reason): WorkItem
    {
        if (trim($reason) === '') {
            throw new RuntimeException('Indica perché è bloccata: senza, nessuno sa cosa sbloccare.');
        }

        $item->update([
            'status' => WorkItem::STATUS_BLOCKED,
            'blocked_reason' => $reason,
        ]);

        return $item->refresh();
    }

    public function complete(WorkItem $item, User $actor): WorkItem
    {
        $item->update([
            'status' => WorkItem::STATUS_DONE,
            'completed_at' => Carbon::now(),
            'completed_by' => $actor->id,
            'blocked_reason' => null,
        ]);

        // Finita questa, a chi la seguiva potrebbe non restare più nulla sulla
        // pratica: il filo si chiude da sé.
        $application = $item->application;

        if ($application !== null && $item->assigned_to !== null) {
            $this->assignmentAlerts->sync($application, User::query()->find($item->assigned_to), $actor);
        }

        return $item->refresh();
    }

    /**
     * Il controllo del supervisore.
     *
     * Chi ha eseguito non verifica il proprio lavoro: è il punto del
     * controllo. Il vincolo è qui e non solo nell'interfaccia, perché un
     * controllo che si aggira con una richiesta a mano non è un controllo.
     */
    public function verify(WorkItem $item, User $actor, ?string $note = null): WorkItem
    {
        if (! $item->isDone()) {
            throw new RuntimeException('Si verifica un\'attività conclusa: questa è '.$item->statusLabel().'.');
        }

        if ((int) $item->completed_by === (int) $actor->id) {
            throw new RuntimeException(
                'Non si verifica il proprio lavoro: la verifica serve a far guardare '
                .'il risultato da occhi diversi.'
            );
        }

        $item->update([
            'verified_at' => Carbon::now(),
            'verified_by' => $actor->id,
            'verification_note' => $note,
        ]);

        return $item->refresh();
    }

    /**
     * Chi può ricevere un'attività.
     *
     * Un solo punto per assign() e createManual(): si assegna solo a chi può
     * scrivere, e mai a una persona di un altro studio — l'accesso al cliente
     * non glielo potremmo dare (grantClientAccess lo nega fra tenant diversi) e
     * resterebbe con un'attività che non può aprire. Meglio rifiutare che
     * accettare a metà.
     */
    private function assertAssignable(?User $assignee, ?Client $client): void
    {
        if ($assignee === null) {
            return;
        }

        if (! $assignee->canWrite()) {
            throw new RuntimeException(
                'Si assegna solo a chi può lavorare sui dati dei clienti: un visualizzatore '
                .'non potrebbe completare l\'attività.'
            );
        }

        if ($client !== null && $assignee->tenant_id !== $client->tenant_id) {
            throw new RuntimeException(
                'Non si assegna un\'attività a una persona di un altro studio.'
            );
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createManual(GrantApplication $application, array $data, User $actor): WorkItem
    {
        $scadenza = filled($data['due_at'] ?? null) ? Carbon::parse((string) $data['due_at']) : null;

        // L'incaricato si risolve e si valida PRIMA di creare: un id di un
        // altro studio (User è filtrato per studio, quindi find torna null)
        // farebbe nascere l'attività assegnata e senza accesso. Stesso rifiuto
        // di assign().
        $assignee = null;

        if (filled($data['assigned_to'] ?? null)) {
            $assignee = User::query()->find($data['assigned_to']);

            if ($assignee === null) {
                throw new RuntimeException('La persona indicata non è valida.');
            }

            $this->assertAssignable($assignee, $application->client);
        }

        $item = WorkItem::query()->create([
            'tenant_id' => $application->tenant_id ?? 'default',
            'client_id' => $application->client_id,
            'grant_application_id' => $application->id,
            'title' => trim((string) $data['title']),
            'description' => $data['description'] ?? null,
            'category' => $data['category'] ?? 'istruttoria',
            'weight' => (int) ($data['weight'] ?? 1),
            'status' => WorkItem::STATUS_TODO,
            'due_at' => $scadenza,

            // Scritta a mano: la cascata non la tocca.
            'due_source' => $scadenza === null ? WorkItem::DUE_DERIVED : WorkItem::DUE_MANUAL,

            'assigned_to' => $assignee?->id,
            'assigned_at' => $assignee === null ? null : Carbon::now(),
            'assigned_by' => $assignee === null ? null : $actor->id,
            'sort_order' => (int) ($data['sort_order'] ?? 99),
            'notes' => $data['notes'] ?? null,
            'created_by' => $actor->id,
        ]);

        // Un'attività creata già con un incaricato è un'assegnazione come
        // un'altra: chi la riceve deve vedere il cliente (stesso motivo di
        // assign()) e ricevere il suo filo di avvisi.
        if ($assignee !== null && $application->client !== null) {
            $this->provisioning->grantClientAccess($assignee, $application->client, $actor);
            $this->assignmentAlerts->sync($application, $assignee, $actor);
        }

        return $item;
    }

    /**
     * I modelli applicabili: quelli del bando, altrimenti quelli generici.
     *
     * @return Collection<int, WorkItemTemplate>
     */
    public function templatesFor(GrantApplication $application): Collection
    {
        $delBando = WorkItemTemplate::query()
            ->where('is_active', true)
            ->where('grant_program_id', $application->grant_program_id)
            ->orderBy('sort_order')
            ->get();

        if ($delBando->isNotEmpty()) {
            return $delBando;
        }

        return WorkItemTemplate::query()
            ->where('is_active', true)
            ->whereNull('grant_program_id')
            ->orderBy('sort_order')
            ->get();
    }

    private function isPast(?Carbon $date): bool
    {
        return $date !== null && $date->lt(Carbon::today());
    }

    private function dueFrom(?Carbon $reference, int $daysBefore): ?Carbon
    {
        if ($reference === null) {
            return null;
        }

        return $reference->copy()->subDays($daysBefore)->startOfDay();
    }
}
