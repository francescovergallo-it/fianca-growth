<?php

namespace App\Services\Ai\Assistant\Tools;

use App\Enums\OpportunityStatus;
use App\Models\GrantOpportunity;
use App\Models\User;

/**
 * Opportunità: bandi abbinati ai bisogni delle aziende.
 *
 * Il **punteggio** del matcher esce da qui, e deve: l'assistente parla a un
 * operatore, e il punteggio è l'ordine con cui valutare le proposte. È il
 * contrario di quello che vale nell'Area Cliente, dove il punteggio non esce
 * mai perché «compatibilità 7,5» non significa niente per un imprenditore.
 *
 * Le `reasonLines()` ci sono per la stessa ragione: all'operatore serve
 * sapere *perché* il sistema ha proposto quel bando, per poterlo spiegare al
 * cliente o scartarlo con cognizione.
 */
class Opportunita extends BaseTool
{
    public function name(): string
    {
        return 'opportunita';
    }

    public function description(): string
    {
        return 'Opportunità di bando abbinate alle aziende, con punteggio, motivazioni e stato '
            .'(proposta dal sistema, approvata, inviata al cliente, accettata, rifiutata). '
            .'Usalo per «cosa c\'è da valutare?» e «quali bandi abbiamo proposto a X?».';
    }

    public function parameters(): array
    {
        return [
            'client_id' => [
                'type' => 'integer',
                'description' => 'Id dell\'azienda.',
            ],
            'stato' => [
                'type' => 'string',
                'description' => 'Stato dell\'opportunità.',
                'enum' => array_map(
                    fn (OpportunityStatus $status): string => $status->value,
                    OpportunityStatus::cases()
                ),
            ],
            'solo_da_valutare' => [
                'type' => 'boolean',
                'description' => 'Se vero, solo le proposte del sistema e le approvate non ancora inviate: '
                    .'cioè il lavoro in attesa dello studio.',
            ],
        ];
    }

    public function run(User $user, array $arguments): array
    {
        $stato = $this->text($arguments, 'stato', 40);

        $query = GrantOpportunity::query()
            ->visibleTo($user)
            ->with(['client:id,company_name', 'program:id,name,funding_entity,window_closes_at,window_closes_time,deadline_type'])
            ->when(
                filled($arguments['client_id'] ?? null),
                fn ($q) => $q->where(
                    'client_id',
                    $this->requireClient($user, $arguments['client_id'])->id
                )
            )
            ->when(
                OpportunityStatus::tryFrom($stato) !== null,
                fn ($q) => $q->where('status', $stato)
            )
            ->when(
                filter_var($arguments['solo_da_valutare'] ?? false, FILTER_VALIDATE_BOOLEAN),
                fn ($q) => $q->whereIn('status', [
                    OpportunityStatus::PropostaSistema->value,
                    OpportunityStatus::ApprovataStaff->value,
                ])
            )
            ->orderByDesc('score');

        $totale = $query->count();

        $rows = $query
            ->limit(self::MAX_ROWS)
            ->get()
            ->map(fn (GrantOpportunity $opportunity): array => [
                'opportunity_id' => $opportunity->id,
                'client_id' => $opportunity->client_id,
                'client_name' => $opportunity->client->company_name ?? null,
                'program_name' => $opportunity->program->name ?? null,
                'funding_entity' => $opportunity->program->funding_entity ?? null,
                'window_closes_at' => $opportunity->program?->window_closes_at?->toDateString(),
                'deadline' => $opportunity->program?->deadlineText(),
                'status' => $opportunity->status->value,
                'status_label' => $opportunity->status->label(),
                'score' => $opportunity->score,
                'reasons' => $opportunity->reasonLines(),
                'sent_at' => $opportunity->sent_at?->toDateString(),
                'client_decision_at' => $opportunity->client_decision_at?->toDateString(),
                'link' => $this->link('clients.opportunities.index', $opportunity->client_id),
            ])
            ->values()
            ->all();

        return [
            'tool' => $this->name(),
            'total' => $totale,
            'truncated' => $totale > count($rows),
            'opportunities' => $rows,
        ];
    }
}
