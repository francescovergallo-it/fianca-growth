<?php

namespace App\Services\Documents\Import;

/**
 * Che documento è, dal nome del file e dalle prime righe del testo.
 *
 * Solo parole chiave: ripetibile, spiegabile e gratuito. Quello che non si
 * riconosce resta senza tipo, perché un tipo sbagliato è peggio di uno che
 * manca: il secondo si vede.
 *
 * L'ordine conta: prima i casi precisi, poi quelli generici.
 */
class DocumentTypeHints
{
    /** Il titolo di un documento sta all'inizio: più giù si citano altri documenti. */
    private const HEAD_CHARS = 2500;

    /** @var array<string, list<string>> */
    private const NAME = [
        'visura_de_minimis_rna' => ['rna', 'visura de minimis', 'visura aiuti'],
        'visura_camerale' => ['visura'],
        'durc' => ['durc'],
        'centrale_rischi' => ['centrale rischi', 'centrale dei rischi'],
        'bilancio' => ['bilancio'],
        'dichiarazione_redditi' => ['modello redditi', 'dichiarazione redditi', 'dichiarazione dei redditi', 'unico'],
        'documento_identita_legale_rappresentante' => ['carta identita', 'carta d identita', 'documento identita', 'documento d identita', 'ci legale rappresentante', 'passaporto'],
        'atto_costitutivo' => ['atto costitutivo'],
        'statuto' => ['statuto'],
        'dichiarazione_de_minimis' => ['de minimis'],
        'dichiarazione_dimensione_impresa' => ['dimensione impresa', 'dimensione d impresa', 'dimensione di impresa'],
        'contratto_leasing' => ['leasing'],
        'contratto' => ['contratto'],
        'accettazione_preventivo' => ['accettazione', 'preventivo firmato', 'preventivo accettato'],
        'preventivo' => ['preventivo', 'offerta'],
        'conferma_ordine' => ['conferma ordine', 'conferma d ordine', 'ordine'],
        'ddt' => ['ddt', 'bolla', 'documento di trasporto'],
        'liberatoria_fornitore' => ['liberatoria'],
        'quietanza' => ['quietanza'],
        'contabile_bonifico' => ['contabile', 'bonifico', 'cro'],
        'fattura' => ['fattura', 'ft'],
        'estratto_conto' => ['estratto conto', 'estrattoconto'],
        'computo_metrico' => ['computo metrico'],
        'perizia_giurata_collegate' => ['perizia'],
        'domanda_presentata' => ['domanda'],
        'provvedimento_concessione' => ['concessione', 'determina', 'provvedimento'],
    ];

    /** @var array<string, string> espressioni sul testo minuscolo, spazi ridotti a uno */
    private const TEXT = [
        'visura_de_minimis_rna' => '/registro nazionale (degli )?aiuti/',
        'durc' => '/documento unico di regolarit|durc on ?line/',
        'centrale_rischi' => '/centrale dei rischi/',
        'visura_camerale' => '/visura (ordinaria|storica|camerale|di evasione)|registro (delle )?imprese.{0,300}\bvisura\b/',
        'dichiarazione_de_minimis' => '/dichiarazione sostitutiva.{0,600}de minimis/',
        'dichiarazione_dimensione_impresa' => '/dichiarazione.{0,300}dimensione (d.|di )?impresa/',
        'bilancio' => '/stato patrimoniale|bilancio (d.esercizio|abbreviato|ordinario|micro)/',
        'dichiarazione_redditi' => '/redditi (sc|sp|pf|societ)|modello redditi/',
        'provvedimento_concessione' => '/(provvedimento|determinazione|atto|decreto) .{0,300}concessione/',
        'contratto_leasing' => '/locazione finanziaria|contratto di leasing/',
        'accettazione_preventivo' => '/accettazione (del |dell.)?(preventivo|offerta)/',
        'conferma_ordine' => '/conferma (d.)?ordine/',
        'ddt' => '/documento di trasporto|\bd\.? ?d\.? ?t\b/',
        'liberatoria_fornitore' => '/\bliberatoria\b/',
        'estratto_conto' => '/estratto (di )?conto/',
        'contabile_bonifico' => '/(contabile|disposizione|ordine|ricevuta) (di |del )?bonifico|bonifico (sepa|eseguito|disposto)/',
        'fattura' => '/\bfattura (n|nr|num|numero|accompagnatoria|di cortesia|immediata|differita)\b/',
        'preventivo' => '/\bpreventivo\b|\bofferta (n|nr|commerciale|economica)\b/',
        'computo_metrico' => '/computo metrico/',
        'atto_costitutivo' => '/atto costitutivo/',
        'statuto' => '/^.{0,300}\bstatuto\b/',
        'documento_identita_legale_rappresentante' => '/carta (d.|di )identit|\bpassaporto\b/',
    ];

