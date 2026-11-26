<?php

namespace App\Enums;

/**
 * Lo stato del ciclo documentale di un acquisto.
 *
 * Non è uno stato che qualcuno scrive: si **calcola** dai documenti e dai
 * pagamenti presenti. Uno stato scritto a mano diverge dai fatti al primo
 * documento caricato da qualcun altro, e poi nessuno si fida più della colonna
 * — a quel punto si riapre ogni dossier per guardare, che è esattamente il
 * lavoro che questo campo doveva togliere.
 *
 * La soglia che conta
 * -------------------
 * `Completo` pretende **due** cose insieme: tutte le fatture pagate per intero
 * e tutti i documenti obbligatori verificati. Un acquisto pagato al 90% con
 * tutte le carte a posto non è completo, e nemmeno uno pagato al 100% senza il
 * DDT: il primo si rendiconta per una cifra che non è stata spesa, il secondo
 * non si dimostra.
 */
enum ProcurementStatus: string
{
    /** Registrato, ma non c'è ancora niente. */
    case Aperto = 'aperto';

    /** Qualche documento è arrivato, il ciclo non è chiuso. */
    case DocumentazioneInCorso = 'documentazione_in_corso';

    /** Fatture pagate solo in parte. */
    case PagamentiParziali = 'pagamenti_parziali';

    /** Tutto fatturato e tutto pagato, documenti ancora da completare. */
    case PagatoIntegralmente = 'pagato_integralmente';

    /** Pagato e documentato: pronto per la rendicontazione. */
    case Completo = 'completo';

    /** Inserito in un riepilogo inviato all'ente. */
    case Rendicontato = 'rendicontato';

    public function label(): string
    {
        return match ($this) {
            self::Aperto => 'Aperto',
            self::DocumentazioneInCorso => 'Documentazione in corso',
            self::PagamentiParziali => 'Pagamenti parziali',
            self::PagatoIntegralmente => 'Pagato integralmente',
            self::Completo => 'Completo',
            self::Rendicontato => 'Rendicontato',
        };
    }

    /**
     * Si può inserire in un riepilogo per l'ente?
     *
     * Solo da `completo` in poi. È il cancello del §9.1: i procurement non
     * completi vanno in un foglio separato «da completare», con il motivo,
     * invece di entrare nel riepilogo e farsi scartare dall'ente.
     */
    public function isReportable(): bool
    {
        return $this === self::Completo || $this === self::Rendicontato;
    }

    /**
     * Il ciclo è ancora aperto: manca da fatturare o da pagare.
     */
    public function isOpen(): bool
    {
        return match ($this) {
            self::Aperto, self::DocumentazioneInCorso, self::PagamentiParziali => true,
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
