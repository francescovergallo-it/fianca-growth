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
    /**
     * Fase dei vecchi bandi, oggi unita a «Domanda».
     *
     * Non si può più scegliere: resta perché le righe già scritte la usano
     * finché non si convertono. Chi confronta le fasi passa da `current()`.
     */
    case Evaluation = 'evaluation';
    case Application = 'application';
    case InterimReport = 'interim_report';
    case FinalReport = 'final_report';

    /** @param  int|null  $number  il numero del SAL sulla pratica; nullo nel bando, dove l'elenco è uno solo */
    public function label(?int $number = null): string
    {
        return match ($this) {
            self::Evaluation, self::Application => 'Domanda',
            self::InterimReport => $number === null ? 'SAL' : 'SAL '.$number,
            self::FinalReport => 'Rendicontazione finale',
        };
    }

    /**
     * Spiegazione per il cliente, in linguaggio semplice.
     */
    public function clientDescription(): string
    {
        return match ($this) {
            self::Evaluation, self::Application => 'Serve per presentare la domanda all\'ente.',
            self::InterimReport => 'Serve per chiedere un acconto sull\'agevolazione a lavori in corso.',
            self::FinalReport => 'Serve per chiudere la pratica e incassare il saldo.',
        };
    }

    /**
     * La fase di oggi: «Valutazione» è «Domanda».
     */
    public function current(): self
    {
        return $this === self::Evaluation ? self::Application : $this;
    }

    public function order(): int
    {
        return match ($this) {
            self::Evaluation, self::Application => 1,
            self::InterimReport => 2,
            self::FinalReport => 3,
        };
    }

    /**
     * Chiave di un gruppo sulla pratica: `interim_report:2` è il secondo SAL.
     */
    public function key(int $number = 1): string
    {
        return $this->current()->value.($number > 1 ? ':'.$number : '');
    }

    /**
     * Le fasi che si possono scegliere.
     *
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach ([self::Application, self::InterimReport, self::FinalReport] as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
