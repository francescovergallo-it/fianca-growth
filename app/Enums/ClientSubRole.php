<?php

namespace App\Enums;

/**
 * Sotto-ruolo degli utenti con ruolo `client` appartenenti alla stessa azienda.
 *
 * PREDISPOSIZIONE: la colonna esiste e le policy la leggono, ma in Fase 1 tutti
 * gli utenti cliente sono equivalenti (sotto-ruolo nullo). L'invito dei colleghi
 * da parte del `client_owner` si attiva con l'Area Cliente (Fase 4).
 */
enum ClientSubRole: string
{
    case Owner = 'client_owner';
    case Member = 'client_member';

    public function label(): string
    {
        return match ($this) {
            self::Owner => 'Referente aziendale',
            self::Member => 'Collaboratore aziendale',
        };
    }

    public function canInviteColleagues(): bool
    {
        return $this === self::Owner;
    }
}
