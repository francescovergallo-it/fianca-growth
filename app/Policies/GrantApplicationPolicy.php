<?php

namespace App\Policies;

use App\Models\GrantApplication;
use App\Models\User;

/**
 * Negazione di default. L'admin passa da Gate::before.
 *
 * La pratica è una risorsa DEL CLIENTE: la visibilità segue le assegnazioni,
 * esattamente come per clienti e progetti. Un utente cliente vede solo le
 * pratiche della propria azienda.
 */
class GrantApplicationPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isStaff() || $user->isClientUser();
    }

    public function view(User $user, GrantApplication $application): bool
    {
        return $this->belongsToVisibleClient($user, $application);
    }

    public function create(User $user): bool
    {
        return $user->canWrite();
    }

    public function update(User $user, GrantApplication $application): bool
    {
        return $user->canWrite() && $this->belongsToVisibleClient($user, $application);
    }

    /**
     * Fare avanzare la pratica è un atto di gestione, non di consultazione.
     */
    public function transition(User $user, GrantApplication $application): bool
    {
        return $this->update($user, $application);
    }

    /**
     * Superare un «Blocco» del bando può far perdere contributo: lo decide
     * solo chi amministra, su una pratica che può vedere.
     */
    public function overrideRules(User $user, GrantApplication $application): bool
    {
        return $user->canAdminister() && $this->belongsToVisibleClient($user, $application);
    }

    public function delete(User $user, GrantApplication $application): bool
    {
        return $user->canWrite() && $this->belongsToVisibleClient($user, $application);
    }

    /**
     * Export della singola pratica: ammesso anche al viewer, coerentemente
     * con la scelta fatta su clienti e progetti.
     */
    public function export(User $user, GrantApplication $application): bool
    {
        return $this->view($user, $application);
    }

    public function exportBulk(User $user): bool
    {
        return $user->canWrite();
    }

    private function belongsToVisibleClient(User $user, GrantApplication $application): bool
    {
        if ($user->isClientUser()) {
            return $user->client_id !== null
                && (int) $user->client_id === (int) $application->client_id;
        }

        if (! $user->isStaff()) {
            return false;
        }

        $visible = $user->visibleClientIds();

        // null = nessun limite (admin).
        if ($visible === null) {
            return true;
        }

        return in_array(
            (int) $application->client_id,
            array_map('intval', $visible),
            true
        );
    }
}
