<?php

namespace App\Http\Resources\ClientArea;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use RuntimeException;

/**
 * La bussola, semplificata per il cliente.
 *
 * Non espone tre numeri per capitolo come la vista interna: al cliente serve
 * sapere **quanto ha speso di ammissibile e cosa manca**, non la distinzione
 * fra confermato e in verifica, che riguarda il lavoro dello studio.
 *
 * Le regole del bando diventano frasi: «Per completare il progetto servono
 * ancora fatture di Comunicazione e marketing per circa 8.900 euro». Il
 * testo del bando ci sta, la gravità interna e il nome tecnico della regola
 * no.
 *
 * Non estende ClientAreaResource perché la bussola non è un modello: è il
 * risultato di un calcolo. Il controllo sulle chiavi vietate c'è comunque.
 */
class CompassResource extends JsonResource
{
    /**
     * @param  array<string, mixed>  $compass
     */
    public function __construct(private readonly array $compass)
    {
        parent::__construct($compass);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $totals = $this->compass['totals'] ?? [];

        $payload = [
            'has_plan' => (bool) ($this->compass['has_plan'] ?? false),

            'planned' => $totals['planned'] ?? 0.0,

            /*
             * Un solo numero per «speso», non due.
             *
             * La distinzione fra confermato e in verifica è lavoro dello
             * studio: al cliente che ha mandato le fatture interessa sapere
             * che sono arrivate. Mostrargliele separate lo porterebbe a
             * chiedere perché le sue fatture non sono ancora «confermate»,
             * che è una domanda sul nostro processo, non sul suo progetto.
             */
            'spent' => round(
                (float) ($totals['confirmed'] ?? 0) + (float) ($totals['pending'] ?? 0),
                2
            ),

            'remaining' => $totals['remaining'] ?? 0.0,
            'expected_invoices' => $totals['expected'] ?? 0.0,
            'progress_percent' => $totals['progress_percent'] ?? null,

            'categories' => array_map(
                fn (array $category): array => [
                    'name' => $category['name'],
                    'planned' => $category['planned'],
                    'spent' => round(
                        (float) $category['confirmed'] + (float) $category['pending'],
                        2
                    ),
                    'remaining' => $category['remaining'],
                    'progress_percent' => $category['progress_percent'],
                ],
                $this->compass['categories'] ?? []
            ),

            // Le regole non rispettate, come frasi con il numero.
            'todo_messages' => $this->todoMessages(),
        ];

        $leaked = array_intersect(array_keys($payload), ClientAreaResource::forbiddenKeys());

        if ($leaked !== []) {
            throw new RuntimeException(sprintf(
                'La bussola del cliente esporrebbe campi riservati: %s.',
                implode(', ', $leaked)
            ));
        }

        return $payload;
    }

    /**
     * Cosa manca, detto al cliente.
     *
     * Solo le regole NON rispettate: elencare anche quelle a posto
     * trasformerebbe la pagina in un documento normativo che nessuno legge.
     *
     * @return array<int, string>
     */
    private function todoMessages(): array
    {
        $messages = [];

        foreach ($this->compass['rules'] ?? [] as $rule) {
            if ($rule['satisfied'] ?? false) {
                continue;
            }

            // Una regola che il sistema non ha potuto verificare non si
            // gira al cliente: è un problema di configurazione nostro.
            if ($rule['not_evaluated'] ?? false) {
                continue;
            }

            $messages[] = trim((string) $rule['message'].' '.(string) ($rule['detail'] ?? ''));
        }

        // Le fatture non pagate: è un'azione del cliente, e va detta.
        $unpaid = $this->compass['payments']['unpaid'] ?? [];

        if ($unpaid !== []) {
            $messages[] = count($unpaid) === 1
                ? 'C\'è una fattura per cui non risulta il pagamento. Per rendicontarla serve la prova del bonifico.'
                : 'Ci sono '.count($unpaid).' fatture per cui non risulta il pagamento. Per rendicontarle serve la prova del bonifico.';
        }

        return $messages;
    }
}
