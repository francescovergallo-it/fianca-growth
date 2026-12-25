<?php

namespace App\Services\Radar;

/**
 * Temi, punteggio di rilevanza (0-10) e stato dell'avviso.
 *
 * Il punteggio non è un giudizio sul bando ma sulla probabilità che valga la
 * pena aprirlo. I pesi dicono quanto un tema vale per il lavoro di
 * consulenza, non quanto è ricco il bando. Sopra la soglia di arricchimento
 * il modello legge la pagina e ne estrae la scheda, e quella chiamata costa.
 *
 * Riportato da radar-bandi (radar/scoring.py), stessi pesi e stesse regole.
 */
class RadarScoring
{
    /**
     * [etichetta, peso, espressione].
     *
     * @var array<int, array{0: string, 1: float, 2: string}>
     */
    private const THEMES = [
        ['pia-minipia', 4.0, '\b(mini[\s\-]?pia|minipia|pacchett\w+ integrat\w+ (di )?agevolazion|\bpia\b(?!\w)|titolo ii capo|contratt\w+ di programma)'],
        ['jtf', 4.0, '\b(jtf|just transition fund|fondo (per la )?transizione giusta|area di crisi (industriale )?complessa|decarbonizzazion\w+ taranto)'],
        ['industria-40-50', 3.5, '\b(transizione\s*[45]\.0|industria\s*4\.0|impresa\s*4\.0|beni strumentali 4\.0|credito d.imposta (per )?(beni|investimenti)|nuova sabatini|iper[\s\-]?ammortament|perizia (tecnica )?asseverata)'],
        ['impianti-macchinari', 3.0, '\b(macchinari|impiant\w+ produttiv|attrezzatur\w+|linea di produzion|ampliament\w+ (dello )?stabiliment|nuovo stabiliment|opere murarie|capannon|sede produttiv|unit[a\'à] (local|produttiv)|investiment\w+ produttiv|ammodernament\w+)'],
        ['ai', 3.0, '\b(intelligenza artificiale|\bI\.?A\.?\b(?!\w)|\bAI\b|machine learning|deep learning|algoritm\w+ predittiv|agenti ai|generative ai)'],
        ['cybersecurity', 3.0, '\b(cyber[\s\-]?security|cybersicurezza|sicurezza informatica|NIS\s?2|perimetro di sicurezza nazionale|resilienza (informatica|cibernetica)|penetration test|ISO[\s\/]?27001)'],
        ['digitale', 2.5, '\b(digitalizzazion|trasformazione digitale|voucher digital|\bERP\b|\bCRM\b|cloud computing|internet of things|\bIoT\b|e-?commerce|software gestional|big data|blockchain|realt[a\'à] aumentat)'],
        ['ambiente-esg', 2.5, '\b(ISO\s?14001|EMAS|impronta (di )?carbonio|carbon footprint|LCA\b|life cycle assessment|certificazion\w+ ambiental|rating esg|bilancio di sostenibilit|economia circolare|rendicontazione non finanziaria|\bCSRD\b|tassonomia (ue|europea)|parit[a\'à] di genere|prassi uni)'],
        ['energia', 2.0, '\b(efficienza energetica|efficientament\w+ energetic|fotovoltaic|autoconsumo|comunit[a\'à] energetic|\bCER\b|rinnovabil|diagnosi energetica|cogenerazion|pompe di calore|accumulo)'],
        ['rs-innovazione', 2.0, '\b(ricerca e sviluppo|\bR&S\b|innovazion\w+ (di )?(process|prodott)|innonetwork|innolabs|innoprocess|brevett|propriet[a\'à] industrial|trasferimento tecnologic|spin[\s\-]?off|startup innovativ)'],
        // Peso 3.0 e non 1.5: per una fiera l'internazionalizzazione è
        // l'oggetto, non un tema accessorio.
        ['internazionalizz', 3.0, '\b(internazionalizzazion|export|simest|fiere internazional|mercati ester|temporary export manager|\bTEM\b|missione (istituzionale|imprenditoriale|commerciale|economica)|partecipazione a (fiere|manifestazioni)|calendario fieristico|\bfiera\b|\bfieristic\w+|\bexpo\b|\bsalone\b|\bfestival\b|obiettivo (cina|india|giappone|usa|brasile|germania|francia)|\bconnections\b|incoming\b|matchmaking|\bB2B\b|attrazione degli investimenti|marketing territoriale)'],
        ['formazione-lavoro', 1.5, '\b(formazione (continua|dei lavoratori|aziendale)|fondo nuove competenze|assunzion\w+ agevolat|apprendistato|tirocin|upskilling|reskilling)'],
        ['turismo-cultura', 1.0, '\b(struttur\w+ ricettiv|turism|albergh|agriturism|valorizzazione culturale)'],
        ['agroalimentare', 1.0, '\b(agroalimentar|filiera agricol|trasformazione (di )?prodotti agricol|\bOCM\b|frantoi|cantin\w+ vinicol)'],
    ];

