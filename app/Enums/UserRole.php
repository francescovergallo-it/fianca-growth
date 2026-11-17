<?php

namespace App\Enums;

enum UserRole: string
{
    case Admin = 'admin';
    case Editor = 'editor';
    case Viewer = 'viewer';
    case Client = 'client';

    /**
     * Ruoli interni allo studio, con accesso alle pagine della piattaforma.
     *
     * @return array<int, self>
     */
    public static function staff(): array
    {
        return [self::Admin, self::Editor, self::Viewer];
    }

    /**
     * Valori assegnabili dal pannello Utenti.
     *
     * @return array<int, string>
     */
    public static function assignableValues(): array
    {
        return array_map(fn (self $role): string => $role->value, self::cases());
    }

    /**
     * I ruoli per cui il secondo fattore e' OBBLIGATORIO.
     *
     * Admin ed editor: chi puo' scrivere sui dati dei clienti. Scelta del
     * committente, e la ragione sta nella differenza fra i due gruppi — un
     * viewer compromesso espone dati, un editor compromesso li modifica, e
     * una modifica sbagliata su una pratica si scopre in sede di controllo.
     *
     * Per viewer e clienti resta facoltativo: si puo' attivare, non e'
     * imposto.
     *
     * @return array<int, self>
     */
    public static function requiringTwoFactor(): array
    {
        return [self::Admin, self::Editor];
    }

    /**
     * Il secondo fattore e' obbligatorio per questo ruolo?
     */
    public function requiresTwoFactor(): bool
    {
        return in_array($this, self::requiringTwoFactor(), true);
    }

    public function label(): string
    {
        return match ($this) {
            self::Admin => 'Amministratore',
            self::Editor => 'Operatore',
            self::Viewer => 'Sola lettura',
            self::Client => 'Cliente',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Admin => 'Accesso completo su tutti i clienti, gestione utenti e configurazioni.',
            self::Editor => 'Crea e modifica clienti, progetti e pratiche sui soli clienti assegnati.',
            self::Viewer => 'Sola lettura sui clienti assegnati, senza export massivi.',
            self::Client => 'Accede soltanto all\'Area Cliente della propria azienda.',
        };
    }

    public function isStaff(): bool
    {
        return in_array($this, self::staff(), true);
    }

    /**
     * Può creare e modificare dati (sui clienti che gli sono visibili).
     */
    public function canWrite(): bool
    {
        return $this === self::Admin || $this === self::Editor;
    }

    /**
     * La visibilità è limitata ai clienti elencati in client_user_assignments.
     */
    public function isScopedToAssignments(): bool
    {
        return $this === self::Editor || $this === self::Viewer;
    }
}
