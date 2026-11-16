<?php

namespace App\Enums;

/**
 * Ciclo di vita di una spesa.
 *
 * `caricata` → `da_verificare` → `confermata` → `rendicontata`, con
 * `scartata` come uscita laterale da qualunque punto.
 *
 * La distinzione fra `caricata` e `da_verificare` non è burocrazia: la prima
 * è una fattura appena arrivata, che il sistema ha letto da sé; la seconda è
 * una fattura su cui un operatore ha già messo mano e che aspetta solo il
 * controllo finale. Confonderle farebbe perdere di vista quali spese nessuno
 * ha ancora guardato.
 */
enum ExpenseStatus: string
{
    case Caricata = 'caricata';
    case DaVerificare = 'da_verificare';
    case Confermata = 'confermata';
    case Rendicontata = 'rendicontata';
    case Scartata = 'scartata';

    public function label(): string
    {
        return match ($this) {
            self::Caricata => 'Caricata',
            self::DaVerificare => 'Da verificare',
            self::Confermata => 'Confermata',
            self::Rendicontata => 'Rendicontata',
            self::Scartata => 'Scartata',
        };
    }

    /**
     * Etichetta per il cliente, senza gergo interno.
     */
    public function clientLabel(): string
    {
        return match ($this) {
            self::Caricata => 'Ricevuta',
            self::DaVerificare => 'In verifica',
            self::Confermata => 'Accettata',
            self::Rendicontata => 'Rendicontata all\'ente',
            self::Scartata => 'Non utilizzabile',
        };
    }

    /**
     * Le spese che contano nel totale confermato della bussola.
     *
     * Solo `confermata` e `rendicontata`: una spesa in verifica potrebbe
     * essere scartata, e contarla farebbe credere di aver speso più di quanto
     * si è davvero speso di ammissibile.
     *
     * @return array<int, self>
     */
    public static function counted(): array
    {
        return [self::Confermata, self::Rendicontata];
    }

    /**
     * Le spese ancora in lavorazione: si mostrano a parte sulla bussola,
     * perché sapere che ci sono fa la differenza fra «siamo al 60%» e «siamo
     * al 60% più altro 15% in verifica».
     *
     * @return array<int, self>
     */
    public static function pending(): array
    {
        return [self::Caricata, self::DaVerificare];
    }

    public function isCounted(): bool
    {
        return in_array($this, self::counted(), true);
    }

    public function isPending(): bool
    {
        return in_array($this, self::pending(), true);
    }

    public function badgeClasses(): string
    {
        return match ($this) {
            self::Caricata => 'bg-gray-100 text-gray-700 ring-gray-200',
            self::DaVerificare => 'bg-sky-50 text-sky-700 ring-sky-200',
            self::Confermata => 'bg-emerald-50 text-emerald-700 ring-emerald-200',
            self::Rendicontata => 'bg-indigo-50 text-indigo-700 ring-indigo-200',
            self::Scartata => 'bg-rose-50 text-rose-700 ring-rose-200',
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
}