    /** @var array<int, array{0: float, 1: string}> */
    private const TERRITORY = [
        [3.0, '\b(taranto|tarantin|jonic|ionic|grottaglie|massafra|martina franca|manduria|ginosa|castellaneta|mottola|pulsano|statte|crispiano|laterza|palagiano|san giorgio jonico|lizzano|sava|fragagnano|monteiasi|montemesola|leporano|faggiano|carosino|avetrana|maruggio|torricella|roccaforzata|monteparano|san marzano)'],
        [2.0, '\b(puglia|pugliese|regione puglia|puglia sviluppo|sistema puglia|mezzogiorno|\bZES\b|zona economica speciale)'],
        [0.5, '\b(italia|nazionale|tutto il territorio nazional)'],
    ];

    private const COMPANY_BENEFICIARIES = '\b(impres|aziend|\bPMI\b|micro[\s\-]?impres|piccole e medie|societ[a\'à]|liberi profession|partita iva|operatori economic|cooperativ|consorzi|start[\s\-]?up|lavoratori autonom|artigian|stabiliment)';

    /** @var array<int, array{0: float, 1: string}> */
    private const NOISE = [
        [-6.0, '\b(concorso pubblico|selezione pubblica per (titoli|esami)|graduatoria del personale|mobilit[a\'à] del personale|assunzione a tempo (in)?determinato presso|avviso di (mobilit[a\'à]|selezione interna))'],
        [-5.0, '\b(gara d.appalto|procedura (aperta|negoziata|ristretta)|affidamento (diretto|del servizio)|\bCIG\b|determina a contrarre|capitolato (speciale )?d.appalto|aggiudicazione (definitiva|provvisoria)|richiesta di (offerta|preventivo))'],
        [-4.0, '\b(borse di studio|buono libri|assegno di maternit|bonus bebe|reddito di (cittadinanza|dignit)|assegnazione (di )?alloggi|contributo affitto|mensa scolastica|trasporto scolastico|centro estivo|campo solare|servizio civile)'],
        [-3.0, '\b(consiglio comunale|giunta (comunale|regionale) delibera|ordinanza (sindacale|dirigenziale)|avviso di deposito|pubblicazione (di )?matrimonio|variante urbanistic)'],
        [-2.5, '\b(enti del terzo settore|organizzazioni di volontariato|\bODV\b|\bAPS\b|parrocchi|associazioni sportive dilettantistic)(?!.*\bimpres)'],
    ];

    private const CLOSED = '\b(chiuso|scaduto|termini scaduti|esaurit\w+ (le |la )?(risors|dotazion)|sportello chiuso|non piu. presentabil|revocat|annullat)';

    private const OPEN = '\b(aperto|in scadenza|prorogat|riapertur|nuovo avviso|sportello attivo|domande dal|presentazione delle domande)';

