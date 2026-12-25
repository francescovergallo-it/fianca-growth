<?php

namespace App\Policies;

use App\Models\GrantProgram;
use App\Models\User;

/**
 * Negazione di default: ogni metodo deve dire esplicitamente di sì.
 * L'admin passa da Gate::before in AppServiceProvider.
 *
 * ASSUNZIONE IN ATTESA DI CONFERMA [CHIEDERE]: il catalogo dei bandi lo
 * SCRIVE solo l'amministratore; operatori e sola lettura lo consultano.
 *
 * Il motivo di questa scelta prudente: un capitolo di spesa o una percentuale
 * sbagliata nel catalogo non si vede subito, si vede in rendicontazione, su
 * tutte le pratiche collegate insieme. Allargare il permesso dopo è una riga;
 * riparare un catalogo corrotto no.
 *
 * La validazione del bando (`validate`) non viene dal ruolo ma dal permesso
 * «Valida bandi», che un amministratore dà a una persona, anche a se stesso.
 */
class GrantProgramPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isStaff();
    }

    public function view(User $user, GrantProgram $program): bool
    {
        return $user->isStaff();
    }

    public function create(User $user): bool
    {
        return $user->canAdminister();
    }

    /**
     * Aggiungere una bozza mentre si crea una pratica.
     *
     * Chi scrive può proporre un bando che manca: nasce spento e «da
     * validare», non arriva ai clienti e lo controlla chi amministra.
     */
    public function propose(User $user): bool
    {
        return $user->isStaff() && $user->canWrite();
    }

    /**
     * Scrivere sul catalogo nel suo insieme: censimento delle spese,
     * tolleranze, unioni di voci.
     *
     * Un'abilità senza modello, apposta. Prima questi punti chiamavano
     * `update` con la sola classe: `update` vuole un bando preciso, e per
     * chiunque non fosse admin la chiamata andava in errore (500) invece di
     * rispondere «non hai il permesso» (403). Con l'admin non si vedeva,
     * perché `Gate::before` risponde prima.
     */
    public function manageCatalog(User $user): bool
    {
        return $user->canAdminister();
    }

    public function update(User $user, GrantProgram $program): bool
    {
        return $user->canAdminister();
    }

    public function delete(User $user, GrantProgram $program): bool
    {
        // Un bando con pratiche collegate non si elimina: si disattiva.
        // La verifica del collegamento sta nel service, qui c'è solo il ruolo.
        return $user->canAdminister();
    }

    /**
     * Dichiarare che i dati del bando sono stati verificati su fonte.
     */
    public function validate(User $user, GrantProgram $program): bool
    {
        return $user->canValidateGrants();
    }
}
