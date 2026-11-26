<?php

namespace App\Enums;

/**
 * Lo stato di un titolo abilitativo.
 *
 * Due stati meritano una spiegazione.
 *
 * `Suggerito` e' lo stato di chi nasce dalla tassonomia e ASPETTA una
 * conferma: una tettoia PUO' richiedere una SCIA, e tenere questo stato
 * distinto da «non avviato» e' il modo di non trasformare un suggerimento in
 * un obbligo. Per l'edilizia libera non si apre niente.
 *
 * `Presentato` esiste per i titoli lunghi - l'agibilita', il caso di Ostuni
 * citato nella riunione: permette di caricare la protocollazione e PROSEGUIRE
 * con gli altri documenti in attesa. Senza quello stato intermedio il dossier
 * resterebbe fermo su un titolo che dipende da un ufficio esterno, e il lavoro
 * che si puo' fare non si farebbe.
 */
enum TechnicalRequirementStatus: string
{
    /** Proposto dalla tassonomia, non ancora confermato da una persona. */
    case Suggerito = 'suggerito';

    case NonAvviato = 'non_avviato';

    case InPreparazione = 'in_preparazione';

    /** Presentato e protocollato: si prosegue in attesa. */
    case Presentato = 'presentato';

    case Ottenuto = 'ottenuto';

    /** Non serve per questo intervento, con il motivo. */
    case NonNecessario = 'non_necessario';

    public function label(): string
    {
        return match ($this) {
            self::Suggerito => 'Suggerito, da confermare',
            self::NonAvviato => 'Non avviato',
            self::InPreparazione => 'In preparazione',
            self::Presentato => 'Presentato e protocollato',
            self::Ottenuto => 'Ottenuto',
            self::NonNecessario => 'Non necessario',
        };
    }

    /**
     * E' un requisito vero, o solo un suggerimento?
     *
     * Un suggerimento non confermato NON e' un requisito: contarlo fra le cose
     * da ottenere farebbe sembrare in ritardo una pratica che non ha niente da
     * chiedere.
     */
    public function isConfirmedRequirement(): bool
    {
        return $this !== self::Suggerito;
    }

    /**
     * Si puo' proseguire con il resto del dossier?
     *
     * Vero da `presentato` in poi: e' il punto di tutto lo stato intermedio.
     */
    public function allowsProgress(): bool
    {
        return match ($this) {
            self::Presentato, self::Ottenuto, self::NonNecessario => true,
            default => false,
        };
    }

    /**
     * La pratica aspetta qualcosa su questo titolo?
     */
    public function isPending(): bool
    {
        return match ($this) {
            self::NonAvviato, self::InPreparazione, self::Presentato => true,
            default => false,
        };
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
