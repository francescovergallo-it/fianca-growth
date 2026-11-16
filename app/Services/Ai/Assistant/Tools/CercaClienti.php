<?php

namespace App\Services\Ai\Assistant\Tools;

use App\Models\Client;
use App\Models\GrantApplication;
use App\Models\User;

/**
 * Cerca aziende fra quelle visibili all'utente.
 *
 * È lo strumento con cui l'assistente risolve un nome in un id: la domanda
 * «riassumi lo stato di tutti i progetti di FBA» comincia da qui, perché
 * «FBA» non è un id e nessuno degli altri strumenti sa cosa farne.
 */
class CercaClienti extends BaseTool
{
    public function name(): string
    {
        return 'cerca_clienti';
    }

    public function description(): string
    {
        return 'Cerca le aziende per nome, provincia, codice ATECO o dimensione. '
            .'Usalo per primo quando l\'utente nomina un\'azienda invece di indicarne l\'id: '
            .'restituisce l\'id che gli altri strumenti richiedono.';
    }

    public function parameters(): array
    {
        return [
            'nome' => [
                'type' => 'string',
                'description' => 'Parte del nome dell\'azienda. Anche parziale.',
            ],
            'provincia' => [
                'type' => 'string',
                'description' => 'Sigla della provincia, due lettere (es. TA).',
            ],
            'ateco' => [
                'type' => 'string',
                'description' => 'Codice ATECO, anche parziale (es. 25 per la metalmeccanica).',
            ],
            'dimensione' => [
                'type' => 'string',
                'description' => 'Dimensione d\'impresa.',
                'enum' => ['micro', 'piccola', 'media', 'grande'],
            ],
            'solo_con_pratiche_aperte' => [
                'type' => 'boolean',
                'description' => 'Se vero, solo le aziende con almeno una pratica aperta.',
            ],
        ];
    }

    public function run(User $user, array $arguments): array
    {
        $nome = $this->text($arguments, 'nome');
        $provincia = mb_strtoupper($this->text($arguments, 'provincia', 2));
        $ateco = $this->text($arguments, 'ateco', 20);
        $dimensione = $this->text($arguments, 'dimensione', 20);
        // Stessa ragione: si rimanda solo cio' che e' stato applicato.
        $dimensione = in_array($dimensione, ['micro', 'piccola', 'media', 'grande'], true)
            ? $dimensione
            : '';
        $soloAperte = filter_var($arguments['solo_con_pratiche_aperte'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $query = $this->visibleClients($user)
            ->when($nome !== '', fn ($q) => $q->where('company_name', 'like', '%'.$nome.'%'))
            ->when($provincia !== '', fn ($q) => $q->where('province', $provincia))
            ->when($ateco !== '', fn ($q) => $q->where('ateco_code', 'like', $ateco.'%'))
            ->when($dimensione !== '', fn ($q) => $q->where('company_size', $dimensione))
            /*
             * Sottoquery tipata invece di `whereHas` con una closure: una
             * closure su una relazione riceve un builder generico, su cui
             * l'analisi statica non puo' verificare che lo scope esista.
             */
            ->when($soloAperte, fn ($q) => $q->whereIn(
                'id',
                GrantApplication::query()->open()->select('client_id')
            ))
            ->withCount([
                'grantApplications as open_applications_count' => fn ($q) => $q->open(),
                'projects as projects_count',
            ])
            ->orderBy('company_name');

        $totale = $query->count();

        $rows = $query
            ->limit(self::MAX_ROWS)
            ->get()
            ->map(fn (Client $client): array => [
                'client_id' => $client->id,
                'company_name' => $client->company_name,
                'province' => $client->province,
                'ateco_code' => $client->ateco_code,
                'company_size' => $client->company_size,
                'open_applications' => (int) $client->open_applications_count,
                'projects' => (int) $client->projects_count,
                'link' => $this->link('clients.show', $client->id),
            ])
            ->values()
            ->all();

        return [
            'tool' => $this->name(),
            'filters' => [
                'nome' => $nome ?: null,
                'provincia' => $provincia ?: null,
                'ateco' => $ateco ?: null,
                'dimensione' => $dimensione ?: null,
            ],
            'total' => $totale,
            // Si dichiara quando l'elenco è tagliato: senza, il modello
            // riassumerebbe 50 righe credendole tutte.
            'truncated' => $totale > count($rows),
            'clients' => $rows,
        ];
    }
}
