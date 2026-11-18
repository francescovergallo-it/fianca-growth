<?php

namespace App\Services\Grants;

use App\Enums\ExpenseStatus;
use App\Enums\GrantApplicationStatus;
use App\Enums\OpportunityStatus;
use App\Enums\RuleSeverity;
use App\Enums\UserRole;
use App\Models\Alert;
use App\Models\ClientDocument;
use App\Models\Expense;
use App\Models\GrantApplication;
use App\Models\GrantOpportunity;
use App\Models\GrantProgram;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * I numeri del cruscotto di finanza agevolata.
 *
 * Un servizio e non query sparse nel controller, per una ragione che si vede
 * solo quando qualcosa va storto: **ogni conteggio qui dentro deve passare da
 * `visibleTo($user)`**, e un elenco di query in un controller è il posto dove
 * prima o poi ne compare una senza il filtro. Qui c'è un solo punto da
 * controllare, e `visibleClientIds()` lo attraversa tutto.
 *
 * `visibleClientIds()` restituisce `null` per l'admin, che vuol dire «nessun
 * limite», e `[]` per chi non ha clienti assegnati, che vuol dire «nessun
 * cliente». La differenza fra i due è l'errore classico: trattare `null` come
 * array vuoto nasconde tutto all'admin, trattare `[]` come «nessun limite»
 * mostra tutto a chi non deve vedere niente. Per questo c'è un solo metodo
 * privato che applica il filtro, e tutti lo usano.
 *
 * Nessun widget mostra ore lavorate o costi di consulenza: quelli stanno
 * nella dashboard del Metodo 4A, che risponde a domande diverse.
 */
class GrantDashboardService
{
    /**
     * Tutti i widget, per un utente.
     *
     * @return array<string, mixed>
     */
    public function forUser(User $user): array
    {
        $windowDays = (int) config('finanza.dashboard.deadline_window_days', 30);

        return [
            'applicationsByStatus' => $this->applicationsByStatus($user),
            'deadlines' => $this->deadlines($user, $windowDays),
            'deadlineWindowDays' => $windowDays,
            'alertsBySeverity' => $this->alertsBySeverity($user),
            'documentsToVerify' => $this->documentsToVerify($user),
            'expensesToConfirm' => $this->expensesToConfirm($user),
            'opportunitiesToApprove' => $this->opportunitiesToApprove($user),
            // Solo chi vede l'intero portafoglio: superadmin, admin e
            // supervisore. Il carico degli altri non serve a un operatore, ed
            // è un dato sulle persone; al supervisore serve, perché è il
            // ruolo che distribuisce e verifica il lavoro.
            'workload' => ($user->role?->seesFullPortfolio() ?? false) ? $this->workload() : null,
            'amounts' => $this->amounts($user),
        ];
    }

    /**
     * Pratiche per stato.
     *
     * Solo gli stati che hanno almeno una pratica: una griglia con tredici
     * caselle di cui dieci a zero non si legge.
     *
     * @return array<int, array<string, mixed>>
     */
    public function applicationsByStatus(User $user): array
    {
        $counts = $this->scopedApplications($user)
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $rows = [];

        foreach (GrantApplicationStatus::cases() as $status) {
            $total = (int) ($counts[$status->value] ?? 0);

            if ($total === 0) {
                continue;
            }

            $rows[] = [
                'status' => $status->value,
                'label' => $status->label(),
                'classes' => $status->badgeClasses(),
                'total' => $total,
                'is_open' => $status->isOpen(),
            ];
        }

        return $rows;
    }

