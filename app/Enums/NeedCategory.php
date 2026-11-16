<?php

namespace App\Enums;

/**
 * Categorie di bisogno dell'azienda.
 *
 * Sono le stesse chiavi usate nei tag dei bandi (`grant_programs.need_categories`)
 * e dei partner tecnologici: è questa coincidenza che rende possibile
 * l'abbinamento. Se le due liste divergessero, il matcher non troverebbe mai
 * niente e nessuno capirebbe perché.
 *
 * Enum e non tabella: l'elenco cambia raramente e serve nel codice del
 * matcher. Se dovesse diventare gestibile dall'operatore, diventerà una
 * tabella — ma allora bisognerà anche garantire che i tag dei bandi usino le
 * stesse chiavi.
 */
enum NeedCategory: string
{
    case Formazione = 'formazione';
    case Digitalizzazione = 'digitalizzazione';
    case Macchinari = 'macchinari';
    case Internazionalizzazione = 'internazionalizzazione';
    case EfficienzaEnergetica = 'efficienza_energetica';
    case EconomiaCircolare = 'economia_circolare';
    case Cybersecurity = 'cybersecurity';
    case Assunzioni = 'assunzioni';
    case Innovazione = 'innovazione';
    case Marketing = 'marketing';
    case Organizzazione = 'organizzazione';
    case Liquidita = 'liquidita';
    case Certificazioni = 'certificazioni';
    case Altro = 'altro';

    public function label(): string
    {
        return match ($this) {
            self::Formazione => 'Formazione',
            self::Digitalizzazione => 'Digitalizzazione',
            self::Macchinari => 'Macchinari e impianti',
            self::Internazionalizzazione => 'Internazionalizzazione',
            self::EfficienzaEnergetica => 'Efficienza energetica',
            self::EconomiaCircolare => 'Economia circolare',
            self::Cybersecurity => 'Cybersecurity',
            self::Assunzioni => 'Assunzioni',
            self::Innovazione => 'Innovazione e R&S',
            self::Marketing => 'Marketing e comunicazione',
            self::Organizzazione => 'Organizzazione e processi',
            self::Liquidita => 'Liquidità e capitale circolante',
            self::Certificazioni => 'Certificazioni',
            self::Altro => 'Altro',
        };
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

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(fn (self $case): string => $case->value, self::cases());
    }
}
