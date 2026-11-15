<?php

namespace App\Policies;

use App\Models\Client;
use App\Models\User;

/**
 * Negazione di default: ogni metodo deve dire esplicitamente di sì.
 * L'admin è gestito da Gate::before in AppServiceProvider.
 */
class ClientPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isStaff();
    }

    public function view(User $user, Client $client): bool
    {
        return $user->isStaff() && $this->isAssigned($user, $client);
    }

    public function create(User $user): bool
    {
        return $user->canWrite();
    }

    public function update(User $user, Client $client): bool
    {
        return $user->canWrite() && $this->isAssigned($user, $client);
    }

    public function delete(User $user, Client $client): bool
    {
        return $user->canWrite() && $this->isAssigned($user, $client);
    }

    /**
     * Export della singola scheda cliente: ammesso anche al viewer.
     */
    public function export(User $user, Client $client): bool
    {
        return $this->view($user, $client);
    }

    /**
     * Export massivi e aggregati: non ammessi al viewer.
     */
    public function exportBulk(User $user): bool
    {
        return $user->canWrite();
    }

    private function isAssigned(User $user, Client $client): bool
    {
        $visible = $user->visibleClientIds();

        // null = nessun limite (admin)
        if ($visible === null) {
            return true;
        }

        return in_array((int) $client->id, array_map('intval', $visible), true);
    }
}
