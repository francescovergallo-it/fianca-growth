<?php

namespace App\Enums;

/**
 * Come avvisare i clienti quando cambiano i documenti di un bando.
 */
enum ClientNotice: string
{
    case None = 'none';
    case Platform = 'platform';
    case PlatformAndEmail = 'platform_email';
}
