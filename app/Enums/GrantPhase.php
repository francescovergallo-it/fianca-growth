<?php

namespace App\Enums;

/**
 * Fase del bando in cui un documento è richiesto.
 *
 * Non è lo stato della pratica: la stessa pratica attraversa tutte le fasi, e
 * ogni fase ha il suo elenco di documenti.
 */
enum GrantPhase: string
{
    case Evaluation = 'evaluation';
    case Application = 'application';
    case InterimReport = 'interim_report';
    case FinalReport = 'final_report';

    public function label(): string
    {
        return match ($this) {
            self::Evaluation => 'Valutazione',
            self::Application => 'Domanda',
            self::InterimReport => 'SAL',
            self::FinalReport => 'Rendicontazione finale',
        };
    }

    /**
     * Spiegazione per il cliente, in linguaggio semplice.
     */
    public function clientDescription(): string
    {
        return match ($this) {
            self::Evaluation => 'Serve per capire se la vostra azienda può partecipare al bando.',
            self::Application => 'Serve per presentare la domanda all\'ente.',
            self::InterimReport => 'Serve per chiedere un acconto sull\'agevolazione a lavori in corso.',
            self::FinalReport => 'Serve per chiudere la pratica e incassare il saldo.',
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
