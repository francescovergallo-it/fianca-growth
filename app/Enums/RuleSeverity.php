<?php

namespace App\Enums;

/**
 * Gravità di una regola violata.
 *
 * `Blocking` non significa "il sistema impedisce di salvare": significa che la
 * pratica non può passare allo stato successivo. Una spesa si registra sempre,
 * anche se sfora: nasconderla renderebbe la bussola inutile.
 */
enum RuleSeverity: string
{
    case Info = 'info';
    case Warning = 'warning';
    case Blocking = 'blocking';

    public function label(): string
    {
        return match ($this) {
            self::Info => 'Informativa',
            self::Warning => 'Avviso',
            self::Blocking => 'Bloccante',
        };
    }

    /**
     * Classi Tailwind per l'interfaccia, decise in un punto solo.
     */
    public function badgeClasses(): string
    {
        return match ($this) {
            self::Info => 'bg-sky-50 text-sky-700 ring-sky-200',
            self::Warning => 'bg-amber-50 text-amber-800 ring-amber-200',
            self::Blocking => 'bg-rose-50 text-rose-700 ring-rose-200',
        };
    }

    public function blocksProgress(): bool
    {
        return $this === self::Blocking;
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
