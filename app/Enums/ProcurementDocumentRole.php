<?php

namespace App\Enums;

/**
 * Il ruolo di un documento dentro un acquisto.
 *
 * Perché il ruolo e non il tipo di documento
 * ------------------------------------------
 * Il tipo dice *che cos'è* il file (una fattura); il ruolo dice *a che serve
 * qui* (è la fattura di acconto, o quella di saldo). Lo stesso tipo cambia
 * ruolo da un acquisto all'altro, e il ciclo documentale ragiona sui ruoli:
 * «manca il saldo» non si può dedurre da «ci sono due fatture».
 */
enum ProcurementDocumentRole: string
{
    // --- Avvio della spesa: almeno uno di questi tre ---
    case Preventivo = 'preventivo';
    case AccettazionePreventivo = 'accettazione_preventivo';
    case ConfermaOrdine = 'conferma_ordine';
    case Contratto = 'contratto';

    // --- Fatture ---
    case FatturaAcconto = 'fattura_acconto';
    case FatturaSaldo = 'fattura_saldo';
    case FatturaUnica = 'fattura_unica';

    /** Fattura che vale anche come documento di trasporto. */
    case FatturaAccompagnatoria = 'fattura_accompagnatoria';

    // --- Consegna ---
    case Ddt = 'ddt';

    // --- Pagamento ---
    case ContabileBonifico = 'contabile_bonifico';
    case EstrattoConto = 'estratto_conto';

    // --- Chiusura ---
    case Liberatoria = 'liberatoria';
    case DocumentoFornitore = 'documento_fornitore';

    // --- Leasing ---
    case ContrattoLeasing = 'contratto_leasing';
    case PianoRate = 'piano_rate';

    /*
     * La perizia giurata sul valore della fornitura, quando il fornitore è
     * un'impresa collegata: senza, la spesa da una collegata non è ammissibile.
     */
    case PeriziaGiurata = 'perizia_giurata';

    case Altro = 'altro';

    public function label(): string
    {
        return match ($this) {
            self::Preventivo => 'Preventivo',
            self::AccettazionePreventivo => 'Accettazione del preventivo',
            self::ConfermaOrdine => 'Conferma d\'ordine',
            self::Contratto => 'Contratto',
            self::FatturaAcconto => 'Fattura di acconto',
            self::FatturaSaldo => 'Fattura di saldo',
            self::FatturaUnica => 'Fattura unica',
            self::FatturaAccompagnatoria => 'Fattura accompagnatoria',
            self::Ddt => 'DDT',
            self::ContabileBonifico => 'Contabile del bonifico',
            self::EstrattoConto => 'Estratto conto',
            self::Liberatoria => 'Liberatoria del fornitore',
            self::DocumentoFornitore => 'Documento del fornitore',
            self::ContrattoLeasing => 'Contratto di leasing',
            self::PianoRate => 'Piano rate',
            self::PeriziaGiurata => 'Perizia giurata (fornitore collegato)',
            self::Altro => 'Altro',
        };
    }

    /**
     * I ruoli che aprono la spesa: ne basta uno.
     *
     * @return array<int, self>
     */
    public static function startingRoles(): array
    {
        return [
            self::Contratto,
            self::AccettazionePreventivo,
            self::ConfermaOrdine,
            self::ContrattoLeasing,
        ];
    }

    /**
     * I ruoli che provano la consegna.
     *
     * La fattura accompagnatoria **sostituisce** il DDT: pretenderli entrambi
     * farebbe risultare incompleto un acquisto in regola.
     *
     * @return array<int, self>
     */
    public static function deliveryRoles(): array
    {
        return [self::Ddt, self::FatturaAccompagnatoria];
    }

    /**
     * I ruoli di fattura.
     *
     * @return array<int, self>
     */
    public static function invoiceRoles(): array
    {
        return [
            self::FatturaUnica,
            self::FatturaAcconto,
            self::FatturaSaldo,
            self::FatturaAccompagnatoria,
        ];
    }

    /**
     * Questo ruolo deve avere una data successiva alla domanda?
     *
     * Il **preventivo** no: può essere datato prima, ed è l'unica eccezione.
     * Tutto il resto — accettazione, conferma d'ordine, contratto, fatture,
     * DDT, pagamenti — deve venire dopo, altrimenti l'impegno di spesa risulta
     * assunto prima della domanda e si perde l'effetto incentivazione.
     *
     * La regola vera è configurabile per bando (fase 3): qui c'è il verso
     * predefinito, che è quello prudente.
     */
    public function mustFollowApplication(): bool
    {
        /*
         * La perizia giurata resta fuori come il preventivo: è una stima del
         * valore, non un impegno di spesa, e può essere fatta prima della
         * domanda senza toccare l'effetto incentivazione.
         */
        return ! in_array($this, [self::Preventivo, self::Altro, self::PeriziaGiurata], true);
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
