<?php

namespace App\Enums;

/**
 * Che cosa si sa della scadenza di un bando.
 *
 * Una data che manca può voler dire due cose opposte: lo sportello resta
 * aperto finché ci sono soldi, oppure nessuno ha trovato la data. La prima è
 * un'informazione, la seconda un lavoro da fare.
 */
enum GrantDeadlineType: string
{
    case Fixed = 'fixed';
    case UntilExhausted = 'until_exhausted';
    case Unknown = 'unknown';
    case Conflicting = 'conflicting';

    public function label(): string
    {
        return match ($this) {
            self::Fixed => 'Data certa',
            self::UntilExhausted => 'A sportello, fino a esaurimento delle risorse',
            self::Unknown => 'Scadenza non trovata',
            self::Conflicting => 'Fonti discordanti',
        };
    }

    public function needsCheck(): bool
    {
        return $this === self::Unknown || $this === self::Conflicting;
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return array_column(array_map(
            fn (self $type): array => [$type->value, $type->label()],
            self::cases()
        ), 1, 0);
    }
}
