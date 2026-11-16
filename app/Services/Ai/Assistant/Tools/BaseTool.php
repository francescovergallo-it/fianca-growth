<?php

namespace App\Services\Ai\Assistant\Tools;

use App\Models\Client;
use App\Models\GrantApplication;
use App\Models\Project;
use App\Models\User;
use App\Services\Ai\Assistant\Contracts\AssistantTool;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * Base degli strumenti dell'assistente.
 *
 * Qui sta la **rete di sicurezza strutturale**: `execute()` esegue lo
 * strumento e poi attraversa ricorsivamente il risultato, verificando che
 * ogni `client_id` che ne esce appartenga ai clienti visibili all'utente. Se
 * non è così solleva, invece di restituire il dato.
 *
 * È lo stesso ragionamento dell'allowlist dell'Area Cliente: il filtro nelle
 * query è la difesa, questo controllo è ciò che fa fallire in modo rumoroso
 * il giorno in cui uno strumento nuovo dimentica il filtro. Senza, un errore
 * del genere produce una risposta plausibile — l'assistente racconta
 * tranquillamente i dati di un'azienda che l'operatore non segue — e non si
 * nota.
 *
 * Il controllo gira **anche in produzione**, non solo nei test. Una risposta
 * mancante si nota subito; un dato uscito di troppo no.
 */
abstract class BaseTool implements AssistantTool
{
    /**
     * Numero massimo di righe restituite da uno strumento.
     *
     * Non è una paginazione: è il limite oltre il quale la risposta non serve
     * più a nessuno. Un elenco di 400 righe passato a un modello costa token
     * e produce un riassunto peggiore di quello su 50, e chi ha bisogno
     * dell'elenco intero apre la pagina.
     */
    public const MAX_ROWS = 50;

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function execute(User $user, array $arguments): array
    {
        $result = $this->run($user, $arguments);

        $this->assertNoForeignClientData($user, $result);

        return $result;
    }

    /**
     * Verifica che nel risultato non ci siano dati di clienti non visibili.
     *
     * @param  array<string, mixed>  $result
     */
    protected function assertNoForeignClientData(User $user, array $result): void
    {
        $visible = $user->visibleClientIds();

        // null = admin, nessun limite: non c'è niente da verificare.
        if ($visible === null) {
            return;
        }

        $allowed = array_map('intval', $visible);
        $found = [];

        $walk = function ($node) use (&$walk, &$found): void {
            if (! is_array($node)) {
                return;
            }

            foreach ($node as $key => $value) {
                if ($key === 'client_id' && $value !== null) {
                    $found[] = (int) $value;
                }

                $walk($value);
            }
        };

        $walk($result);

        $estranei = array_values(array_unique(array_diff($found, $allowed)));

        if ($estranei !== []) {
            throw new RuntimeException(sprintf(
                'Lo strumento «%s» ha prodotto dati dei clienti %s, non visibili a questo utente. '
                .'Manca un filtro visibleTo().',
                $this->name(),
                implode(', ', $estranei)
            ));
        }
    }

    /**
     * Commesse visibili all'utente.
     *
     * @return Builder<Project>
     */
    protected function visibleProjects(User $user)
    {
        return Project::query()->visibleTo($user);
    }

    /**
     * Clienti visibili all'utente.
     *
     * @return Builder<Client>
     */
    protected function visibleClients(User $user)
    {
        return Client::query()->visibleTo($user);
    }

    /**
     * Pratiche visibili all'utente.
     *
     * @return Builder<GrantApplication>
     */
    protected function visibleApplications(User $user)
    {
        return GrantApplication::query()->visibleTo($user);
    }

    /**
     * Una commessa visibile, o un errore leggibile.
     *
     * Il messaggio dice «non trovata», non «non autorizzato»: la seconda
     * formulazione confermerebbe all'assistente — e quindi all'utente — che
     * quella commessa esiste. Non è una sottigliezza: la domanda «parlami del
     * progetto 47» non deve poter diventare un modo di scoprire quali id
     * esistono.
     */
    protected function requireProject(User $user, mixed $projectId): Project
    {
        $project = $this->visibleProjects($user)
            ->whereKey((int) $projectId)
            ->with(['client:id,company_name'])
            ->first();

        if ($project === null) {
            throw new RuntimeException(
                'Commessa non trovata fra quelle che puoi consultare.'
            );
        }

        return $project;
    }

    protected function requireApplication(User $user, mixed $applicationId): GrantApplication
    {
        $application = $this->visibleApplications($user)
            ->whereKey((int) $applicationId)
            ->with(['client:id,company_name', 'program:id,name'])
            ->first();

        if ($application === null) {
            throw new RuntimeException(
                'Pratica non trovata fra quelle che puoi consultare.'
            );
        }

        return $application;
    }

    protected function requireClient(User $user, mixed $clientId): Client
    {
        $client = $this->visibleClients($user)->whereKey((int) $clientId)->first();

        if ($client === null) {
            throw new RuntimeException(
                'Azienda non trovata fra quelle che puoi consultare.'
            );
        }

        return $client;
    }

    /**
     * Link alla pagina di un record.
     *
     * Ogni riga che lo strumento restituisce porta il suo link, perché la
     * risposta dell'assistente deve essere **verificabile**: senza il
     * riferimento, chi legge non ha modo di controllare da dove venga un
     * numero, e un numero che non si può controllare non si usa per
     * decidere.
     */
    protected function link(string $routeName, int|string ...$parameters): ?string
    {
        if (! app('router')->has($routeName)) {
            return null;
        }

        return route($routeName, $parameters);
    }

    /**
     * Una data da un argomento, o null.
     *
     * Gli argomenti arrivano da un modello: una data può essere qualunque
     * cosa. Un valore non interpretabile diventa null invece di propagarsi
     * nella query, dove produrrebbe un filtro casuale.
     */
    protected function date(array $arguments, string $key): ?string
    {
        $value = $arguments[$key] ?? null;

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Un intero positivo da un argomento, con limite.
     */
    protected function positiveInt(array $arguments, string $key, int $default = 0, int $max = 365): int
    {
        $value = (int) ($arguments[$key] ?? $default);

        return $value <= 0 ? $default : min($value, $max);
    }

    /**
     * Una stringa ripulita da un argomento.
     */
    protected function text(array $arguments, string $key, int $maxLength = 200): string
    {
        return mb_substr(trim((string) ($arguments[$key] ?? '')), 0, $maxLength);
    }
}
