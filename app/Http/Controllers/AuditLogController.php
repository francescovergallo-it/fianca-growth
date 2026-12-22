<?php

namespace App\Http\Controllers;

use App\Enums\AuditAction;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\User;
use App\Rules\FourDigitYear;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Registro delle azioni, riservato all'admin.
 *
 * Sola lettura: le righe di audit non si modificano né si eliminano
 * dall'interfaccia (vedi AuditLog::save()).
 */
class AuditLogController extends Controller
{
    public function index(Request $request): Response
    {
        $this->authorize('viewAudit', User::class);

        $filters = $request->validate([
            'action' => ['nullable', Rule::in(AuditAction::values())],
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'client_id' => ['nullable', 'integer', 'exists:clients,id'],
            'from' => ['nullable', 'date', new FourDigitYear],
            'to' => ['nullable', 'date', new FourDigitYear, 'after_or_equal:from'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $logs = AuditLog::query()
            ->with(['user:id,name,email', 'client:id,company_name'])
            ->forAction($filters['action'] ?? null)
            ->forUser(isset($filters['user_id']) ? (int) $filters['user_id'] : null)
            ->forClient(isset($filters['client_id']) ? (int) $filters['client_id'] : null)
            ->between($filters['from'] ?? null, $filters['to'] ?? null)
            ->search($filters['search'] ?? null)
            ->latest('created_at')
            ->latest('id')
            ->paginate(50)
            ->withQueryString()
            ->through(fn (AuditLog $log): array => [
                'id' => $log->id,
                'at' => optional($log->created_at)->format('d/m/Y H:i:s'),
                'action' => $log->action->value,
                'action_label' => $log->action->label(),
                'category' => $log->action->category(),
                'sensitive' => $log->action->isSecuritySensitive(),
                'actor' => $log->user === null ? ($log->actor_email ?? '—') : $log->user->name,
                'actor_email' => $log->actor_email,
                'client' => $log->client?->company_name,
                'subject' => $this->subjectLabel($log),
                'ip' => $log->ip,
                'meta' => $log->meta,
            ]);

        return Inertia::render('Audit/Index', [
            'logs' => $logs,
            'filters' => [
                'action' => $filters['action'] ?? '',
                'user_id' => $filters['user_id'] ?? '',
                'client_id' => $filters['client_id'] ?? '',
                'from' => $filters['from'] ?? '',
                'to' => $filters['to'] ?? '',
                'search' => $filters['search'] ?? '',
            ],
            'actions' => $this->actionOptions(),
            'users' => User::query()
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (User $user): array => ['id' => $user->id, 'name' => $user->name])
                ->values()
                ->all(),
            'clients' => Client::query()
                ->orderBy('company_name')
                ->get(['id', 'company_name'])
                ->map(fn (Client $client): array => ['id' => $client->id, 'name' => $client->company_name])
                ->values()
                ->all(),
        ]);
    }

    /**
     * Elenco azioni per il filtro, raggruppate per categoria.
     *
     * @return array<int, array<string, string|bool>>
     */
    private function actionOptions(): array
    {
        return array_map(fn (AuditAction $action): array => [
            'value' => $action->value,
            'label' => $action->label(),
            'category' => $action->category(),
        ], AuditAction::cases());
    }

    /**
     * Soggetto in forma leggibile: "Progetto #12" invece del nome completo
     * della classe.
     */
    private function subjectLabel(AuditLog $log): ?string
    {
        if ($log->subject_type === null) {
            return null;
        }

        $name = class_basename($log->subject_type);

        $readable = match ($name) {
            'User' => 'Utente',
            'Client' => 'Cliente',
            'Project' => 'Commessa',
            'UserInvitation' => 'Invito',
            'AppSetting' => 'Impostazione',
            default => $name,
        };

        return $log->subject_id === null ? $readable : $readable.' #'.$log->subject_id;
    }
}
