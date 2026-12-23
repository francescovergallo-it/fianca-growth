<?php

namespace App\Http\Controllers;

use App\Enums\AlertType;
use App\Enums\RuleSeverity;
use App\Enums\UserRole;
use App\Models\Alert;
use App\Models\Client;
use App\Services\Alerts\AlertEngine;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * Avvisi e scadenze.
 *
 * L'elenco è filtrato per cliente assegnato tramite lo scope `visibleTo`: è un
 * elenco, non passa dal middleware `resource.access` perché non ha un id
 * nell'URL.
 */
class AlertController extends Controller
{
    public function __construct(private readonly AlertEngine $alerts) {}

    public function index(Request $request): Response
    {
        $user = $request->user();

        abort_unless($user !== null && ($user->isStaff() || $user->isClientUser()), 403);

        $status = (string) $request->query('status', '');
        $type = (string) $request->query('type', '');
        $severity = (string) $request->query('severity', '');
        $clientId = (int) $request->query('client_id', 0);
        $onlyMine = $request->boolean('only_mine');

        $alerts = Alert::query()
            ->visibleTo($user)
            ->with(['client:id,company_name', 'application:id,code', 'program:id,name', 'assignee:id,name'])
            ->when(
                $status !== '' && array_key_exists($status, Alert::statusOptions()),
                fn ($query) => $query->where('status', $status),
                // Senza filtro espicito si mostrano gli avvisi aperti: la
                // pagina serve a lavorare, non a consultare uno storico.
                fn ($query) => $query->open()
            )
            ->when(AlertType::tryFrom($type) !== null, fn ($query) => $query->where('type', $type))
            ->when(RuleSeverity::tryFrom($severity) !== null, fn ($query) => $query->where('severity', $severity))
            ->when($clientId > 0, fn ($query) => $query->where('client_id', $clientId))
            ->when($onlyMine, fn ($query) => $query->where('assigned_to', $user->id))
            // I bloccanti prima, poi per scadenza: le date passate in cima.
            ->orderByRaw("CASE severity WHEN 'blocking' THEN 0 WHEN 'warning' THEN 1 ELSE 2 END")
            ->orderByRaw('CASE WHEN due_date IS NULL THEN 1 ELSE 0 END')
            ->orderBy('due_date')
            ->orderByDesc('id')
            ->paginate(30)
            ->withQueryString()
            ->through(fn (Alert $alert): array => $this->payload($alert));

        return Inertia::render('Alerts/Index', [
            'alerts' => $alerts,
            'filters' => [
                'status' => $status,
                'type' => $type,
                'severity' => $severity,
                'client_id' => $clientId > 0 ? $clientId : '',
                'only_mine' => $onlyMine,
            ],
            'counts' => $this->counts($request),
            'statusOptions' => Alert::statusOptions(),
            'typeOptions' => AlertType::options(),
            'severityOptions' => RuleSeverity::options(),
            'clients' => $user->isClientUser() ? [] : $this->visibleClients($request),
            'can' => ['manage' => $user->canWrite()],
        ]);
    }

    public function take(Request $request, Alert $alert): RedirectResponse
    {
        $this->authorizeAlert($request, $alert);

        $this->alerts->take($alert, $request->user());

        return back()->with('success', 'Avviso preso in carico.');
    }

    public function resolve(Request $request, Alert $alert): RedirectResponse
    {
        $this->authorizeAlert($request, $alert);

        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        $this->alerts->resolve($alert, $request->user(), $validated['note'] ?? null);

        return back()->with('success', 'Avviso risolto.');
    }

