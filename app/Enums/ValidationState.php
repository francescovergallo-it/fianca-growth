<?php

namespace App\Enums;

/**
 * Stato di validazione di un dato normativo inserito in piattaforma.
 *
 * Esiste per una ragione precisa: percentuali, massimali e intensità di aiuto
 * nei seeder di esempio NON sono state verificate su fonte normativa. Finché
 * una persona non le conferma, l'interfaccia deve dirlo a chi le legge, invece
 * di presentarle come certe.
 *
 * Il default è `DaValidare`: un dato normativo è sospetto fino a prova
 * contraria.
 */
enum ValidationState: string
{
    case DaValidare = 'da_validare';
    case Validata = 'validata';

    /** Solo per i bandi: era validato, poi è cambiato un dato rilevante. */
    case DaRivalidare = 'da_rivalidare';

    public function label(): string
    {
        return match ($this) {
            self::DaValidare => 'Da validare',
            self::Validata => 'Validata',
            self::DaRivalidare => 'Da rivalidare',
        };
    }

    /** Lo stato di un bando intero, non di una regola. */
    public function programLabel(): string
    {
        return $this === self::Validata ? 'Validato' : $this->label();
    }

    /**
     * Testo mostrato accanto al dato quando non è ancora confermato.
     */
    public function notice(): ?string
    {
        return match ($this) {
            self::DaValidare => 'Regola da validare: il valore non è stato verificato su fonte normativa.',
            self::DaRivalidare => 'Era validato, poi è cambiato un dato rilevante.',
            self::Validata => null,
        };
    }

    public function isValidated(): bool
    {
        return $this === self::Validata;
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
