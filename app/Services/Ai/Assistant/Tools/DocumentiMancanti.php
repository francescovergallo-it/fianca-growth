<?php

namespace App\Services\Ai\Assistant\Tools;

use App\Models\GrantApplicationDocument;
use App\Models\User;

/**
 * Documenti che mancano o che non sono ancora a posto.
 *
 * Distingue i documenti **obbligatori** da quelli facoltativi, perché solo i
 * primi bloccano il passaggio di stato della pratica: mescolarli farebbe
 * sembrare bloccata una pratica che può andare avanti.
 */
class DocumentiMancanti extends BaseTool
{
    public function name(): string
    {
        return 'documenti_mancanti';
    }

    public function description(): string
    {
        return 'Documenti richiesti dalle pratiche e non ancora a posto: mancanti, richiesti al cliente, '
            .'consegnati ma non verificati, rifiutati. Distingue obbligatori e facoltativi: '
            .'solo gli obbligatori bloccano il passaggio di stato della pratica.';
    }

    public function parameters(): array
    {
        return [
            'client_id' => [
                'type' => 'integer',
                'description' => 'Id dell\'azienda.',
            ],
            'grant_application_id' => [
                'type' => 'integer',
                'description' => 'Id della pratica.',
            ],
            'solo_obbligatori' => [
                'type' => 'boolean',
                'description' => 'Se vero, solo i documenti obbligatori (quelli che bloccano la pratica).',
            ],
        ];
    }

    public function run(User $user, array $arguments): array
    {
        $soloObbligatori = filter_var(
            $arguments['solo_obbligatori'] ?? false,
            FILTER_VALIDATE_BOOLEAN
        );

        $query = GrantApplicationDocument::query()
            /*
             * Sottoquery sulle pratiche visibili.
             *
             * Il filtro di visibilità resta in un posto solo
             * (`GrantApplication::visibleTo`) e il tipo è esplicito: una
             * closure su una relazione riceve un builder generico.
             */
            ->whereIn('grant_application_id', $this->visibleApplications($user)->select('id'))
            ->outstanding()
            // Le fasi chiuse non mancano: non sono ancora state chieste.
            ->inOpenPhases()
            ->when($soloObbligatori, fn ($q) => $q->mandatory())
            ->when(
                filled($arguments['grant_application_id'] ?? null),
                fn ($q) => $q->where(
                    'grant_application_id',
                    $this->requireApplication($user, $arguments['grant_application_id'])->id
                )
            )
            ->when(
                filled($arguments['client_id'] ?? null),
                function ($q) use ($user, $arguments): void {
                    $client = $this->requireClient($user, $arguments['client_id']);

                    $q->whereIn(
                        'grant_application_id',
                        $this->visibleApplications($user)
                            ->where('client_id', $client->id)
                            ->select('id')
                    );
                }
            )
            ->with([
                'application:id,code,client_id',
                'application.client:id,company_name',
                'documentType:id,name',
                'requirement:id,client_instructions',
            ]);

        $totale = $query->count();

        $rows = $query
            ->limit(self::MAX_ROWS)
            ->get()
            ->map(fn (GrantApplicationDocument $document): array => [
                'id' => $document->id,
                'client_id' => $document->application->client_id ?? null,
                'client_name' => $document->application->client->company_name ?? null,
                'application_id' => $document->grant_application_id,
                'application_code' => $document->application->code ?? null,
                'title' => $document->displayTitle(),
                'phase' => $document->phaseLabel(),
                'is_mandatory' => $document->is_mandatory,
                'blocks_progress' => $document->blocksProgress(),
                'status' => $document->status,
                'due_date' => $document->due_date?->toDateString(),
                'link' => $this->link('grant-applications.show', $document->grant_application_id),
            ])
            ->values()
            ->all();

        return [
            'tool' => $this->name(),
            'total' => $totale,
            'truncated' => $totale > count($rows),
            'blocking_count' => count(array_filter($rows, fn (array $r): bool => $r['blocks_progress'])),
            'documents' => $rows,
        ];
    }
}
