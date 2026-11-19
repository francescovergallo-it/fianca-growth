<?php

namespace App\Services\Work;

use App\Enums\UserRole;
use App\Models\GrantApplication;
use App\Models\User;
use App\Models\WorkItem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Chi è pieno, chi ha già fatto questo lavoro, e a chi conviene darlo.
 *
 * Il carico in punti, non in pratiche
 * -----------------------------------
 * «Otto pratiche» non dice niente: possono essere due settimane o due mesi. La
 * somma dei pesi delle attività aperte sì, e rapportata alla capacità
 * settimanale diventa una percentuale leggibile.
 *
 * La percentuale c'è solo se la capacità è stata dichiarata: inventare una
 * capacità predefinita produrrebbe percentuali precise e sbagliate, e una
 * percentuale sbagliata sul carico di una persona non è un dettaglio tecnico,
 * è una conversazione difficile.
 *
 * L'esperienza si misura sul fatto, non sul dichiarato
 * ----------------------------------------------------
 * Quante attività di **quel bando** una persona ha già portato a termine. Non
 * un profilo da compilare — che nessuno aggiorna — ma il conto di quello che
 * è successo.
 *
 * Il suggerimento resta un suggerimento
 * -------------------------------------
 * Questo servizio non assegna niente. Propone un ordine e dice perché; chi
 * distribuisce il lavoro sa cose che il conteggio non sa — ferie, un cliente
 * difficile, una persona che sta imparando.
 */
class WorkloadService
{
    /**
     * Il carico di tutti gli operatori.
     *
     * @return array<int, array<string, mixed>>
     */
    public function overview(?Carbon $reference = null): array
    {
        $reference ??= Carbon::today();

        $persone = User::query()
            ->whereIn('role', UserRole::group('write'))
            ->orderBy('name')
            ->get(['id', 'name', 'weekly_capacity']);

        $aperti = WorkItem::query()
            ->open()
            ->whereNotNull('assigned_to')
            ->selectRaw('assigned_to, count(*) as attivita, sum(weight) as peso')
            ->groupBy('assigned_to')
            ->get()
            ->keyBy('assigned_to');

        $inRitardo = WorkItem::query()
            ->open()
            ->whereNotNull('assigned_to')
            ->whereNotNull('due_at')
            ->whereDate('due_at', '<', $reference->toDateString())
            ->selectRaw('assigned_to, count(*) as totale')
            ->groupBy('assigned_to')
            ->pluck('totale', 'assigned_to');

        return $persone->map(function (User $person) use ($aperti, $inRitardo): array {
            $riga = $aperti->get($person->id);
            $peso = (int) ($riga->peso ?? 0);
            $capacita = $person->weekly_capacity;

            return [
                'id' => $person->id,
                'name' => $person->name,
                'open_items' => (int) ($riga->attivita ?? 0),
                'weight' => $peso,
                'capacity' => $capacita,

                /*
                 * Null quando la capacità non è dichiarata.
                 *
                 * Un numero assoluto è onesto; una percentuale calcolata su
                 * una capacità inventata è una misura che sembra esatta.
                 */
                'load_percent' => $capacita > 0 ? (int) round($peso / $capacita * 100) : null,

                'late_items' => (int) ($inRitardo[$person->id] ?? 0),
            ];
        })->values()->all();
    }

    /**
     * A chi conviene dare il lavoro di questa pratica.
     *
     * Ordina per **meno carico** e **più esperienza su quel bando**, e dice
     * entrambi i numeri: un suggerimento senza i numeri che lo motivano è un
     * oracolo, e un oracolo lo si segue finché non sbaglia una volta.
     *
     * @return array<int, array<string, mixed>>
     */
    public function suggestFor(GrantApplication $application, ?Carbon $reference = null): array
    {
        $carichi = collect($this->overview($reference))->keyBy('id');
        $esperienza = $this->experienceFor($application->grant_program_id);

        return $carichi
            ->map(function (array $riga) use ($esperienza): array {
                $riga['experience'] = (int) ($esperienza[$riga['id']] ?? 0);

                /*
                 * Il punteggio è una scorciatoia per ORDINARE, non un voto.
                 *
                 * Non viene mostrato: quello che si legge sono carico ed
                 * esperienza, che sono verificabili. Un punteggio in pagina
                 * invita a fidarsi di una formula che nessuno ha concordato.
                 */
                $riga['score'] = $riga['experience'] * 10 - $riga['weight'];

                return $riga;
            })
            ->sortByDesc('score')
            ->values()
            ->all();
    }

