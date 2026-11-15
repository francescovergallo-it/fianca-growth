<?php

namespace App\Services\Ai;

/**
 * Cosa mascherare in un determinato tipo di richiesta.
 *
 * La partita IVA e la ragione sociale dell'azienda NON vengono mai mascherate:
 * servono al compito e non sono dati personali di persone fisiche.
 * I nomi delle persone fisiche si mascherano solo quando non servono, e
 * l'elenco va passato esplicitamente dal chiamante (operatori, legale
 * rappresentante): più affidabile di un riconoscimento automatico, che
 * confonderebbe nomi di persona e ragioni sociali.
 */
class RedactionProfile
{
    /**
     * @param  array<int, string>  $names  Nomi di persone fisiche da mascherare.
     */
    public function __construct(
        public bool $fiscalCodes = true,
        public bool $ibans = true,
        public bool $emails = true,
        public bool $phones = true,
        public bool $addresses = true,
        public bool $documentNumbers = true,
        public array $names = [],
    ) {}

    /**
     * Profilo predefinito: maschera tutti i dati personali individuabili con
     * una regola, senza toccare i nomi (che vanno indicati a parte).
     */
    public static function standard(): self
    {
        return new self;
    }

    /**
     * Profilo per i compiti in cui i nomi delle persone non servono:
     * organigrammi anonimi, suggerimenti su capitoli di spesa, analisi
     * di processi.
     *
     * @param  array<int, string>  $names
     */
    public static function withoutNames(array $names): self
    {
        return new self(names: $names);
    }

    /**
     * Profilo per i compiti che hanno bisogno dei recapiti aziendali
     * (es. compilazione di un documento intestato): resta la maschera su
     * codici fiscali, IBAN e documenti.
     */
    public static function keepingContacts(): self
    {
        return new self(
            emails: false,
            phones: false,
            addresses: false,
        );
    }
}
