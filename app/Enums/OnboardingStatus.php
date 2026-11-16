<?php

namespace App\Enums;

/**
 * Fasi dell'onboarding di un nuovo cliente.
 *
 * Ogni stato ha DUE testi, come per le pratiche: «analisi_iniziale» non dice
 * niente a un imprenditore, e un cliente che non sa in che punto si trova
 * telefona allo studio.
 */
enum OnboardingStatus: string
{
    case Richiesta = 'richiesta';
    case AppuntamentoDaConfermare = 'appuntamento_da_confermare';
    case AppuntamentoFissato = 'appuntamento_fissato';
    case AnalisiIniziale = 'analisi_iniziale';
    case SchedaCompletata = 'scheda_completata';
    case Valutazione = 'valutazione';
    case OpportunitaInviate = 'opportunita_inviate';
    case Convertito = 'convertito';
    case Chiuso = 'chiuso';

    public function label(): string
    {
        return match ($this) {
            self::Richiesta => 'Richiesta ricevuta',
            self::AppuntamentoDaConfermare => 'Appuntamento da confermare',
            self::AppuntamentoFissato => 'Appuntamento fissato',
            self::AnalisiIniziale => 'Analisi iniziale',
            self::SchedaCompletata => 'Scheda azienda completata',
            self::Valutazione => 'Valutazione',
            self::OpportunitaInviate => 'Opportunità inviate',
            self::Convertito => 'Convertito in pratica',
            self::Chiuso => 'Chiuso',
        };
    }

    public function clientLabel(): string
    {
        return match ($this) {
            self::Richiesta => 'Abbiamo ricevuto la vostra richiesta',
            self::AppuntamentoDaConfermare => 'Stiamo confermando l\'appuntamento',
            self::AppuntamentoFissato => 'Appuntamento fissato',
            self::AnalisiIniziale => 'Raccolta documenti',
            self::SchedaCompletata => 'Analisi in corso',
            self::Valutazione => 'Stiamo cercando i bandi adatti',
            self::OpportunitaInviate => 'Vi abbiamo proposto delle opportunità',
            self::Convertito => 'Pratica avviata',
            self::Chiuso => 'Percorso concluso',
        };
    }

    public function clientDescription(): string
    {
        return match ($this) {
            self::Richiesta => 'Vi contattiamo noi per fissare un primo incontro.',
            self::AppuntamentoDaConfermare => 'Abbiamo la vostra proposta di data: vi confermiamo a breve.',
            self::AppuntamentoFissato => 'Ci vediamo nella data concordata. Nel frattempo potete già caricare i documenti.',
            self::AnalisiIniziale => 'Ci servono alcuni documenti per capire a quali bandi potete accedere.',
            self::SchedaCompletata => 'Abbiamo i dati della vostra azienda. Stiamo valutando le possibilità.',
            self::Valutazione => 'Stiamo verificando quali bandi aperti fanno al caso vostro.',
            self::OpportunitaInviate => 'Trovate le proposte nella vostra area: fateci sapere cosa ne pensate.',
            self::Convertito => 'Abbiamo aperto la pratica. Da qui si procede con la domanda.',
            self::Chiuso => 'Il percorso di avvio è concluso.',
        };
    }

    /**
     * Passaggio successivo consigliato.
     *
     * Non una state machine rigida: l'onboarding è un percorso commerciale e
     * capita di saltare passaggi — un cliente che arriva con i documenti già
     * pronti non ha bisogno di una fase di raccolta. Si indica il successivo,
     * non si vieta il resto.
     */
    public function suggestedNext(): ?self
    {
        return match ($this) {
            self::Richiesta => self::AppuntamentoDaConfermare,
            self::AppuntamentoDaConfermare => self::AppuntamentoFissato,
            self::AppuntamentoFissato => self::AnalisiIniziale,
            self::AnalisiIniziale => self::SchedaCompletata,
            self::SchedaCompletata => self::Valutazione,
            self::Valutazione => self::OpportunitaInviate,
            self::OpportunitaInviate => self::Convertito,
            self::Convertito => self::Chiuso,
            self::Chiuso => null,
        };
    }

    public function isComplete(): bool
    {
        return in_array($this, [self::Convertito, self::Chiuso], true);
    }

    /**
     * Posizione nel percorso, per la barra di avanzamento.
     */
    public function step(): int
    {
        return match ($this) {
            self::Richiesta => 1,
            self::AppuntamentoDaConfermare => 2,
            self::AppuntamentoFissato => 3,
            self::AnalisiIniziale => 4,
            self::SchedaCompletata => 5,
            self::Valutazione => 6,
            self::OpportunitaInviate => 7,
            self::Convertito, self::Chiuso => 8,
        };
    }

    public static function totalSteps(): int
    {
        return 8;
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