    /**
     * Quante attività di un bando ciascuno ha già concluso.
     *
     * @return array<int, int>
     */
    public function experienceFor(?int $programId): array
    {
        if ($programId === null) {
            return [];
        }

        return WorkItem::query()
            ->where('status', WorkItem::STATUS_DONE)
            ->whereNotNull('completed_by')
            ->whereHas('application', fn ($query) => $query->where('grant_program_id', $programId))
            ->selectRaw('completed_by, count(*) as totale')
            ->groupBy('completed_by')
            ->pluck('totale', 'completed_by')
            ->map(fn ($valore): int => (int) $valore)
            ->all();
    }

    /**
     * La giornata di una persona.
     *
     * Tre gruppi e non un elenco unico ordinato per data: «in ritardo» e «per
     * oggi» richiedono due reazioni diverse, e mescolarli fa sembrare tutto
     * ugualmente urgente — che è lo stesso che non avere priorità.
     *
     * @return array<string, mixed>
     */
    public function dayFor(User $user, ?Carbon $reference = null): array
    {
        $reference ??= Carbon::today();

        $items = WorkItem::query()
            ->open()
            ->assignedTo($user->id)
            ->with(['application:id,code,client_id,grant_program_id', 'application.client:id,company_name'])
            ->orderByRaw('CASE WHEN due_at IS NULL THEN 1 ELSE 0 END')
            ->orderBy('due_at')
            ->orderBy('sort_order')
            ->get();

        $mappa = fn (WorkItem $item): array => [
            'id' => $item->id,
            'title' => $item->title,
            'status' => $item->status,
            'status_label' => $item->statusLabel(),
            'weight' => $item->weight,
            'due_at' => $item->due_at?->toDateString(),
            'is_late' => $item->isLate($reference),
            'blocked_reason' => $item->blocked_reason,
            'application_id' => $item->grant_application_id,
            'application_code' => $item->application->code ?? null,
            'client_name' => $item->application->client->company_name ?? null,
        ];

        $inRitardo = $items->filter(fn (WorkItem $i): bool => $i->isLate($reference));

        $oggi = $items->filter(
            fn (WorkItem $i): bool => $i->due_at !== null
                && ! $i->isLate($reference)
                && $i->due_at->isSameDay($reference)
        );

        $dopo = $items->reject(
            fn (WorkItem $i): bool => $inRitardo->contains($i) || $oggi->contains($i)
        );

        return [
            'late' => $inRitardo->map($mappa)->values()->all(),
            'today' => $oggi->map($mappa)->values()->all(),
            'next' => $dopo->map($mappa)->values()->all(),
            'weight' => (int) $items->sum('weight'),
            'capacity' => $user->weekly_capacity,
            'load_percent' => $user->weekly_capacity > 0
                ? (int) round($items->sum('weight') / $user->weekly_capacity * 100)
                : null,
        ];
    }