    public function ignore(Request $request, Alert $alert): RedirectResponse
    {
        $this->authorizeAlert($request, $alert);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ], [
            'reason.required' => 'Indica perché l\'avviso si può ignorare: '
                .'senza, chi lo ritrova non sa che è già stato valutato.',
        ]);

        try {
            $this->alerts->ignore($alert, $request->user(), $validated['reason']);
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Avviso ignorato, con la motivazione registrata.');
    }

    public function assign(Request $request, Alert $alert): RedirectResponse
    {
        $this->authorizeAlert($request, $alert);

        $validated = $request->validate([
            'assigned_to' => [
                'nullable',
                'integer',
                Rule::exists('users', 'id')->whereIn('role', UserRole::group('write')),
            ],
        ]);

        $alert->update(['assigned_to' => $validated['assigned_to'] ?? null]);

        return back()->with('success', 'Avviso assegnato.');
    }

    /**
     * Ricalcolo su richiesta.
     *
     * Il comando gira di notte; questo serve quando si vuole vedere subito
     * l'effetto di una modifica, senza aspettare il giorno dopo.
     */
    public function refresh(Request $request): RedirectResponse
    {
        abort_unless($request->user()?->canAdminister() ?? false, 403);

        $result = $this->alerts->refreshAll();

        return back()->with('success', sprintf(
            'Avvisi ricalcolati: %d attivi, %d chiusi perché rientrati.',
            $result['raised'],
            $result['closed']
        ));
    }

    /**
     * Un avviso si gestisce solo se appartiene a un cliente visibile, e solo
     * dallo staff con permesso di scrittura.
     */
    private function authorizeAlert(Request $request, Alert $alert): void
    {
        $user = $request->user();

        abort_unless($user !== null && $user->canWrite(), 403);

        $visible = $user->visibleClientIds();

        // Senza azienda: è un avviso dello studio, lo gestisce chi scrive.
        if ($visible !== null && $alert->client_id !== null) {
            abort_unless(
                in_array((int) $alert->client_id, array_map('intval', $visible), true),
                403
            );
        }
    }

    /**
     * @return array<string, int>
     */
    private function counts(Request $request): array
    {
        $user = $request->user();

        $base = fn () => Alert::query()->visibleTo($user)->open();

        return [
            'open' => $base()->count(),
            'blocking' => $base()->where('severity', RuleSeverity::Blocking->value)->count(),
            'overdue' => $base()
                ->whereNotNull('due_date')
                ->where('due_date', '<', now()->toDateString())
                ->count(),
            'mine' => $user === null ? 0 : $base()->where('assigned_to', $user->id)->count(),
        ];
    }

    /**
     * @return array<int, Client>
     */
    private function visibleClients(Request $request): array
    {
        $visible = $request->user()?->visibleClientIds();

        return Client::query()
            ->when($visible !== null, fn ($query) => $query->whereIn('id', $visible))
            ->orderBy('company_name')
            ->get(['id', 'company_name'])
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Alert $alert): array
    {
        return [
            'id' => $alert->id,
            'type' => $alert->type->value,
            'type_label' => $alert->type->label(),
            'severity' => $alert->severity->value,
            'severity_label' => $alert->severity->label(),
            'severity_classes' => $alert->severity->badgeClasses(),
            'blocks_progress' => $alert->severity->blocksProgress(),

            'staff_message' => $alert->staff_message,
            // Si mostra anche allo staff il testo che leggerà il cliente: è
            // l'unico modo per accorgersi se dice qualcosa di sbagliato.
            'client_message' => $alert->client_message,
            'visible_to_client' => $alert->isVisibleToClient(),

            'client_id' => $alert->client_id,
            'client_name' => $alert->client?->company_name,
            'application_id' => $alert->grant_application_id,
            'application_code' => $alert->application?->code,
            'program_id' => $alert->grant_program_id,
            'program_name' => $alert->program?->name,

            'due_date' => $alert->due_date?->toDateString(),
            'is_overdue' => $alert->isOverdue(),

            'status' => $alert->status,
            'status_label' => $alert->statusLabel(),
            'resolution_note' => $alert->resolution_note,
            'assigned_to' => $alert->assigned_to,
            'assignee_name' => $alert->assignee?->name,

            'created_at' => $alert->created_at?->toDateTimeString(),
        ];
    }
}
