<?php

namespace App\Enums;

/**
 * La natura di una spesa: decide quali documenti servono.
 *
 * È il campo su cui si regge la checklist del ciclo documentale. Il DDT si
 * pretende per un bene fisico e non per un software; un'opera muraria non ha
 * una consegna ma uno stato di avanzamento; il leasing non ha una fattura di
 * saldo ma un piano canoni.
 *
 * Pretendere gli stessi documenti per tutto insegnerebbe a marcare «non
 * applicabile» senza guardare, che è il modo in cui una checklist smette di
 * servire: a quel punto segnala solo il fastidio di chiuderla.
 */
enum ExpenseNature: string
{
    /** Un oggetto che viene consegnato: serve il DDT o la fattura accompagnatoria. */
    case BeneFisico = 'bene_fisico';

    /** Una prestazione: niente consegna, quindi niente DDT. */
    case Servizio = 'servizio';

    /** Licenze e sviluppo: come il servizio, ma si distingue perché i bandi lo distinguono. */
    case Software = 'software';

    /** Lavori: non c'è consegna, c'è avanzamento, e spesso un titolo tecnico. */
    case Opera = 'opera';

    /** Canoni invece di una fattura unica: serve il piano rate dal contratto. */
    case Leasing = 'leasing';

    public function label(): string
    {
        return match ($this) {
            self::BeneFisico => 'Bene fisico',
            self::Servizio => 'Servizio',
            self::Software => 'Software',
            self::Opera => 'Opera',
            self::Leasing => 'Leasing',
        };
    }

    /**
     * Serve la prova della consegna?
     *
     * Solo per i beni fisici. È la domanda per cui questo enum esiste.
     */
    public function requiresDeliveryProof(): bool
    {
        return $this === self::BeneFisico;
    }

    /**
     * Il ciclo si chiude con un piano di canoni invece che con un saldo.
     */
    public function usesInstalmentPlan(): bool
    {
        return $this === self::Leasing;
    }

    /**
     * Può far nascere un titolo abilitativo.
     *
     * Vero per le opere: è un **può**, e la risposta sta nella sottocategoria
     * (`potential_technical_requirements`), non qui. Dedurre il titolo dalla
     * natura aprirebbe pratiche edilizie su interventi in edilizia libera.
     */
    public function mayRequireTechnicalTitle(): bool
    {
        return $this === self::Opera;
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
