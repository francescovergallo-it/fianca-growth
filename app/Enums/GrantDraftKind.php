<?php

namespace App\Enums;

/** I documenti di progetto che lo Spazio AI aiuta a scrivere. */
enum GrantDraftKind: string
{
    case Progetto = 'progetto';
    case Relazione = 'relazione';
    case Piano = 'piano';
    case Elenco = 'elenco';
    case Lettera = 'lettera';

    public function label(): string
    {
        return match ($this) {
            self::Progetto => 'Progetto per il bando',
            self::Relazione => 'Relazione tecnica',
            self::Piano => 'Piano delle attività e delle spese',
            self::Elenco => 'Elenco di documenti e adempimenti',
            self::Lettera => 'Lettera',
        };
    }

    /** Le parole con cui cercare nel bando che cosa deve contenere. */
    public function search(): string
    {
        return match ($this) {
            self::Progetto => 'progetto contenuti minimi proposta progettuale obiettivi criteri di valutazione punteggio',
            self::Relazione => 'relazione tecnica contenuti descrizione investimento caratteristiche requisiti tecnici',
            self::Piano => 'piano degli investimenti attività cronoprogramma durata termini spese ammissibili massimali',
            self::Elenco => 'documentazione da allegare alla domanda allegati dichiarazioni modulistica termini presentazione',
            self::Lettera => 'comunicazioni richiesta termini modalità invio',
        };
    }

    /**
     * L'indice di partenza, gratis. Chi scrive lo cambia, o lo fa proporre
     * leggendo il bando.
     *
     * @return list<array{0: string, 1: string}> titolo e che cosa ci va
     */
    public function outline(): array
    {
        return match ($this) {
            self::Progetto => [
                ['L\'impresa', 'Chi è, che cosa fa, dove lavora.'],
                ['Situazione di partenza e bisogni', 'Il problema che il progetto affronta.'],
                ['Obiettivi', 'Che cosa cambia alla fine, collegato alle finalità del bando.'],
                ['Interventi e attività', 'Che cosa si realizza e in quale ordine.'],
                ['Spese previste', 'Le voci di spesa e i limiti del bando che le riguardano.'],
                ['Tempi', 'Inizio, fasi, fine, e i termini del bando.'],
                ['Risultati attesi e criteri di valutazione', 'Come il progetto risponde ai criteri con cui il bando assegna i punti.'],
            ],
            self::Relazione => [
                ['Oggetto', 'Quale investimento si descrive.'],
                ['Stato attuale', 'Attività, impianti e strumenti di oggi.'],
                ['Descrizione tecnica dell\'investimento', 'Beni e servizi, con le caratteristiche che il bando richiede.'],
                ['Rispetto dei requisiti del bando', 'Un requisito tecnico alla volta.'],
                ['Tempi di realizzazione', 'Fasi e durata.'],
            ],
            self::Piano => [
                ['Attività', 'Ogni attività con il risultato che produce.'],
                ['Calendario', 'Fasi e date, dentro i termini del bando.'],
                ['Spese', 'Una tabella con voce, descrizione e importo.'],
                ['Controlli e limiti', 'Massimali e condizioni del bando da tenere sotto controllo.'],
            ],
            self::Elenco => [
                ['Documenti per la domanda', 'Quelli che il bando chiede di allegare.'],
                ['Dichiarazioni', 'Quelle da firmare, e da chi.'],
                ['Scadenze e modalità di invio', 'Termini, portale, firma.'],
            ],
            self::Lettera => [
                ['Oggetto', 'Una riga.'],
                ['Testo', 'Il corpo della lettera.'],
            ],
        };
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        return array_column(array_map(fn (self $kind): array => [$kind->value, $kind->label()], self::cases()), 1, 0);
    }
}
