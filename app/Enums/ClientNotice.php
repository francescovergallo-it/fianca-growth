<?php

namespace App\Enums;

/**
 * Come avvisare il cliente: solo in piattaforma, o anche nel riepilogo email.
 */
enum ClientNotice: string
{
    case None = 'none';
    case Platform = 'platform';
    case PlatformAndEmail = 'platform_email';

    /** La scelta di chi invia un messaggio: qui «non avvisare» non c'è. */
    public static function rule(): string
    {
        return 'in:'.self::Platform->value.','.self::PlatformAndEmail->value;
    }

    /** Senza una scelta vale il comportamento di sempre: entra nel riepilogo. */
    public static function wantsEmail(?string $choice): bool
    {
        return $choice !== self::Platform->value;
    }
}
