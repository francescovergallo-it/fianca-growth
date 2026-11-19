<?php

namespace App\Services\Ai\Assistant;

use App\Models\User;
use App\Services\Ai\Assistant\Contracts\ToolCatalogue;
use App\Services\Ai\Assistant\Tools\AvvisiAperti;
use App\Services\Ai\Assistant\Tools\AzioniProgrammateVsEseguite;
use App\Services\Ai\Assistant\Tools\BaseTool;
use App\Services\Ai\Assistant\Tools\BussolaPratica;
use App\Services\Ai\Assistant\Tools\CercaClienti;
use App\Services\Ai\Assistant\Tools\DocumentiMancanti;
use App\Services\Ai\Assistant\Tools\KpiPortafoglio;
use App\Services\Ai\Assistant\Tools\Opportunita;
use App\Services\Ai\Assistant\Tools\OrePianificateVsConsuntivate;
use App\Services\Ai\Assistant\Tools\Ritardi;
use App\Services\Ai\Assistant\Tools\Scadenze;
use App\Services\Ai\Assistant\Tools\StatoPratiche;
use App\Services\Ai\Assistant\Tools\StatoProgetto;
use RuntimeException;

/**
 * Il catalogo degli strumenti che l'assistente può chiamare.
 *
 * **Questo elenco è il limite di ciò che l'assistente sa fare**, e questa è la
 * proprietà di sicurezza principale di tutta la fase: un nome di strumento che
 * non è qui non fa niente, qualunque cosa il prompt chieda. Non esiste una via
 * per cui un messaggio ben costruito ottenga una lettura non prevista, perché
 * non c'è niente che costruisca query a partire dal testo.
 *
 * `CLASSES` è una costante e non una scansione della cartella: un file
 * copiato per sbaglio in `Tools/` non diventa uno strumento, e aggiungerne uno
 * è un gesto esplicito che si vede nel diff.
 */
class ToolRegistry implements ToolCatalogue
{
    /**
     * @var array<int, class-string<BaseTool>>
     */
    public const CLASSES = [
        CercaClienti::class,
        StatoProgetto::class,
        AzioniProgrammateVsEseguite::class,
        Ritardi::class,
        OrePianificateVsConsuntivate::class,
        StatoPratiche::class,
        BussolaPratica::class,
        Scadenze::class,
        AvvisiAperti::class,
        DocumentiMancanti::class,
        Opportunita::class,
        KpiPortafoglio::class,
    ];

    /**
     * @return array<string, BaseTool>
     */
    public function all(): array
    {
        $tools = [];

        foreach (self::CLASSES as $class) {
            /** @var BaseTool $tool */
            $tool = app($class);

            $tools[$tool->name()] = $tool;
        }

        return $tools;
    }

    public function find(string $name): ?BaseTool
    {
        return $this->all()[$name] ?? null;
    }

    public function has(string $name): bool
    {
        return $this->find($name) !== null;
    }

    /**
     * Esegue uno strumento per conto di un utente.
     *
     * `$user` arriva dalla sessione del chiamante, **mai dal prompt**: è il
     * punto in cui l'isolamento fra clienti diventa una proprietà del codice
     * e non una promessa nelle istruzioni di sistema.
     *
     * Uno strumento sconosciuto è un errore leggibile, non un fallimento
     * silenzioso: il modello lo riceve e può correggersi, invece di
     * rispondere come se la lettura fosse andata a vuoto.
     *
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

    /**
     * Il catalogo come lo vede il modello.
     *
     * Formato pensato per essere messo nelle istruzioni di sistema: nome,
     * a cosa serve, parametri. Non è la dichiarazione di function calling di
     * un provider specifico, perché la scelta di quale strumento chiamare
     * passa da una risposta JSON validata in PHP — vedi
     * `AssistantConversationService`.
     *
     * @return array<int, array<string, mixed>>
     */
    public function catalogue(): array
    {
        $catalogue = [];

        foreach ($this->all() as $tool) {
            $catalogue[] = [
                'name' => $tool->name(),
                'description' => $tool->description(),
                'parameters' => $tool->parameters(),
            ];
        }

        return $catalogue;
    }

    /**
     * Il catalogo come testo, per le istruzioni di sistema.
     */
    public function catalogueAsText(): string
    {
        $lines = [];

        foreach ($this->all() as $tool) {
            $lines[] = sprintf('- %s: %s', $tool->name(), $tool->description());

            foreach ($tool->parameters() as $parameter => $definition) {
                $lines[] = sprintf(
                    '    %s (%s%s): %s%s',
                    $parameter,
                    $definition['type'],
                    ($definition['required'] ?? false) ? ', obbligatorio' : '',
                    $definition['description'],
                    isset($definition['enum'])
                        ? ' Valori ammessi: '.implode(', ', $definition['enum']).'.'
                        : ''
                );
            }
        }

        return implode("\n", $lines);
    }
}
