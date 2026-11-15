<?php

namespace App\Policies;

use App\Models\Project;
use App\Models\User;

/**
 * Negazione di default: ogni metodo deve dire esplicitamente di sì.
 * L'admin è gestito da Gate::before in AppServiceProvider.
 *
 * Nota: il ruolo `client` non accede alle pagine interne. La sua visibilità
 * sui propri progetti passa dall'Area Cliente (rotte /area-cliente/*), che
 * usa policy e DTO dedicati.
 */
class ProjectPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isStaff();
    }

    public function view(User $user, Project $project): bool
    {
        return $user->isStaff() && $this->isVisible($user, $project);
    }

    public function create(User $user): bool
    {
        return $user->canWrite();
    }

    public function update(User $user, Project $project): bool
    {
        return $user->canWrite() && $this->isVisible($user, $project);
    }

    public function delete(User $user, Project $project): bool
    {
        return $user->canWrite() && $this->isVisible($user, $project);
    }

    /**
     * Export della singola commessa (PDF, Word, XLSX di progetto):
     * ammesso anche al viewer, che però non fa export aggregati.
     */
    public function export(User $user, Project $project): bool
    {
        return $this->view($user, $project);
    }

    /**
     * Export massivi di dashboard e liste.
     */
    public function exportBulk(User $user): bool
    {
        return $user->canWrite();
    }

    /**
     * Gestione della parte finanza agevolata della commessa
     * (riferimento al bando, checklist documenti, importi).
     */
    public function manageGrant(User $user, Project $project): bool
    {
        return $this->update($user, $project);
    }

    /**
     * Invio di email al cliente a partire dalla commessa.
     */
    public function sendEmail(User $user, Project $project): bool
    {
        return $this->update($user, $project);
    }

    /**
     * Avvio di elaborazioni AI (analisi contratto, report, estrazioni).
     * Il ruolo `client` non può mai lanciare analisi AI.
     */
    public function runAi(User $user, Project $project): bool
    {
        return $this->update($user, $project);
    }

    private function isVisible(User $user, Project $project): bool
    {
        $visible = $user->visibleClientIds();

        // null = nessun limite (admin)
        if ($visible === null) {
            return true;
        }

        return in_array((int) $project->client_id, array_map('intval', $visible), true);
    }
}