    /**
     * Scadenze dei prossimi N giorni.
     *
     * Quattro fonti diverse in un elenco solo, ordinato per data. Separarle
     * per tipo sembrerebbe più ordinato e sarebbe inutile: la domanda è «cosa
     * scade questo mese», non «quali scadenze di rendicontazione ho».
     *
     * Le scadenze **già passate** ci sono, marcate: una scadenza passata e
     * non gestita è il motivo per cui si guarda un cruscotto.
     *
     * @return array<int, array<string, mixed>>
     */
    public function deadlines(User $user, int $days = 30): array
    {
        $from = Carbon::today()->subDays(30);
        $to = Carbon::today()->addDays($days);

        $rows = [];

        $applications = $this->scopedApplications($user)
            ->open()
            ->with(['client:id,company_name', 'program:id,name'])
            ->get();

        foreach ($applications as $application) {
            $campi = [
                'investment_end_date' => 'Fine investimenti',
                'interim_report_due_date' => 'SAL intermedio',
                'final_reporting_due_date' => 'Rendiconto finale',
            ];

            foreach ($campi as $campo => $etichetta) {
                $data = $application->{$campo};

                if ($data === null || $data->lt($from) || $data->gt($to)) {
                    continue;
                }

                $rows[] = [
                    'date' => $data->toDateString(),
                    'days' => self::wholeDaysUntil($data),
                    'kind' => $etichetta,
                    'subject' => $application->client->company_name ?? '',
                    'detail' => $application->program->name ?? $application->code,
                    'route' => 'grant-applications.show',
                    'parameter' => $application->id,
                ];
            }
        }

        // Sportelli in chiusura: riguardano i bandi, non le pratiche, e sono
        // l'unica scadenza su cui si può ancora decidere se partecipare.
        $programs = GrantProgram::query()
            ->whereNotNull('window_closes_at')
            ->whereBetween('window_closes_at', [$from, $to])
            ->get(['id', 'name', 'funding_entity', 'window_closes_at']);

        foreach ($programs as $program) {
            $rows[] = [
                'date' => $program->window_closes_at->toDateString(),
                'days' => self::wholeDaysUntil($program->window_closes_at),
                'kind' => 'Chiusura sportello',
                'subject' => $program->funding_entity ?? '',
                'detail' => $program->name,
                'route' => 'grant-programs.show',
                'parameter' => $program->id,
            ];
        }

        // Documenti in archivio che scadono: un requisito soddisfatto oggi
        // non lo è più fra due settimane, e lo si scopre in fase di domanda.
        $documents = ClientDocument::query()
            ->current()
            ->whereNotNull('expires_at')
            ->whereBetween('expires_at', [$from, $to])
            ->with('client:id,company_name')
            ->get();

        foreach ($this->filterByVisibleClients($documents, $user) as $document) {
            $rows[] = [
                'date' => $document->expires_at->toDateString(),
                'days' => self::wholeDaysUntil($document->expires_at),
                'kind' => 'Documento in scadenza',
                'subject' => $document->client->company_name ?? '',
                'detail' => $document->title,
                'route' => 'clients.documents.index',
                'parameter' => $document->client_id,
            ];
        }

        usort($rows, fn (array $a, array $b): int => strcmp($a['date'], $b['date']));

        return $rows;
    }

    /**
     * Giorni interi da oggi a una data, con segno.
     *
     * `diffInDays()` restituisce un float, e su una colonna `datetime`
     * restituisce giorni frazionari: in pagina si leggerebbe «fra
     * 19,3065625 giorni». Azzerando l'ora su entrambi i capi il risultato e'
     * il numero di giorni di calendario, che e' quello che intende chi legge.
     *
     * Negativo quando la data e' passata.
     */
    private static function wholeDaysUntil(CarbonInterface $date): int
    {
        return (int) Carbon::today()->startOfDay()->diffInDays($date->copy()->startOfDay(), false);
    }

    /**
     * Avvisi aperti per severità.
     *
     * @return array<int, array<string, mixed>>
     */
    public function alertsBySeverity(User $user): array
    {
        $counts = Alert::query()
            ->visibleTo($user)
            ->open()
            ->selectRaw('severity, count(*) as total')
            ->groupBy('severity')
            ->pluck('total', 'severity');

        $rows = [];

        foreach ([RuleSeverity::Blocking, RuleSeverity::Warning, RuleSeverity::Info] as $severity) {
            $rows[] = [
                'severity' => $severity->value,
                'label' => $severity->label(),
                'total' => (int) ($counts[$severity->value] ?? 0),
                'blocks_progress' => $severity->blocksProgress(),
            ];
        }

        return $rows;
    }

