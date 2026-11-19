<?php

namespace App\Services\Ai\Assistant;

use App\Models\User;
use App\Services\Ai\Assistant\ClientTools\BaseClientTool;
use App\Services\Ai\Assistant\ClientTools\CosaDevoMandare;
use App\Services\Ai\Assistant\ClientTools\LaMiaSpesa;
use App\Services\Ai\Assistant\ClientTools\LeMiePratiche;
use App\Services\Ai\Assistant\ClientTools\LeMieScadenze;
use App\Services\Ai\Assistant\Contracts\ToolCatalogue;
use RuntimeException;

/**
 * Il catalogo dell'assistente dentro l'Area Cliente.
 *
 * **Quattro strumenti, e sono tutto ciò che l'assistente del cliente sa
 * fare.** Un nome che non è qui non fa niente, qualunque cosa il messaggio
 * chieda: non c'è una via per cui una domanda ben costruita ottenga una
 * lettura non prevista, perché non esiste codice che costruisca query a
 * partire dal testo.
 *
 * Perché un catalogo separato e non quello dello staff filtrato
 * -------------------------------------------------------------
 * Gli strumenti dello staff sono scritti per lo studio: restituiscono le
 * etichette interne degli stati, le regole di bando non soddisfatte, i link
 * alle pagine interne — che per un cliente sono 403. Filtrarli per riga
 * avrebbe lasciato fuori i clienti sbagliati e dentro le parole sbagliate.
 *
 * E ce n'è una seconda, più dura: nel catalogo dello staff esiste
 * `cerca_clienti`. Un cliente non deve avere uno strumento che *cerca fra le
 * aziende*, nemmeno ristretto alla sua: la sola esistenza di quel nome nel
 * catalogo invita a provarci, e un giorno il filtro lo dimentica qualcuno.
 *
 * Qui invece l'azienda non è un parametro. Non c'è `client_id` fra gli
 * argomenti di nessuno dei quattro strumenti: viene dalla sessione, e la
 * domanda «e dell'azienda Rossi come va?» non ha un posto dove finire.
 */
class ClientToolRegistry implements ToolCatalogue
{
    /**
     * @var array<int, class-string<BaseClientTool>>
     */
    public const CLASSES = [
        LeMiePratiche::class,
        CosaDevoMandare::class,
        LaMiaSpesa::class,
        LeMieScadenze::class,
    ];

    /**
     * @return array<string, BaseClientTool>
     */
    public function all(): array
    {
        $tools = [];

        foreach (self::CLASSES as $class) {
            /** @var BaseClientTool $tool */
            $tool = app($class);

            $tools[$tool->name()] = $tool;
        }

        return $tools;
    }

    public function find(string $name): ?BaseClientTool
    {
        return $this->all()[$name] ?? null;
    }

    public function has(string $name): bool
    {
        return $this->find($name) !== null;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function execute(string $name, User $user, array $arguments = []): array
    {
        $tool = $this->find($name);

        if ($tool === null) {
            throw new RuntimeException(sprintf(
                'Lo strumento «%s» non esiste. Disponibili: %s.',
                $name,
                implode(', ', array_keys($this->all()))
            ));
        }

        return $tool->execute($user, $arguments);
    }

    public function catalogueAsText(): string
    {
        $righe = [];

        foreach ($this->all() as $tool) {
            $parametri = [];

            foreach ($tool->parameters() as $nome => $schema) {
                $parametri[] = sprintf('%s (%s): %s', $nome, $schema['type'], $schema['description']);
            }

            $righe[] = sprintf(
                "- %s: %s\n  Parametri: %s",
                $tool->name(),
                $tool->description(),
                $parametri === [] ? 'nessuno' : implode(' | ', $parametri)
            );
        }

        return implode("\n", $righe);
    }
}
