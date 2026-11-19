<?php

namespace App\Services\Ai\Assistant\ClientTools;

use App\Http\Resources\ClientArea\RequiredDocumentResource;
use App\Models\User;
use App\Services\Grants\GrantApplicationService;

/**
 * I documenti che l'azienda deve ancora mandare.
 *
 * È la domanda numero uno del cliente — «cosa vi serve da me» — e oggi la
 * risposta arriva per telefono o per email, cioè dalla memoria di una
 * persona.
 *
 * Le scadenze dei documenti si ricontrollano prima di rispondere, come fa la
 * pagina della pratica: un requisito soddisfatto da una visura scaduta ieri
 * risulterebbe a posto, e il cliente lo scoprirebbe quando la pratica si
 * blocca.
 */
class CosaDevoMandare extends BaseClientTool
{
    public function __construct(private readonly GrantApplicationService $applications) {}

    public function name(): string
    {
        return 'cosa_devo_mandare';
    }

    public function description(): string
    {
        return 'I documenti che la tua azienda deve ancora inviare, con le scadenze, le '
            .'istruzioni e il motivo di eventuali rifiuti. '
            .'Usalo per «cosa vi serve da me», «quali documenti mancano», «perché mi è '
            .'stato rifiutato un documento».';
    }

    public function parameters(): array
    {
        return [
            'pratica' => [
                'type' => 'string',
                'description' => 'Codice di una pratica, se la domanda riguarda una sola.',
            ],
            'solo_mancanti' => [
                'type' => 'boolean',
                'description' => 'Se vero, solo i documenti non ancora a posto. Vero per default.',
            ],
        ];
    }

    public function run(User $user, array $arguments): array
    {
        $soloMancanti = filter_var(
            $arguments['solo_mancanti'] ?? true,
            FILTER_VALIDATE_BOOLEAN
        );

        $riferimento = $arguments['pratica'] ?? null;

        $query = $this->ownApplications($user)
            ->open()
            ->with(['program:id,name', 'documents.documentType', 'documents.clientDocument', 'documents.requirement']);

        if (filled($riferimento)) {
            $pratica = $this->ownApplication($user, $riferimento);

            if ($pratica === null) {
                return [
                    'tool' => $this->name(),
                    'total' => 0,
                    'applications' => [],
                    'nota' => sprintf('Non ho trovato una pratica «%s» fra le tue.', $riferimento),
                ];
            }

            $query->whereKey($pratica->id);
        }

        $righe = [];
        $totale = 0;

        foreach ($query->limit(self::MAX_ROWS)->get() as $pratica) {
            // Come nella pagina della pratica: le scadenze passano senza che
            // nessuno tocchi niente.
            $this->applications->refreshDocumentStatuses($pratica);
            $pratica->load(['documents.documentType', 'documents.clientDocument', 'documents.requirement']);

            $documenti = $pratica->documents
                ->when($soloMancanti, fn ($collection) => $collection->filter(
                    fn ($documento): bool => ! $documento->isSatisfied()
                ))
                ->values();

            if ($documenti->isEmpty()) {
                continue;
            }

            $totale += $documenti->count();

            $righe[] = [
                'client_id' => $pratica->client_id,
                'application_code' => $pratica->code,
                'program_name' => $pratica->program->name ?? null,
                'link' => $this->clientLink('client-area.applications.show', $pratica->id),
                'documents' => RequiredDocumentResource::collection($documenti)->resolve(),
            ];
        }

        return [
            'tool' => $this->name(),
            'filters' => [
                'solo_mancanti' => $soloMancanti,
                'pratica' => filled($riferimento) ? (string) $riferimento : null,
            ],

            /*
             * Zero si dichiara, non si lascia dedurre da un elenco vuoto.
             *
             * «Non manca niente» è una risposta utile; una lista vuota, per
             * chi legge, è indistinguibile da una domanda capita male.
             */
            'total' => $totale,
            'applications' => $righe,
            'nota' => $totale === 0 && $righe === []
                ? 'Non risultano documenti da mandare: siamo a posto.'
                : null,
        ];
    }
}