    /**
     * Le categorie dell'elenco: un bando tocca più temi, ma in un elenco sta
     * in UN posto. Vince la categoria i cui temi pesano di più; nei pareggi
     * vince la prima, cioè la più specifica.
     *
     * @var array<int, array{0: string, 1: string, 2: array<int, string>}>
     */
    public const CATEGORIES = [
        ['territorio-jtf', 'Territorio e JTF Taranto', ['jtf', 'pia-minipia']],
        ['digitale-ai', 'Digitale, AI e cybersecurity', ['ai', 'cybersecurity', 'digitale']],
        ['impianti-40-50', 'Impianti, macchinari e 4.0/5.0', ['impianti-macchinari', 'industria-40-50']],
        ['ambiente-energia', 'Ambiente, energia e certificazioni', ['ambiente-esg', 'energia']],
        ['ricerca', 'Ricerca, sviluppo e innovazione', ['rs-innovazione']],
        ['estero', 'Internazionalizzazione e fiere', ['internazionalizz']],
        ['formazione', 'Formazione e lavoro', ['formazione-lavoro']],
        ['agro-turismo', 'Agroalimentare e turismo', ['agroalimentare', 'turismo-cultura']],
    ];

    public const THEME_LABELS = [
        'pia-minipia' => 'PIA / MiniPIA',
        'jtf' => 'JTF Taranto',
        'industria-40-50' => 'Transizione 4.0/5.0',
        'impianti-macchinari' => 'Impianti e macchinari',
        'ai' => 'Intelligenza artificiale',
        'cybersecurity' => 'Cybersecurity',
        'digitale' => 'Digitale',
        'ambiente-esg' => 'Ambiente / ESG',
        'energia' => 'Energia',
        'rs-innovazione' => 'R&S e innovazione',
        'internazionalizz' => 'Internazionalizzazione',
        'formazione-lavoro' => 'Formazione e lavoro',
        'turismo-cultura' => 'Turismo e cultura',
        'agroalimentare' => 'Agroalimentare',
    ];

    /**
     * Temi, punteggio 0-10 e il dettaglio del calcolo.
     *
     * @return array{themes: array<int, string>, score: float, detail: array<string, float>}
     */
    public static function classify(string $title, string $summary = '', string $body = ''): array
    {
        // Il titolo pesa il doppio: nei bandi dice quasi tutto.
        $field = $title.' '.$title.' '.$summary.' '.mb_substr($body, 0, 4000);

        $themes = [];
        $themePoints = 0.0;

        foreach (self::THEMES as [$label, $weight, $rx]) {
            if (self::matches($rx, $field)) {
                $themes[] = $label;
                $themePoints += $weight;
            }
        }

        // Rendimenti decrescenti: un bando non è tre volte più interessante
        // perché nomina tre parole chiave.
        $themePoints = $themePoints ** 0.72;

        $territory = 0.0;
        foreach (self::TERRITORY as [$weight, $rx]) {
            if (self::matches($rx, $field)) {
                $territory = max($territory, $weight);
            }
        }

        $beneficiaries = self::matches(self::COMPANY_BENEFICIARIES, $field) ? 1.5 : -1.0;

        $penalty = 0.0;
        foreach (self::NOISE as [$weight, $rx]) {
            if (self::matches($rx, $field)) {
                $penalty += $weight;
            }
        }

        $statusBonus = 0.0;
        if (self::matches(self::OPEN, $field)) {
            $statusBonus += 0.5;
        }
        if (self::matches(self::CLOSED, $field)) {
            $statusBonus -= 2.0;
        }

        $raw = $themePoints + $territory + $beneficiaries + $penalty + $statusBonus;

        return [
            'themes' => $themes,
            'score' => round(max(0.0, min(10.0, $raw)), 2),
            'detail' => [
                'temi' => round($themePoints, 2),
                'territorio' => $territory,
                'beneficiari' => $beneficiaries,
                'penalita' => $penalty,
                'stato' => $statusBonus,
                'grezzo' => round($raw, 2),
            ],
        ];
    }

