<?php

namespace App\Policies;

use App\Models\GrantDraft;
use App\Models\User;

/** Una bozza con i dati di un'azienda la vede solo chi vede quell'azienda. */
class GrantDraftPolicy
{
    public function view(User $user, GrantDraft $draft): bool
    {
        if (! $user->isStaff()) {
            return false;
        }

        $visible = $user->visibleClientIds();

        return $draft->client_id === null || $visible === null || in_array((int) $draft->client_id, array_map('intval', $visible), true);
    }

    public function update(User $user, GrantDraft $draft): bool
    {
        return $user->canWrite() && $this->view($user, $draft);
    }

    public function delete(User $user, GrantDraft $draft): bool
    {
        return $this->update($user, $draft) && ($user->isAdmin() || $draft->created_by === $user->id);
    }
}
