<?php

namespace App\Services\Ai\Assistant\Tools;

use App\Enums\AlertType;
use App\Enums\RuleSeverity;
use App\Models\Alert;
use App\Models\User;

/**
 * Avvisi aperti.
 *
 * Esce `staff_message`, che è il testo scritto per lo studio: questo
 * strumento serve agli operatori, e l'assistente non è accessibile ai
 * clienti. Se un giorno lo diventasse — è una domanda aperta per il
 * committente — questo strumento va escluso dal catalogo di quel ruolo, non
 * adattato: `client_message` è nullable, e un avviso senza testo per il
 * cliente non va girato in nessuna forma.
 */
class AvvisiAperti extends BaseTool
{
    public function name(): string
    {
        return 'avvisi_aperti';
    }

    public function description(): string
    {
        return 'Avvisi aperti o presi in carico, con gravità, scadenza e azienda. '
            .'Filtri: azienda, gravità, tipo, solo quelli bloccanti, solo quelli assegnati a me. '
            .'Usalo per «cosa devo sbloccare?» e «quali avvisi sono scaduti?».';
    }

    public function parameters(): array
    {
        return [
            'client_id' => [
                'type' => 'integer',
                'description' => 'Id dell\'azienda.',
            ],
            'gravita' => [
                'type' => 'string',
                'description' => 'Gravità dell\'avviso.',
                'enum' => ['info', 'warning', 'blocking'],
            ],
            'tipo' => [
                'type' => 'string',
                'description' => 'Tipo di avviso.',
                'enum' => array_column(AlertType::cases(), 'value'),
            ],
            'solo_scaduti' => [
                'type' => 'boolean',
                'description' => 'Se vero, solo gli avvisi la cui scadenza è passata.',
            ],
            'solo_miei' => [
                'type' => 'boolean',
                'description' => 'Se vero, solo gli avvisi assegnati all\'utente che sta chiedendo.',
            ],
        ];
    }

    public function run(User $user, array $arguments): array
    {
        $gravita = $this->text($arguments, 'gravita', 20);
        $tipo = $this->text($arguments, 'tipo', 60);

        $query = Alert::query()
            ->visibleTo($user)
            ->open()
            ->with(['client:id,company_name', 'application:id,code'])
            ->when(
                filled($arguments['client_id'] ?? null),
                fn ($q) => $q->where(
                    'client_id',
                    $this->requireClient($user, $arguments['client_id'])->id
                )
            )
            ->when(
                in_array($gravita, ['info', 'warning', 'blocking'], true),
                fn ($q) => $q->where('severity', $gravita)
            )
            ->when(
                AlertType::tryFrom($tipo) !== null,
                fn ($q) => $q->where('type', $tipo)
            )
            ->when(
                filter_var($arguments['solo_scaduti'] ?? false, FILTER_VALIDATE_BOOLEAN),
                fn ($q) => $q->whereNotNull('due_date')->where('due_date', '<', now()->toDateString())
            )
            // «I miei» è l'utente della sessione, non un id nel prompt: non
            // si può chiedere all'assistente di mostrare gli avvisi di un
            // collega passando il suo nome.
            ->when(
                filter_var($arguments['solo_miei'] ?? false, FILTER_VALIDATE_BOOLEAN),
                fn ($q) => $q->where('assigned_to', $user->id)
            )
            ->orderByDesc('severity')
            ->orderBy('due_date');

        $totale = $query->count();

        $rows = $query
            ->limit(self::MAX_ROWS)
            ->get()
            ->map(fn (Alert $alert): array => [
                'alert_id' => $alert->id,
                'client_id' => $alert->client_id,
                'client_name' => $alert->client->company_name ?? null,
                'application_code' => $alert->application->code ?? null,
                'type' => $alert->type->value,
                'type_label' => $alert->type->label(),
                'severity' => $alert->severity->value,
                'blocks_progress' => $alert->severity->blocksProgress(),
                'message' => $alert->staff_message,
                'due_date' => $alert->due_date?->toDateString(),
                'is_overdue' => $alert->isOverdue(),
                'status' => $alert->status,
                'assigned_to_me' => $alert->assigned_to === $user->id,
            ])
            ->values()
            ->all();

        $perGravita = [];

        foreach ([RuleSeverity::Blocking, RuleSeverity::Warning, RuleSeverity::Info] as $severity) {
            $perGravita[$severity->value] = Alert::query()
                ->visibleTo($user)
                ->open()
                ->where('severity', $severity->value)
                ->count();
        }

        return [
            'tool' => $this->name(),
            'total' => $totale,
            'truncated' => $totale > count($rows),
            'by_severity' => $perGravita,
            'alerts' => $rows,
            'link' => $this->link('alerts.index'),
        ];
    }
}