    /**
     * Dove il lavoro si è fermato, per il supervisore.
     *
     * @return array<string, mixed>
     */
    public function supervision(?Carbon $reference = null): array
    {
        $reference ??= Carbon::today();

        $bloccate = WorkItem::query()
            ->where('status', WorkItem::STATUS_BLOCKED)
            ->with(['application:id,code,client_id', 'application.client:id,company_name', 'assignee:id,name'])
            ->orderBy('due_at')
            ->get();

        $daVerificare = WorkItem::query()
            ->awaitingVerification()
            ->with(['application:id,code', 'assignee:id,name'])
            ->orderByDesc('completed_at')
            ->get();

        $nonAssegnate = WorkItem::query()
            ->open()
            ->whereNull('assigned_to')
            ->with('application:id,code')
            ->orderBy('due_at')
            ->get();

        return [
            'blocked' => $bloccate->map(fn (WorkItem $item): array => [
                'id' => $item->id,
                'title' => $item->title,
                'reason' => $item->blocked_reason,
                'application_code' => $item->application->code ?? null,
                'client_name' => $item->application->client->company_name ?? null,
                'assignee' => $item->assignee->name ?? null,
                'due_at' => $item->due_at?->toDateString(),
            ])->values()->all(),

            'awaiting_verification' => $daVerificare->map(fn (WorkItem $item): array => [
                'id' => $item->id,
                'title' => $item->title,
                'application_code' => $item->application->code ?? null,
                'completed_at' => $item->completed_at?->toDateString(),
                'assignee' => $item->assignee->name ?? null,
            ])->values()->all(),

            'unassigned' => $nonAssegnate->map(fn (WorkItem $item): array => [
                'id' => $item->id,
                'title' => $item->title,
                'application_code' => $item->application->code ?? null,
                'due_at' => $item->due_at?->toDateString(),
                'is_late' => $item->isLate($reference),
            ])->values()->all(),

            'workload' => $this->overview($reference),
        ];
    }

    /**
     * Il quadro del lavoro di una pratica.
     *
     * @return array<string, mixed>
     */
    public function forApplication(GrantApplication $application, ?Carbon $reference = null): array
    {
        $reference ??= Carbon::today();

        $items = WorkItem::query()
            ->where('grant_application_id', $application->id)
            ->with(['assignee:id,name', 'verifier:id,name', 'handovers'])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $totale = (int) $items->sum('weight');
        $fatto = (int) $items->where('status', WorkItem::STATUS_DONE)->sum('weight');

        return [
            'items' => $items->map(fn (WorkItem $item): array => [
                'id' => $item->id,
                'title' => $item->title,
                'description' => $item->description,
                'category' => $item->category,
                'weight' => $item->weight,
                'status' => $item->status,
                'status_label' => $item->statusLabel(),
                'blocked_reason' => $item->blocked_reason,
                'assignee' => $item->assignee->name ?? null,
                'assigned_to' => $item->assigned_to,
                'due_at' => $item->due_at?->toDateString(),
                'due_source' => $item->due_source,
                'is_late' => $item->isLate($reference),
                'completed_at' => $item->completed_at?->toDateString(),
                'verified_at' => $item->verified_at?->toDateString(),
                'verified_by' => $item->verifier->name ?? null,
                'awaits_verification' => $item->awaitsVerification(),
                'handovers' => $item->handovers->count(),
            ])->values()->all(),

            /*
             * L'avanzamento è in PESO, non in numero di attività.
             *
             * «8 su 10 fatte» con le due pesanti ancora aperte racconta una
             * pratica quasi finita che invece è a metà.
             */
            'progress' => [
                'total_weight' => $totale,
                'done_weight' => $fatto,
                'percent' => $totale > 0 ? (int) round($fatto / $totale * 100) : 0,
                'open_count' => $items->filter(fn (WorkItem $i): bool => $i->isOpen())->count(),
                'late_count' => $items->filter(fn (WorkItem $i): bool => $i->isLate($reference))->count(),
            ],

            /**
             * Come si divide il lavoro fra le persone, in peso.
             *
             * È la risposta a «questa pratica è divisa fra due operatori»:
             * conta chi ha quanto, non chi ha quante righe.
             */
            'split' => $this->splitOf($items),
        ];
    }

