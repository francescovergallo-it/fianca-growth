<?php

namespace App\Policies;

use App\Models\RadarItem;
use App\Models\User;

/**
 * Chi fa cosa sulla coda del radar.
 *
 * - leggere: tutto lo staff, come il catalogo;
 * - scartare, segnare come visto, rimettere in coda: chi scrive (editor in
 *   su). Uno scarto non tocca il catalogo e si annulla con un clic;
 * - portare nel catalogo: solo chi amministra, come chi crea un bando a
 *   mano (GrantProgramPolicy::create). La promozione È la creazione di un
 *   bando, e il catalogo regge la rendicontazione di tutte le pratiche.
 */
class RadarItemPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isStaff();
    }

    public function view(User $user, RadarItem $item): bool
    {
        return $user->isStaff();
    }

    public function review(User $user, RadarItem $item): bool
    {
        return $user->isStaff() && $user->canWrite();
    }

    public function promote(User $user, RadarItem $item): bool
    {
        return $user->canAdminister();
    }
}