    /**
     * Indizi di un documento riservato: identità, centrale rischi, estratti conto.
     *
     * Larghi apposta, anche attaccati ad altre parole: un falso allarme costa
     * una classificazione a mano, uno mancato manda fuori un documento.
     */
    private const RESERVED_NAME = '/identita|passaport|patent[ei]|tessera sanitaria|central[ei] ?(dei )?rischi|estratt[oi] ?(di |del )?cont[oi]|(lista|elenco) ?movimenti|movimenti ?(del |di )?(conto|bancari)/';

    /** Sigle che in un nome di file vogliono dire carta d'identità, centrale rischi, estratto conto. */
    private const RESERVED_SHORT = '/ (ci|cie|cr|ec) /';

    private const RESERVED_TEXT = '/(carta|documento) (d.|di )identit|passaporto|patente di guida|tessera sanitaria|central[ei] (dei )?rischi|estratt[oi] (di |del )?conto|(lista|elenco) movimenti|saldo iniziale/';

    /** Nelle cartelle le sigle corte contano solo da sole: «EC Costruzioni» è un'azienda. */
    public function looksReserved(string $filename, ?string $folder, string $text): bool
    {
        $name = $this->words(pathinfo($filename, PATHINFO_FILENAME));

        if (preg_match(self::RESERVED_NAME, $name) === 1 || preg_match(self::RESERVED_SHORT, $name) === 1
            || preg_match(self::RESERVED_TEXT.'su', (string) preg_replace('/\s+/u', ' ', mb_strtolower($text))) === 1) {
            return true;
        }

        foreach (explode('/', (string) $folder) as $part) {
            $words = $this->words($part);

            if (preg_match(self::RESERVED_NAME, $words) === 1 || in_array(trim($words), ['ci', 'cie', 'cr', 'ec'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * I tipi che il nome suggerisce, dal più preciso.
     *
     * Parola intera: «ordine» dentro «straordinario» non è una conferma d'ordine.
     *
     * @return list<string>
     */
    public function fromName(string $filename): array
    {
        $name = $this->words(pathinfo($filename, PATHINFO_FILENAME));

        return array_keys(array_filter(self::NAME, function (array $words) use ($name): bool {
            foreach ($words as $word) {
                if (str_contains($name, ' '.$word.' ')) {
                    return true;
                }
            }

            return false;
        }));
    }

    /** @return list<string> */
    public function fromText(string $text): array
    {
        $head = mb_substr((string) preg_replace('/\s+/u', ' ', mb_strtolower($text)), 0, self::HEAD_CHARS);

        return array_keys(array_filter(self::TEXT, fn (string $pattern): bool => preg_match($pattern.'su', $head) === 1));
    }

    /** Solo lettere e cifre, con uno spazio ai lati di ogni parola. */
    private function words(string $value): string
    {
        $plain = strtr(mb_strtolower($value), ['à' => 'a', 'è' => 'e', 'é' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u']);

        return ' '.trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $plain)).' ';
    }
}