    /**
     * Le performance in un periodo.
     *
     * Tre numeri per persona, e nessuno di questi e' un voto: attivita'
     * concluse, peso concluso, e quante sono state chiuse **dopo** la
     * scadenza. Il peso conta piu' del numero, per la stessa ragione di
     * sempre: dieci attivita' leggere e tre pesanti non sono confrontabili.
     *
     * Il tempo medio si misura da quando il lavoro e' **iniziato**, non da
     * quando e' stato creato: un'attivita' generata a gennaio e iniziata a
     * marzo non ha richiesto due mesi, e contarla cosi' farebbe sembrare lento
     * chi ha solo aspettato il proprio turno.
     *
     * @return array<string, mixed>
     */
    public function performance(?Carbon $from = null, ?Carbon $to = null): array
    {
        $to ??= Carbon::today()->endOfDay();
        $from ??= $to->copy()->subDays(30)->startOfDay();

        $concluse = WorkItem::query()
            ->where('status', WorkItem::STATUS_DONE)
            ->whereBetween('completed_at', [$from, $to])
            ->with('assignee:id,name', 'completedBy:id,name')
            ->get();

        $perPersona = [];

        foreach ($concluse as $item) {
            $chi = $item->completed_by ?? $item->assigned_to;

            if ($chi === null) {
                continue;
            }

            $perPersona[$chi] ??= [
                'id' => $chi,
                'name' => $item->completedBy->name ?? $item->assignee->name ?? '—',
                'done' => 0,
                'weight' => 0,
                'late' => 0,
                'verified' => 0,
                'durations' => [],
            ];

            $perPersona[$chi]['done']++;
            $perPersona[$chi]['weight'] += (int) $item->weight;

            if ($item->due_at !== null && $item->completed_at !== null
                && $item->completed_at->gt($item->due_at->copy()->endOfDay())) {
                $perPersona[$chi]['late']++;
            }

            if ($item->verified_at !== null) {
                $perPersona[$chi]['verified']++;
            }

            if ($item->started_at !== null && $item->completed_at !== null) {
                $perPersona[$chi]['durations'][] = $item->started_at->diffInHours($item->completed_at);
            }
        }

        $righe = array_map(function (array $riga): array {
            $durate = $riga['durations'];
            unset($riga['durations']);

            /*
             * Il tempo medio c'e' solo se qualcuno ha segnato l'inizio.
             *
             * Senza `started_at` la media non si puo' calcolare, e metterci
             * zero - o la distanza dalla creazione - darebbe un numero preciso
             * e falso su cui qualcuno prenderebbe decisioni sulle persone.
             */
            $riga['average_hours'] = $durate === []
                ? null
                : (int) round(array_sum($durate) / count($durate));

            // La riga esiste solo per chi ha concluso almeno un'attivita' nel
            // periodo: `done` e' per costruzione >= 1, la divisione e' lecita.
            $riga['on_time_percent'] = (int) round(($riga['done'] - $riga['late']) / $riga['done'] * 100);

            return $riga;
        }, $perPersona);

        usort($righe, fn (array $a, array $b): int => $b['weight'] <=> $a['weight']);

        $totaleFatte = array_sum(array_column($righe, 'done'));
        $totaleTardi = array_sum(array_column($righe, 'late'));

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            // `usort` ha gia' rinumerato: l'ordine arriva al frontend come
            // elenco, non come oggetto con gli id come chiavi.
            'people' => $righe,
            'totals' => [
                'done' => $totaleFatte,
                'weight' => array_sum(array_column($righe, 'weight')),
                'late' => $totaleTardi,
                'on_time_percent' => $totaleFatte > 0
                    ? (int) round(($totaleFatte - $totaleTardi) / $totaleFatte * 100)
                    : null,
            ],

            /*
             * Si dice cosa NON misura.
             *
             * Queste righe contano attivita' chiuse in piattaforma. Una
             * persona che lavora senza segnare risulta ferma, ed e' il modo
             * piu' rapido per trasformare uno strumento di lavoro in un
             * sistema di sorveglianza mal fatto.
             */
            'note' => 'Conta le attività chiuse in piattaforma nel periodo. Chi lavora senza '
                .'segnare risulta fermo: è una misura del registro, non delle persone.',
        ];
    }

    /**
     * @param  Collection<int, WorkItem>  $items
     * @return array<int, array<string, mixed>>
     */
    private function splitOf(Collection $items): array
    {
        $totale = (int) $items->sum('weight');

        if ($totale === 0) {
            return [];
        }

        return $items
            ->groupBy('assigned_to')
            ->map(function (Collection $gruppo, $assignedTo) use ($totale): array {
                $peso = (int) $gruppo->sum('weight');

                return [
                    'user_id' => $assignedTo === '' ? null : (int) $assignedTo,
                    'name' => $gruppo->first()->assignee->name ?? 'Non assegnate',
                    'weight' => $peso,
                    'percent' => (int) round($peso / $totale * 100),
                ];
            })
            ->sortByDesc('weight')
            ->values()
            ->all();
    }
}
