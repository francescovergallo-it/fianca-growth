<?php

namespace App\Services\Ai\Assistant\ClientTools;

use App\Http\Resources\ClientArea\ApplicationSummaryResource;
use App\Models\GrantApplication;
use App\Models\User;

/**
 * Le pratiche dell'azienda che sta chiedendo.
 *
 * Il payload è quello di `ApplicationSummaryResource`, la stessa Resource che
 * costruisce l'elenco nell'Area Cliente: stato in linguaggio semplice, date,
 * e gli importi dell'agevolazione — che sono soldi suoi. Fuori restano
 * l'importo dell'intervento dello studio, le note interne e lo stato
 * dell'analisi AI, perché quella Resource non li espone.
 */
class LeMiePratiche extends BaseClientTool
{
    public function name(): string
    {
        return 'le_mie_pratiche';
    }

    public function description(): string
    {
        return 'Elenco delle pratiche di finanza agevolata della tua azienda, con lo stato '
            .'in cui si trovano, le date importanti e gli importi del contributo. '
            .'Usalo per «a che punto sono le mie domande», «quale contributo mi è stato '
            .'concesso», «quando scade la rendicontazione».';
    }

    public function parameters(): array
    {
        return [
            'solo_aperte' => [
                'type' => 'boolean',
                'description' => 'Se vero, solo le pratiche ancora in corso.',
            ],
            'pratica' => [
                'type' => 'string',
                'description' => 'Codice di una singola pratica, se la domanda ne nomina una.',
            ],
        ];
    }

    public function run(User $user, array $arguments): array
    {
        $soloAperte = filter_var($arguments['solo_aperte'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $riferimento = $arguments['pratica'] ?? null;

        $query = $this->ownApplications($user)
            ->with('program:id,name,funding_entity')
            ->when($soloAperte, fn ($q) => $q->open())
            ->orderByDesc('id');

        if (filled($riferimento)) {
            $pratica = $this->ownApplication($user, $riferimento);

            /*
             * Una pratica che non è sua non è «non trovata» con un messaggio
             * diverso: è non trovata. La distinzione fra «non esiste» e «non è
             * tua» direbbe al cliente che quel codice esiste da qualche parte.
             */
            if ($pratica === null) {
                return [
                    'tool' => $this->name(),
                    'total' => 0,
                    'truncated' => false,
                    'applications' => [],
                    'nota' => sprintf('Non ho trovato una pratica «%s» fra le tue.', $riferimento),
                ];
            }

            $query->whereKey($pratica->id);
        }

        $pratiche = $query->limit(self::MAX_ROWS)->get();

        return [
            'tool' => $this->name(),
            'filters' => [
                'solo_aperte' => $soloAperte,
                'pratica' => filled($riferimento) ? (string) $riferimento : null,
            ],
            'total' => $pratiche->count(),
            'truncated' => $pratiche->count() >= self::MAX_ROWS,
            'applications' => $pratiche
                ->map(fn (GrantApplication $pratica): array => array_merge(
                    (new ApplicationSummaryResource($pratica))->resolve(),
                    [
                        // Il `client_id` serve alla rete di sicurezza della
                        // base, che verifica che da qui non escano aziende
                        // estranee. Senza, il controllo non avrebbe niente da
                        // guardare e passerebbe sempre.
                        'client_id' => $pratica->client_id,
                        'link' => $this->clientLink('client-area.applications.show', $pratica->id),
                    ]
                ))
                ->values()
                ->all(),
        ];
    }
}
