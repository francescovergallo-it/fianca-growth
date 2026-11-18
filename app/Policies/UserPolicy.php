<?php

namespace App\Policies;

use App\Models\User;

/**
 * La gestione degli utenti, dei ruoli e delle assegnazioni è riservata a
 * superadmin e admin di studio, abilitati da Gate::before. Qui tutto è negato:
 * serve come barriera esplicita se in futuro Gate::before cambiasse.
 *
 * Un caso ci passa davvero: l'admin di studio su un utente **superadmin**.
 * Gate::before in quel caso si tira indietro e la risposta la dà questa
 * policy — che nega. È il motivo per cui questi `false` non sono decorativi.
 */
class UserPolicy
{
    public function viewAny(User $user): bool
    {
        return false;
    }

    public function view(User $user, User $target): bool
    {
        return false;
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, User $target): bool
    {
        return false;
    }

    public function delete(User $user, User $target): bool
    {
        // Il divieto di eliminare il proprio utente resta nel controller:
        // Gate::before abilita l'admin a prescindere da questa policy.
        return false;
    }

    /**
     * Assegnazione dei clienti a editor e viewer.
     */
    public function assignClients(User $user, User $target): bool
    {
        return false;
    }

    /**
     * Area Configurazioni: SMTP, chiavi API, regole di accesso.
     * Solo admin (via Gate::before).
     */
    public function manageSettings(User $user): bool
    {
        return false;
    }

    /**
     * Registro delle azioni (audit_logs). Solo admin.
     */
    public function viewAudit(User $user): bool
    {
        return false;
    }
}
