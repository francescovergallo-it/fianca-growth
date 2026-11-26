<?php

namespace App\Enums;

/**
 * Come viene fatturato un acquisto.
 *
 * Decide **quante fatture ci si aspetta** e quindi quando il ciclo è completo.
 * Senza questo dato il sistema non può distinguere «manca la fattura di saldo»
 * da «è tutto fatturato»: vedrebbe un importo contrattuale e una fattura più
 * piccola, e non saprebbe se è un problema o un acconto.
 *
 * È il caso citato nella riunione: acquisto da 500.000 euro, fattura d'acconto
 * da 30.000 pagata. Il ciclo resta **aperto** con 470.000 da fatturare, e non
 * è un errore: è un acconto.
 */
enum InvoicingMode: string
{
    /** Una fattura sola, per l'intero importo. */
    case Unica = 'unica';

    /** Un acconto e un saldo. */
    case AccontoSaldo = 'acconto_saldo';

    /** Più acconti e un saldo. */
    case PiuAccontiSaldo = 'piu_acconti_saldo';

    /** Canoni periodici invece di fatture di acquisto. */
    case CanoniLeasing = 'canoni_leasing';

    public function label(): string
    {
        return match ($this) {
            self::Unica => 'Fattura unica',
            self::AccontoSaldo => 'Acconto e saldo',
            self::PiuAccontiSaldo => 'Più acconti e saldo',
            self::CanoniLeasing => 'Canoni di leasing',
        };
    }

    /**
     * Quante fatture ci si aspetta, al minimo.
     *
     * Per i canoni non ha senso un numero: il piano lo dice il contratto, e
     * inventarne uno farebbe risultare incompleto un leasing in regola.
     */
    public function expectedInvoiceCount(): ?int
    {
        return match ($this) {
            self::Unica => 1,
            self::AccontoSaldo => 2,
            self::PiuAccontiSaldo => null,
            self::CanoniLeasing => null,
        };
    }

    /**
     * Si aspetta un piano rate dal contratto.
     */
    public function requiresInstalmentPlan(): bool
    {
        return $this === self::CanoniLeasing;
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $opzioni = [];

        foreach (self::cases() as $caso) {
            $opzioni[$caso->value] = $caso->label();
        }

        return $opzioni;
    }
}
