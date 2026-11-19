<?php

namespace App\Services\Ai\Assistant\ClientTools;

use App\Http\Resources\ClientArea\CompassResource;
use App\Models\User;
use App\Services\Grants\CompassService;

/**
 * Quanto ha speso l'azienda e cosa manca per completare il progetto.
 *
 * Passa da `CompassResource`, la stessa della pagina della pratica: un solo
 * numero per «speso» invece di due. La distinzione fra confermato e in
 * verifica è lavoro dello studio, e mostrarla porterebbe il cliente a
 * chiedere perché le sue fatture non sono ancora confermate — una domanda sul
 * nostro processo, non sul suo progetto.
 */
class LaMiaSpesa extends BaseClientTool
{
    public function __construct(private readonly CompassService $compass) {}

    public function name(): string
    {
        return 'la_mia_spesa';
    }

    public function description(): string
    {
        return 'Quanto hai speso rispetto al progetto approvato, su una pratica: previsto, '
            .'speso, residuo e cosa serve ancora per completare. '
            .'Usalo per «quanto ho speso», «quanto mi manca da fatturare», «cosa serve '
            .'per chiudere il progetto».';
    }

    public function parameters(): array
    {
        return [
            'pratica' => [
                'type' => 'string',
                'description' => 'Codice della pratica. Se manca, si usa l\'unica pratica aperta '
                    .'se ce n\'è una sola.',
            ],
        ];
    }

    public function run(User $user, array $arguments): array
    {
        $riferimento = $arguments['pratica'] ?? null;

        $pratica = filled($riferimento)
            ? $this->ownApplication($user, $riferimento)
            : null;

        if ($pratica === null && blank($riferimento)) {
            /*
             * Senza codice si risponde solo se non c'è ambiguità.
             *
             * Con due pratiche aperte, scegliere «la più recente» darebbe una
             * risposta precisa sulla pratica sbagliata — ed è il tipo di
             * errore che nessuno verifica, perché i numeri sembrano
             * plausibili. Meglio chiedere quale.
             */
            $aperte = $this->ownApplications($user)->open()->get();

            if ($aperte->count() === 1) {
                $pratica = $aperte->first();
            } else {
                return [
                    'tool' => $this->name(),
                    'nota' => $aperte->isEmpty()
                        ? 'Non risultano pratiche in corso.'
                        : 'Ci sono più pratiche in corso: indica quale, fra '
                            .$aperte->pluck('code')->implode(', ').'.',
                    'applications' => [],
                ];
            }
        }

        if ($pratica === null) {
            return [
                'tool' => $this->name(),
                'nota' => sprintf('Non ho trovato una pratica «%s» fra le tue.', $riferimento),
                'applications' => [],
            ];
        }

        return [
            'tool' => $this->name(),
            'application' => [
                'client_id' => $pratica->client_id,
                'code' => $pratica->code,
                'status_label' => $pratica->status->clientLabel(),
                'link' => $this->clientLink('client-area.applications.show', $pratica->id),
            ],
            'spend' => (new CompassResource($this->compass->forApplication($pratica)))->resolve(),
        ];
    }
}