    /**
     * Documenti in attesa di verifica.
     *
     * Solo la versione corrente: una versione superata rifiutata resta a
     * storico e non è lavoro da fare.
     *
     * @return array<string, mixed>
     */
    public function documentsToVerify(User $user): array
    {
        $query = ClientDocument::query()
            ->current()
            ->where('verification_status', ClientDocument::VERIFICATION_PENDING);

        $this->constrainClientColumn($query, $user);

        return [
            'total' => $query->count(),
            // Quelli caricati dal cliente vengono prima: ha fatto qualcosa e
            // sta aspettando una risposta.
            'from_client' => (clone $query)
                ->where('source', ClientDocument::SOURCE_CLIENT)
                ->count(),
            'rows' => $query
                ->with(['client:id,company_name', 'documentType:id,name'])
                ->orderBy('created_at')
                ->limit(10)
                ->get()
                ->map(fn (ClientDocument $document): array => [
                    'id' => $document->id,
                    'client_id' => $document->client_id,
                    'client_name' => $document->client?->company_name,
                    'title' => $document->title,
                    'type_name' => $document->documentType?->name,
                    'from_client' => $document->source === ClientDocument::SOURCE_CLIENT,
                    'uploaded_at' => $document->created_at?->toDateString(),
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * Fatture da confermare.
     *
     * @return array<string, mixed>
     */
    public function expensesToConfirm(User $user): array
    {
        $query = Expense::query()
            ->pending()
            /*
             * Sottoquery sulle pratiche visibili, non `whereHas` con una
             * closure.
             *
             * Il risultato e' lo stesso, ma il filtro di visibilita' resta in
             * un posto solo e il tipo e' esplicito: una closure su una
             * relazione riceve un builder generico, su cui l'analisi statica
             * non puo' verificare che lo scope esista.
             */
            ->whereIn(
                'grant_application_id',
                GrantApplication::query()->visibleTo($user)->select('id')
            );

        return [
            'total' => $query->count(),
            // Senza capitolo è il caso che blocca la rendicontazione: una
            // spesa non classificata non entra in nessun totale.
            'without_category' => (clone $query)
                ->whereNull('grant_expense_category_id')
                ->count(),
            'amount' => (float) (clone $query)->sum('taxable_amount'),
            'rows' => $query
                ->with(['application:id,code,client_id', 'application.client:id,company_name', 'supplier:id,name'])
                ->orderBy('invoice_date')
                ->limit(10)
                ->get()
                ->map(fn (Expense $expense): array => [
                    'id' => $expense->id,
                    'application_id' => $expense->grant_application_id,
                    'client_name' => $expense->application?->client?->company_name,
                    'supplier_name' => $expense->supplier?->name,
                    'invoice_number' => $expense->invoice_number,
                    'invoice_date' => $expense->invoice_date?->toDateString(),
                    'taxable_amount' => $expense->taxable_amount,
                    'status_label' => $expense->status->label(),
                    'needs_category' => $expense->grant_expense_category_id === null,
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * Opportunità in attesa di una decisione dello studio.
     *
     * Non quelle in attesa del cliente: quelle sono già state mandate, e il
     * lavoro è suo. Qui c'è solo ciò su cui deve decidere un operatore.
     *
     * @return array<string, mixed>
     */
    public function opportunitiesToApprove(User $user): array
    {
        /*
         * Due stati, non uno.
         *
         * `awaitingStaff()` copre le sole proposte da valutare. Qui serve
         * anche `approvata`: un'opportunita' approvata e non ancora inviata
         * e' lavoro fermo, e il bando intanto si avvicina alla chiusura.
         * Lo scope non si allarga perche' altrove «in attesa dello studio»
         * significa davvero «da valutare».
         */
        $query = GrantOpportunity::query()
            ->visibleTo($user)
            ->whereIn('status', self::staffOpportunityStatuses());

        return [
            'total' => $query->count(),
            'rows' => $query
                ->with(['client:id,company_name', 'program:id,name,window_closes_at'])
                ->orderByDesc('score')
                ->limit(10)
                ->get()
                ->map(fn (GrantOpportunity $opportunity): array => [
                    'id' => $opportunity->id,
                    'client_id' => $opportunity->client_id,
                    'client_name' => $opportunity->client?->company_name,
                    'program_name' => $opportunity->program?->name,
                    'window_closes_at' => $opportunity->program?->window_closes_at?->toDateString(),
                    'status_label' => $opportunity->status->label(),
                    // Il punteggio qui SI mostra: è una pagina interna, e
                    // all'operatore serve per decidere l'ordine.
                    'score' => $opportunity->score,
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * Carico per operatore. Solo admin.
     *
     * Conta le pratiche aperte di cui una persona è responsabile e gli avvisi
     * che le sono assegnati. Non conta le ore: questo widget risponde a «chi
     * è sommerso», non a «quanto ha lavorato».
     *
     * Chi non ha niente assegnato compare con zero: un operatore mancante
     * dall'elenco si legge come «non esiste», e la domanda «a chi posso dare
     * questa pratica» ha bisogno proprio di quelli a zero.
     *
     * @return array<int, array<string, mixed>>
     */
    public function workload(): array
    {
        $applications = GrantApplication::query()
            ->open()
            ->whereNotNull('owner_user_id')
            ->selectRaw('owner_user_id, count(*) as total')
            ->groupBy('owner_user_id')
            ->pluck('total', 'owner_user_id');

        $alerts = Alert::query()
            ->open()
            ->whereNotNull('assigned_to')
            ->selectRaw('assigned_to, count(*) as total')
            ->groupBy('assigned_to')
            ->pluck('total', 'assigned_to');

        $staff = User::query()
            ->whereIn('role', UserRole::group('write'))
            ->orderBy('name')
            ->get(['id', 'name']);

        $rows = $staff
            ->map(fn (User $person): array => [
                'id' => $person->id,
                'name' => $person->name,
                'applications' => (int) ($applications[$person->id] ?? 0),
                'alerts' => (int) ($alerts[$person->id] ?? 0),
            ])
            ->values()
            ->all();

        // Le pratiche senza responsabile: è il dato che fa assegnare qualcuno.
        $unassigned = GrantApplication::query()
            ->open()
            ->whereNull('owner_user_id')
            ->count();

        if ($unassigned > 0) {
            $rows[] = [
                'id' => null,
                'name' => 'Senza responsabile',
                'applications' => $unassigned,
                'alerts' => Alert::query()->open()->whereNull('assigned_to')->count(),
            ];
        }

        return $rows;
    }

    /**
     * Importi richiesti, concessi, erogati.
     *
     * Tre somme e non una: la differenza fra richiesto e concesso dice quanto
     * l'ente ha tagliato, quella fra concesso ed erogato dice quanti soldi i
     * clienti stanno ancora aspettando. Un totale solo non risponde a nessuna
     * delle due domande.
     *
     * @return array<string, mixed>
     */
    public function amounts(User $user): array
    {
        $row = $this->scopedApplications($user)
            ->selectRaw(
                'count(*) as total,'
                .' coalesce(sum(planned_investment_amount), 0) as planned,'
                .' coalesce(sum(requested_aid_amount), 0) as requested,'
                .' coalesce(sum(granted_aid_amount), 0) as granted,'
                .' coalesce(sum(disbursed_aid_amount), 0) as disbursed'
            )
            ->first();

        $granted = (float) ($row->granted ?? 0);
        $disbursed = (float) ($row->disbursed ?? 0);

        return [
            'applications' => (int) ($row->total ?? 0),
            'planned_investment' => (float) ($row->planned ?? 0),
            'requested' => (float) ($row->requested ?? 0),
            'granted' => $granted,
            'disbursed' => $disbursed,
            // Quanto resta da incassare. Mai negativo: un erogato superiore
            // al concesso è un errore di inserimento, e mostrarlo come
            // «-3.000 da incassare» non aiuterebbe a trovarlo.
            'to_be_disbursed' => max(0.0, round($granted - $disbursed, 2)),
        ];
    }

    /**
     * Le pratiche visibili all'utente.
     *
     * @return Builder<GrantApplication>
     */
    private function scopedApplications(User $user)
    {
        return GrantApplication::query()->visibleTo($user);
    }

    /**
     * Applica il filtro di visibilità su una colonna `client_id`.
     *
     * `null` da `visibleClientIds()` significa «nessun limite» (admin), `[]`
     * significa «nessun cliente». Confondere i due casi è l'errore che
     * mostrerebbe tutto a chi non deve vedere niente.
     *
     * @param  Builder<covariant \Illuminate\Database\Eloquent\Model>  $query
     */
    private function constrainClientColumn($query, User $user): void
    {
        $visible = $user->visibleClientIds();

        if ($visible === null) {
            return;
        }

        $query->whereIn('client_id', $visible === [] ? [0] : $visible);
    }

    /**
     * Filtra una collezione già caricata sui clienti visibili.
     *
     * Serve dove la query è già stata eseguita per altri motivi: il risultato
     * è lo stesso del filtro in SQL, e vale la stessa distinzione fra `null`
     * («nessun limite») e `[]` («nessun cliente»).
     *
     * Tipizzato su `ClientDocument` e non generico: è l'unico caso in cui
     * serve, e un generico su `Model` costringerebbe a dichiarare `client_id`
     * su una classe che non la ha.
     *
     * @param  Collection<int, ClientDocument>  $documents
     * @return Collection<int, ClientDocument>
     */
    private function filterByVisibleClients(Collection $documents, User $user): Collection
    {
        $visible = $user->visibleClientIds();

        if ($visible === null) {
            return $documents;
        }

        $ids = array_map('intval', $visible);

        return $documents->filter(
            fn (ClientDocument $document): bool => in_array((int) $document->client_id, $ids, true)
        );
    }

    /**
     * Totali di controllo, per i test e per la diagnostica.
     *
     * @return array<string, int>
     */
    public function counters(User $user): array
    {
        return [
            'applications' => $this->scopedApplications($user)->count(),
            'open_applications' => $this->scopedApplications($user)->open()->count(),
            'open_alerts' => Alert::query()->visibleTo($user)->open()->count(),
            'documents_to_verify' => $this->documentsToVerify($user)['total'],
            'expenses_to_confirm' => $this->expensesToConfirm($user)['total'],
            'opportunities_to_approve' => $this->opportunitiesToApprove($user)['total'],
        ];
    }

    /**
     * Le spese in attesa, per stato: serve all'elenco filtrato.
     *
     * @return array<string, string>
     */
    public static function pendingExpenseStatuses(): array
    {
        $options = [];

        foreach (ExpenseStatus::pending() as $status) {
            $options[$status->value] = $status->label();
        }

        return $options;
    }

    /**
     * Gli stati di opportunità che attendono lo studio.
     *
     * @return array<int, string>
     */
    public static function staffOpportunityStatuses(): array
    {
        return [
            OpportunityStatus::PropostaSistema->value,
            OpportunityStatus::ApprovataStaff->value,
        ];
    }

    /**
     * Conta le righe di una tabella rispettando la visibilità.
     *
     * Usato solo dai test di regressione sulla visibilità: se un widget nuovo
     * dimenticasse il filtro, questo metodo dà il numero corretto con cui
     * confrontarlo.
     */
    public function visibleClientCount(User $user): int
    {
        $visible = $user->visibleClientIds();

        return $visible === null
            ? (int) DB::table('clients')->count()
            : count($visible);
    }
}
