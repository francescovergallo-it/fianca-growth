<?php

namespace App\Services\Ai\Assistant\Contracts;

use App\Models\User;

/**
 * Uno strumento di lettura che l'assistente può chiamare.
 *
 * L'assistente **non scrive SQL e non legge il database**. Dice soltanto il
 * nome di uno strumento e i parametri; a eseguire la query è PHP, che applica
 * `visibleTo($user)` e le policy. La differenza non è di stile: un modello a
 * cui si lascia comporre una query può essere persuaso a comporne un'altra,
 * mentre un nome di strumento che non esiste nel catalogo non fa niente.
 *
 * Tre conseguenze di questa scelta, tutte volute:
 *
 * - l'insieme delle domande a cui l'assistente può rispondere è **finito e
 *   leggibile**: è questo elenco di classi;
 * - ogni risposta è **verificabile**, perché lo strumento restituisce i
 *   record con i loro link;
 * - un prompt che chiede di ignorare le istruzioni non ha niente su cui
 *   agire, perché l'utente con cui la query viene filtrata non arriva dal
 *   prompt ma dalla sessione.
 */
interface AssistantTool
{
    /**
     * Nome con cui l'assistente lo invoca. Minuscolo, senza spazi.
     */
    public function name(): string;

    /**
     * A cosa serve, scritto per il modello che deve scegliere.
     *
     * È la parte che decide se lo strumento verrà usato al momento giusto:
     * una descrizione vaga porta il modello a chiamare lo strumento sbagliato
     * e a rispondere con dati che non c'entrano.
     */
    public function description(): string;

    /**
     * Parametri accettati, come schema.
     *
     * @return array<string, array{type: string, description: string, required?: bool, enum?: array<int, string>}>
     */
    public function parameters(): array;

    /**
     * Esegue la lettura per quell'utente.
     *
     * `$user` arriva dalla sessione, mai dal prompt: è il punto in cui
     * l'isolamento fra clienti diventa strutturale invece che una promessa
     * nelle istruzioni di sistema.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function run(User $user, array $arguments): array;
}
