<?php

namespace App\Enums;

/**
 * I testi dell'Area Cliente scritti dall'amministratore.
 *
 * Tre tipi, due regimi diversi, e la differenza è giuridica e non tecnica.
 *
 * La **guida** è materiale informativo: si pubblica e si legge.
 *
 * L'**informativa privacy** è una presa d'atto. Il titolare deve informare, e
 * può pretendere che l'informazione sia stata vista prima di proseguire: non
 * è un consenso, è un obbligo del titolare.
 *
 * Il **consenso al trattamento tramite AI** non può bloccare nulla. Un
 * consenso necessario per usare il servizio non è liberamente prestato, e
 * quindi non è un consenso valido. Chi dice no usa l'Area Cliente
 * esattamente come prima.
 */
enum ClientAreaTextKind: string
{
    case Guida = 'guida';

    case Privacy = 'privacy';

    case ConsensoAi = 'consenso_ai';

    public function label(): string
    {
        return match ($this) {
            self::Guida => 'Guida «Come funziona»',
            self::Privacy => 'Informativa privacy',
            self::ConsensoAi => 'Consenso al trattamento tramite AI',
        };
    }

    /**
     * Il testo può impedire al cliente di proseguire finché non lo ha visto?
     *
     * Solo l'informativa. Vedi il ragionamento nel docblock della classe: un
     * consenso obbligatorio non è un consenso.
     */
    public function canBlockAccess(): bool
    {
        return $this === self::Privacy;
    }

    /**
     * Il testo chiede una decisione esplicita all'utente?
     */
    public function needsDecision(): bool
    {
        return $this !== self::Guida;
    }

    /**
     * Il testo ammette più sezioni pubblicate insieme?
     *
     * La guida sì: «Come funziona» è fatta di capitoli. Informativa e
     * consenso no: la versione corrente è una, e averne due pubblicate
     * insieme vorrebbe dire non sapere quale il cliente ha accettato.
     */
    public function allowsMultiplePublished(): bool
    {
        return $this === self::Guida;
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