    /**
     * aperto | sospeso | chiuso | prorogato, oppure null se non si deduce.
     *
     * L'ordine conta: «sospeso» vince su tutto. Nessuna fonte pugliese
     * espone la sospensione come dato: è una nota in testa alla pagina, e la
     * pagina continua a descrivere l'avviso al presente («le domande si
     * presentano dal...»). Leggerla come aperta manderebbe a preparare una
     * pratica per uno sportello chiuso: l'errore più costoso possibile.
     */
    public static function noticeStatus(string $title, string $summary = '', string $body = ''): ?string
    {
        $field = $title.' '.$summary.' '.mb_substr($body, 0, 6000);

        // «Fino a esaurimento delle risorse» e «salvo esaurimento» dicono come
        // finirà uno sportello, non che è finito: si tolgono prima di leggere.
        $field = (string) preg_replace(
            '~(*UCP)\b((fino|sino)\s+(ad?|al|all.)\s*|(salvo|salva|in caso di)\s+)(\w+\s+){0,4}esaurimento(\s+(delle\s+)?risorse(\s+finanziari\w+)?)?~iu',
            ' ',
            $field
        );

        return match (true) {
            self::matches('\b(temporaneamente sosp\w+|avviso .{0,40}sosp\w+|sosp\w+ (la |le |l.)?(presentazione|ricezione|acquisizione) delle (istanze|domande)|sospensione dei termini|sosp\w+ per esaurimento (delle )?risors|non e. possibile presentare nuove (istanze|domande)|(invio|presentazione|ricezione|trasmissione) (di |delle )?(nuove )?(istanze|domande) .{0,20}sospes\w+)', $field) => 'sospeso',
            self::matches('\b(sportello chiuso|termini (sono )?scadut|avviso (chiuso|scaduto|revocato|annullato)|chiusura dello sportello(?!\W{0,3}\s*(\w+\W+){0,3}\d{1,2}\W)|non piu. presentabil|esaurimento (delle )?risorse finanziari)', $field) => 'chiuso',
            self::matches('\b(prorog\w+|riapertura (dei |dello |delle )?(termini|sportell\w+|domande)|nuova finestra|riaperto)', $field) => 'prorogato',
            self::matches('\b(bando aperto|avviso aperto|sportello (aperto|attivo)|domande (presentabili|dal)|aperto dal)', $field) => 'aperto',
            default => null,
        };
    }

    /**
     * La pagina dichiara che lo sportello finisce con i fondi?
     *
     * Allora una scadenza che manca non è un buco: non c'è una data da trovare.
     */
    public static function declaresExhaustion(string $title, string $summary = '', string $body = ''): bool
    {
        return self::matches(
            '\b((fino|sino)\s+(ad?|al|all.)\s*|(salvo|salva)\s+)(\w+\s+){0,4}esaurimento\b',
            $title.' '.$summary.' '.mb_substr($body, 0, 6000)
        );
    }

    /**
     * La categoria in cui il bando va messo nell'elenco.
     *
     * @param  array<int, string>  $themes
     * @return array{0: string, 1: string}
     */
    public static function category(array $themes): array
    {
        $weights = [];
        foreach (self::THEMES as [$label, $weight]) {
            $weights[$label] = $weight;
        }

        $best = null;
        $max = -1.0;

        foreach (self::CATEGORIES as [$key, $name, $set]) {
            $common = array_intersect($themes, $set);

            if ($common === []) {
                continue;
            }

            $points = array_sum(array_map(fn (string $t): float => $weights[$t] ?? 0.0, $common));

            if ($points > $max) {
                $best = [$key, $name];
                $max = $points;
            }
        }

        return $best ?? ['altro', 'Altre misure'];
    }

    public static function categoryLabel(?string $key): string
    {
        foreach (self::CATEGORIES as [$k, $name]) {
            if ($k === $key) {
                return $name;
            }
        }

        return 'Altre misure';
    }

    /**
     * Le espressioni sono scritte come in Python, dove \w e \b conoscono le
     * lettere accentate: (*UCP) dà a PCRE lo stesso comportamento.
     */
    private static function matches(string $rx, string $text): bool
    {
        return preg_match('~(*UCP)'.$rx.'~iu', $text) === 1;
    }
}
