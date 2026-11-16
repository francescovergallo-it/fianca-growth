<?php

namespace App\Enums;

/**
 * Tipi di regola verificabili sul piano investimenti e sulle spese.
 *
 * Il codice sa COME verificare una regola di questi tipi. QUALE regola valga
 * per un bando è un dato in `grant_rules`: percentuali, importi e mesi stanno
 * nel campo `params`, mai in una costante.
 */
enum GrantRuleType: string
{
    /** Un capitolo (o un gruppo) deve pesare almeno X% del totale. */
    case MinShare = 'min_share';

    /** Un capitolo (o un gruppo) non può superare X% del totale. */
    case MaxShare = 'max_share';

    /** Importo massimo ammissibile su un capitolo o sul bando. */
    case MaxAmount = 'max_amount';

    /** Investimento totale minimo per essere ammissibili. */
    case MinTotal = 'min_total';

    /** Investimento totale massimo ammissibile. */
    case MaxTotal = 'max_total';

    /** Scadenza relativa a un evento (es. fine investimento entro N mesi dalla concessione). */
    case Deadline = 'deadline';

    /** Un documento non può essere più vecchio di N giorni. */
    case DocumentValidity = 'document_validity';

    public function label(): string
    {
        return match ($this) {
            self::MinShare => 'Quota minima sul totale',
            self::MaxShare => 'Quota massima sul totale',
            self::MaxAmount => 'Importo massimo',
            self::MinTotal => 'Investimento totale minimo',
            self::MaxTotal => 'Investimento totale massimo',
            self::Deadline => 'Scadenza relativa a un evento',
            self::DocumentValidity => 'Validità del documento',
        };
    }

    /**
     * Parametri attesi in `grant_rules.params` per questo tipo.
     *
     * Usato dalla validazione del form: evita regole salvate senza il
     * parametro che le rende verificabili, che altrimenti resterebbero mute
     * senza che nessuno se ne accorga.
     *
     * @return array<int, string>
     */
    public function requiredParams(): array
    {
        return match ($this) {
            self::MinShare, self::MaxShare => ['percent'],
            self::MaxAmount, self::MinTotal, self::MaxTotal => ['amount'],
            self::Deadline => ['months', 'event'],
            self::DocumentValidity => ['days'],
        };
    }

    /**
     * Le regole che si verificano sugli importi del piano e delle spese.
     *
     * Le altre (scadenze, validità documenti) vivono nel motore di avvisi.
     *
     * @return array<int, self>
     */
    public static function amountRules(): array
    {
        return [
            self::MinShare,
            self::MaxShare,
            self::MaxAmount,
            self::MinTotal,
            self::MaxTotal,
        ];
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
