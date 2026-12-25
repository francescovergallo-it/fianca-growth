<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Genera il foglio di validazione normativa da consegnare a chi valida.
 *
 * Perché un comando e non un file scritto a mano
 * ----------------------------------------------
 * Il contenuto vive in `docs/VALIDAZIONE_NORMATIVA.md`, che è il documento che
 * si aggiorna quando si aggiunge un valore da validare. Un Excel compilato a
 * mano sarebbe diventato una seconda copia, e la copia che divergeva sarebbe
 * stata quella mandata al consulente — cioè quella su cui si decide.
 *
 * Niente si perde per strada
 * --------------------------
 * Il comando **non filtra**: porta nel foglio ogni riga di ogni tabella e ogni
 * domanda numerata del documento, e stampa quante righe ha preso da ciascuna
 * sezione. Un foglio che omette in silenzio una domanda è peggio di nessun
 * foglio: il consulente conferma quello che vede, e il valore dimenticato
 * resta non validato **sembrando validato**.
 *
 * Per lo stesso motivo una sezione che non produce niente è un errore e non
 * un caso normale: vuol dire che il documento è cambiato in un modo che il
 * comando non riconosce.
 */
#[Signature('fianca:validation-sheet
    {--out= : Dove scrivere il file (default: storage/app/validazione-normativa.xlsx)}
    {--source= : Il documento da leggere}')]
#[Description('Genera in Excel la scheda di validazione normativa da consegnare al consulente')]
class ValidationSheet extends Command
{
    public function handle(): int
    {
        $source = (string) ($this->option('source') ?: base_path('docs/VALIDAZIONE_NORMATIVA.md'));

        if (! is_file($source)) {
            $this->error('Documento non trovato: '.$source);

            return self::FAILURE;
        }

        $sezioni = $this->parse((string) file_get_contents($source));

        if ($sezioni === []) {
            $this->error('Nessuna sezione riconosciuta: il documento è cambiato in un modo che non so leggere.');

            return self::FAILURE;
        }

        $valori = [];
        $domande = [];
        $daCompilare = [];
        $vuote = [];

        foreach ($sezioni as $sezione) {
            $primaValori = count($valori);
            $primaDomande = count($domande);
            $primaCompilare = count($daCompilare);

            foreach ($sezione['tables'] as $tabella) {
                $this->collect($tabella, $sezione, $valori, $domande, $daCompilare);
            }

            foreach ($sezione['questions'] as $domanda) {
                $domande[] = [
                    'section' => $sezione['title'],
                    'priority' => $sezione['priority'],
                    'question' => $domanda,
                ];
            }

            $prese = (count($valori) - $primaValori)
                + (count($domande) - $primaDomande)
                + (count($daCompilare) - $primaCompilare);

            $this->line(sprintf(
                '  %-58s %d righe',
                mb_strimwidth($sezione['title'], 0, 58, '…'),
                $prese
            ));

            if ($prese === 0) {
                $vuote[] = $sezione['title'];
            }
        }

        if ($vuote !== []) {
            $this->newLine();
            $this->warn('Sezioni che non hanno prodotto nessuna riga:');

            foreach ($vuote as $titolo) {
                $this->line('  - '.$titolo);
            }

            $this->line('Se contengono qualcosa da validare, il foglio lo sta perdendo.');
        }

        $out = (string) ($this->option('out') ?: storage_path('app/validazione-normativa.xlsx'));

        $this->write($out, $valori, $domande, $daCompilare);

        $this->newLine();
        $this->info(sprintf(
            'Scritto %s — %d valori da confermare, %d domande aperte, %d tabelle da compilare.',
            $out,
            count($valori),
            count($domande),
            count($daCompilare)
        ));

        return self::SUCCESS;
    }

    /**
     * Le sezioni del documento, con le loro tabelle e domande numerate.
     *
     * @return array<int, array{title: string, priority: string, tables: array<int, array<int, array<int, string>>>, questions: array<int, string>}>
     */
    private function parse(string $markdown): array
    {
        $righe = preg_split('/\r\n|\r|\n/', $markdown) ?: [];

        $sezioni = [];
        $corrente = null;
        $tabella = [];

        // La riga di prosa precedente: serve a ricucire le domande spezzate
        // dall'andare a capo.
        $precedente = '';

        foreach ($righe as $riga) {
            $pulita = rtrim($riga);

            if (str_starts_with($pulita, '## ')) {
                if ($corrente !== null) {
                    $corrente = $this->closeTable($corrente, $tabella);
                    $sezioni[] = $corrente;
                }

                $tabella = [];

                $titolo = trim(substr($pulita, 3));

                $corrente = [
                    'title' => $this->plain($this->stripPriority($titolo)),
                    'priority' => $this->priorityOf($titolo),
                    'tables' => [],
                    'questions' => [],
                ];

                continue;
            }

            if ($corrente === null) {
                continue;
            }

            // Riga di tabella.
            if (str_starts_with(ltrim($pulita), '|')) {
                $celle = array_map('trim', explode('|', trim(trim($pulita), '|')));

                /*
                 * Si scarta SOLO la riga di separazione (|---|---|).
                 *
                 * Il criterio e' «tutte le celle sono tratti», non «non c'e'
                 * nessuna cella piena»: con il secondo veniva scartata anche
                 * una riga tutta vuota, e le righe vuote sono dati - sono le
                 * righe che il consulente deve riempire. E' il motivo per cui
                 * la tabella dei bandi non arrivava nel foglio.
                 */
                $tratti = array_filter(
                    $celle,
                    fn (string $cella): bool => preg_match('/^:?-{2,}:?$/', $cella) === 1
                );

                $eSeparatore = $celle !== [] && count($tratti) === count($celle);

                if (! $eSeparatore) {
                    $tabella[] = array_map(fn (string $c): string => $this->plain($c), $celle);
                }

                continue;
            }

            // Fine di una tabella.
            if ($tabella !== []) {
                $corrente['tables'][] = $tabella;
                $tabella = [];
            }

            // Domanda numerata: «1. ...».
            if (preg_match('/^\s*(\d+)\.\s+(.*)$/', $pulita, $m) === 1) {
                $corrente['questions'][] = $this->plain($m[2]);

                continue;
            }

            /*
             * Continuazione di una domanda su più righe.
             *
             * Il documento è scritto per essere letto, quindi le domande vanno
             * a capo. Tagliarle alla prima riga darebbe al consulente mezze
             * frasi — e una domanda incomprensibile si salta.
             */
            if ($corrente['questions'] !== [] && preg_match('/^\s{2,}\S/', $pulita) === 1) {
                $ultima = array_key_last($corrente['questions']);
                $corrente['questions'][$ultima] .= ' '.$this->plain(trim($pulita));

                continue;
            }

            /*
             * Le domande in prosa.
             *
             * Non tutte le richieste del documento stanno in un elenco
             * numerato: la piu' importante della sezione sugli scaglioni -
             * «quale delle due dicono i nostri mandati?» - e' una frase in
             * mezzo al testo. La prima versione di questo comando portava nel
             * foglio l'esempio del calcolo e perdeva la domanda: il
             * consulente avrebbe letto due numeri senza sapere cosa gli si
             * chiedeva.
             *
             * Il criterio e' il punto di domanda. Prende qualche riga in piu'
             * del necessario, e va bene cosi': una domanda di troppo si legge
             * e si salta, una che manca non si sa nemmeno che esisteva.
             */
            if (str_contains($pulita, '?') && trim($pulita) !== '') {
                $testo = $this->plain(ltrim(trim($pulita), '> '));

                /*
                 * Si ricuce la riga precedente quando la frase e' spezzata.
                 *
                 * Il documento va a capo a settanta colonne, quindi una
                 * domanda comincia su una riga e il punto interrogativo sta su
                 * quella dopo. Prendendo solo l'ultima riga arrivava al
                 * consulente «operativo, non normativo: ti va bene 60?», che
                 * non si capisce.
                 */
                if ($precedente !== '' && preg_match('/[.:;!?]\\s*$/u', $precedente) !== 1) {
                    $testo = $this->plain(ltrim(trim($precedente), '> ')).' '.$testo;
                }

                if ($testo !== '' && ! in_array($testo, $corrente['questions'], true)) {
                    $corrente['questions'][] = $testo;
                }

                $precedente = '';

                continue;
            }

            $precedente = $pulita;
        }

        if ($corrente !== null) {
            $corrente = $this->closeTable($corrente, $tabella);
            $sezioni[] = $corrente;
        }

        // Le sezioni di servizio non vanno al consulente: non contengono
        // niente da validare e lo manderebbero a leggere di codice.
        return array_values(array_filter(
            $sezioni,
            fn (array $sezione): bool => ! str_contains(mb_strtolower($sezione['title']), 'per chi sviluppa')
                && ! str_contains(mb_strtolower($sezione['title']), 'cosa succede dopo')
        ));
    }

    /**
     * @param  array{title: string, priority: string, tables: array<int, array<int, array<int, string>>>, questions: array<int, string>}  $sezione
     * @param  array<int, array<int, string>>  $tabella
     * @return array{title: string, priority: string, tables: array<int, array<int, array<int, string>>>, questions: array<int, string>}
     */
    private function closeTable(array $sezione, array $tabella): array
    {
        if ($tabella !== []) {
            $sezione['tables'][] = $tabella;
        }

        return $sezione;
    }

    /**
     * Smista una tabella: valori da confermare oppure domande.
     *
     * La regola è una e deterministica: **se la tabella ha una colonna
     * «Confermi?» è un elenco di valori**, altrimenti le sue righe sono cose
     * da compilare o da spiegare, e finiscono fra le domande. Una regola che
     * indovinasse dal contenuto avrebbe sbagliato in silenzio.
     *
     * @param  array<int, array<int, string>>  $tabella
     * @param  array{title: string, priority: string}  $sezione
     * @param  array<int, array<string, string>>  $valori
     * @param  array<int, array<string, string>>  $domande
     * @param  array<int, array<string, mixed>>  $vuote
     */
    private function collect(
        array $tabella,
        array $sezione,
        array &$valori,
        array &$domande,
        array &$vuote,
    ): void {
        if ($tabella === []) {
            return;
        }

        $intestazione = $tabella[0];
        $righe = array_slice($tabella, 1);

        $haConfermi = false;

        foreach ($intestazione as $cella) {
            if (str_contains(mb_strtolower($cella), 'confermi')) {
                $haConfermi = true;
            }
        }

        if ($haConfermi) {
            $this->collectValues($intestazione, $righe, $sezione, $valori);

            return;
        }

        /*
         * Tabella con le righe vuote: e' da compilare da zero.
         *
         * Scartandone le righe - perche' sono vuote - il foglio perderebbe
         * l'intera richiesta, e il consulente non saprebbe nemmeno che
         * esiste. E' quello che faceva la prima versione con la tabella dei
         * bandi e del loro settore de minimis.
         */
        $righeVuote = 0;
        $suggerimenti = [];

        foreach ($righe as $riga) {
            if (implode('', $riga) === '') {
                $righeVuote++;

                continue;
            }

            $suggerimenti[] = implode(' | ', array_filter($riga, fn (string $c): bool => $c !== ''));
        }

        /*
         * Basta UNA riga vuota perche' la tabella sia da compilare.
         *
         * Pretendere che lo fossero tutte non bastava: la tabella dei bandi ha
         * una riga con i valori ammessi («generale / agricoltura / pesca /
         * SIEG») e due bianche sotto. Con il criterio stretto finiva fra le
         * domande, le due righe bianche venivano scartate perche' vuote, e
         * della richiesta restava una riga che diceva solo «generale /
         * agricoltura / pesca / SIEG» - senza che si capisse cosa farne.
         */
        if ($righeVuote > 0) {
            $vuote[] = [
                'section' => $sezione['title'],
                'priority' => $sezione['priority'],
                'headers' => $intestazione,
                'hints' => $suggerimenti,
            ];

            return;
        }

        foreach ($righe as $riga) {
            $testo = implode(' — ', array_filter($riga, fn (string $c): bool => $c !== ''));

            if (trim($testo) === '') {
                continue;
            }

            $domande[] = [
                'section' => $sezione['title'],
                'priority' => $sezione['priority'],
                'question' => $testo,
            ];
        }
    }

    /**
     * Una riga del foglio per ogni NUMERO da confermare.
     *
     * Quali colonne sono valori e quali descrivono la voce lo decidono **i
     * dati**, non i nomi delle colonne: una colonna i cui valori non
     * contengono nessuna cifra descrive (la classe d'impresa, la dimensione,
     * la gravita'), una che contiene cifre e' un valore da confermare.
     *
     * Serve perche' le tabelle del documento non hanno tutte la stessa forma:
     * le soglie dimensionali hanno TRE numeri per riga (ULA, fatturato,
     * attivo). Mettendone uno nella colonna «valore» e gli altri due nelle
     * note - come faceva la prima versione - due numeri su tre restavano
     * senza una casella in cui confermarli.
     *
     * @param  array<int, string>  $intestazione
     * @param  array<int, array<int, string>>  $righe
     * @param  array{title: string, priority: string}  $sezione
     * @param  array<int, array<string, string>>  $valori
     */
    private function collectValues(array $intestazione, array $righe, array $sezione, array &$valori): void
    {
        $ignorate = [];
        $numeriche = [];

        foreach ($intestazione as $indice => $nome) {
            $minuscolo = mb_strtolower($nome);

            if (str_contains($minuscolo, 'confermi')
                || str_contains($minuscolo, 'fonte')
                || str_contains($minuscolo, 'note')) {
                $ignorate[$indice] = true;

                continue;
            }

            if ($indice === 0) {
                // La prima colonna descrive sempre: e' il nome della voce.
                continue;
            }

            foreach ($righe as $riga) {
                if (preg_match('/\d/', $riga[$indice] ?? '') === 1) {
                    $numeriche[$indice] = true;

                    break;
                }
            }
        }

        foreach ($righe as $riga) {
            $descrizione = [];

            foreach ($intestazione as $indice => $nome) {
                if (isset($ignorate[$indice]) || isset($numeriche[$indice])) {
                    continue;
                }

                $cella = $riga[$indice] ?? '';

                if ($cella !== '') {
                    $descrizione[] = $cella;
                }
            }

            $voce = implode(' · ', $descrizione);

            if ($numeriche === []) {
                // Nessun numero: la riga resta una voce sola da confermare.
                $valori[] = [
                    'section' => $sezione['title'],
                    'priority' => $sezione['priority'],
                    'item' => $voce,
                    'current' => $riga[1] ?? '',
                    'extra' => '',
                ];

                continue;
            }

            foreach (array_keys($numeriche) as $indice) {
                $cella = $riga[$indice] ?? '';

                if ($cella === '') {
                    continue;
                }

                $valori[] = [
                    'section' => $sezione['title'],
                    'priority' => $sezione['priority'],
                    'item' => $voce === '' ? $intestazione[$indice] : $voce,

                    /*
                     * «Cosa» si riempie solo se serve a distinguere.
                     *
                     * Con un valore per riga l'intestazione e' generica
                     * («Valore nel sistema») e ripeterla su ogni riga occupa
                     * una colonna per non dire niente. Con tre numeri sulla
                     * stessa voce invece e' l'unica cosa che li distingue.
                     */
                    'attribute' => count($numeriche) > 1 ? $intestazione[$indice] : '',

                    'current' => $cella,
                    'extra' => '',
                ];
            }
        }
    }

    private function stripPriority(string $titolo): string
    {
        return trim((string) preg_replace('/\s*—\s*priorità.*$/ui', '', $titolo));
    }

    private function priorityOf(string $titolo): string
    {
        if (preg_match('/priorità\s*\*{0,2}(alta|media|bassa)/ui', $titolo, $m) === 1) {
            return mb_strtolower($m[1]);
        }

        return '';
    }

    /**
     * Togliere la punteggiatura di Markdown.
     *
     * Il consulente apre un Excel: `**300.000 €**` con gli asterischi lo fa
     * sembrare un errore del file.
     */
    private function plain(string $testo): string
    {
        $pulito = preg_replace('/`([^`]*)`/u', '$1', $testo) ?? $testo;
        $pulito = preg_replace('/\*\*([^*]*)\*\*/u', '$1', $pulito) ?? $pulito;
        $pulito = preg_replace('/\*([^*]*)\*/u', '$1', $pulito) ?? $pulito;
        $pulito = preg_replace('/\[([^\]]*)\]\([^)]*\)/u', '$1', $pulito) ?? $pulito;

        return trim($pulito);
    }

    /**
     * @param  array<int, array<string, string>>  $valori
     * @param  array<int, array<string, string>>  $domande
     * @param  array<int, array<string, mixed>>  $daCompilare
     */
    private function write(string $path, array $valori, array $domande, array $daCompilare): void
    {
        $spreadsheet = new Spreadsheet;

        $foglio = $spreadsheet->getActiveSheet();
        $foglio->setTitle('Valori da confermare');

        $foglio->fromArray([[
            'Sezione', 'Priorità', 'Voce', 'Cosa', 'Valore nel sistema',
            'Confermo (S/N)', 'Valore corretto', 'Fonte', 'Note',
        ]], null, 'A1');

        $riga = 2;

        foreach ($valori as $voce) {
            $foglio->fromArray([[
                $voce['section'],
                $voce['priority'],
                $voce['item'],

                // Che cosa e' quel numero: «ULA massimi», «Fatturato
                // massimo». Senza, tre numeri sulla stessa voce sono
                // indistinguibili.
                $voce['attribute'] ?? '',

                $voce['current'],
                '',
                '',
                '',
                $voce['extra'],
            ]], null, 'A'.$riga);
            $riga++;
        }

        $this->style($foglio, 'A1:I1', [12, 10, 40, 24, 24, 14, 20, 26, 24], $riga - 1);

        $secondo = $spreadsheet->createSheet();
        $secondo->setTitle('Domande aperte');

        $secondo->fromArray([[
            'Sezione', 'Priorità', 'Domanda', 'Risposta', 'Fonte',
        ]], null, 'A1');

        $riga = 2;

        foreach ($domande as $domanda) {
            $secondo->fromArray([[
                $domanda['section'],
                $domanda['priority'],
                $domanda['question'],
                '',
                '',
            ]], null, 'A'.$riga);
            $secondo->getRowDimension($riga)->setRowHeight(-1);
            $riga++;
        }

        $this->style($secondo, 'A1:E1', [12, 10, 72, 60, 26], $riga - 1);

        /*
         * Domanda e risposta vanno a capo dentro la cella.
         *
         * Qui si risponde per iscritto, e una formula di bilancio o una regola
         * di aggregazione non sta su una riga: senza il ritorno a capo il
         * testo scritto sparisce sotto la colonna accanto e chi compila crede
         * di averlo perso.
         */
        $ultima = max(2, $riga - 1);

        foreach (['C', 'D'] as $colonna) {
            $secondo->getStyle($colonna.'2:'.$colonna.$ultima)
                ->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
        }

        /*
         * Le tabelle da compilare da zero.
         *
         * Hanno un foglio loro e non una riga fra le domande: «per ogni bando
         * che seguiamo, in quale settore de minimis ricade» non si risponde in
         * una casella, si risponde in un elenco. Con le intestazioni e righe
         * bianche gia' pronte, si capisce cosa va scritto senza spiegarlo.
         */
        if ($daCompilare !== []) {
            $terzoFoglio = $spreadsheet->createSheet();
            $terzoFoglio->setTitle('Da compilare');

            $riga = 1;

            foreach ($daCompilare as $blocco) {
                $terzoFoglio->setCellValue('A'.$riga, $blocco['section']);
                $terzoFoglio->getStyle('A'.$riga)->getFont()->setBold(true)->setSize(12);
                $riga += 2;

                /** @var array<int, string> $intestazioni */
                $intestazioni = $blocco['headers'];

                $terzoFoglio->fromArray([$intestazioni], null, 'A'.$riga);
                $terzoFoglio->getStyle('A'.$riga.':'.chr(ord('A') + count($intestazioni) - 1).$riga)
                    ->getFont()->setBold(true);
                $riga++;

                /** @var array<int, string> $suggerimenti */
                $suggerimenti = $blocco['hints'] ?? [];

                // I valori ammessi, dove il documento li elenca: senza, la
                // colonna «settore» si riempie con parole inventate.
                foreach ($suggerimenti as $suggerimento) {
                    $terzoFoglio->setCellValue('A'.$riga, 'valori ammessi: '.trim($suggerimento, ' |'));
                    $terzoFoglio->getStyle('A'.$riga)->getFont()->setItalic(true);
                    $riga++;
                }

                // Dodici righe bianche: un elenco con tre righe suggerisce che
                // i bandi siano tre.
                $riga += 12;
                $riga += 1;
            }

            foreach (range('A', 'E') as $colonna) {
                $terzoFoglio->getColumnDimension($colonna)->setWidth(34);
            }
        }

        $terzo = $spreadsheet->createSheet();
        $terzo->setTitle('Istruzioni');

        $terzo->fromArray([
            ['Scheda di validazione normativa — FIANCA Growth'],
            [],
            ['Nessuno dei valori nel foglio «Valori da confermare» è stato verificato su fonte'],
            ['normativa: sono stati messi per far funzionare il sistema, e nell\'interfaccia'],
            ['compaiono con un avviso «Regola da validare» accanto a ogni numero che ne deriva.'],
            [],
            ['Per ogni riga basta: S nella colonna «Confermo», oppure il valore giusto nella'],
            ['colonna «Valore corretto». Dove hai la fonte (norma, articolo, bando) scrivila:'],
            ['serve a chi rileggerà fra un anno.'],
            [],
            ['Le voci confermate perdono l\'etichetta «da validare». Le voci corrette si'],
            ['cambiano da pannello, senza rilasci. Le voci «non si applica» si disattivano'],
            ['invece di essere cancellate, così resta la traccia della decisione.'],
            [],
            ['Il foglio «Domande aperte» contiene le cose che non sono un valore da spuntare:'],
            ['regole che mancano e formule da definire. Si risponde nella colonna «Risposta»,'],
            ['riga per riga: le domande sono già spezzate per singolo aspetto, così non serve'],
            ['scrivere un testo unico. Il testo va a capo dentro la cella.'],
        ], null, 'A1');

        $terzo->getColumnDimension('A')->setWidth(95);
        $terzo->getStyle('A1')->getFont()->setBold(true)->setSize(13);

        $spreadsheet->setActiveSheetIndex(0);

        $cartella = dirname($path);

        if (! is_dir($cartella)) {
            mkdir($cartella, 0777, true);
        }

        (new Xlsx($spreadsheet))->save($path);
    }

    /**
     * @param  array<int, int>  $larghezze
     */
    private function style(mixed $foglio, string $intestazione, array $larghezze, int $ultimaRiga): void
    {
        $foglio->getStyle($intestazione)->getFont()->setBold(true);
        $foglio->getStyle($intestazione)->getFill()
            ->setFillType(Fill::FILL_SOLID)
            ->getStartColor()->setRGB('EEF2FF');

        $foglio->getStyle($intestazione)->getAlignment()
            ->setVertical(Alignment::VERTICAL_CENTER);

        $colonne = range('A', chr(ord('A') + count($larghezze) - 1));

        foreach ($colonne as $indice => $colonna) {
            $foglio->getColumnDimension($colonna)->setWidth($larghezze[$indice]);
        }

        // Intestazione sempre visibile: una scheda di sessanta righe si
        // compila scorrendo, e senza il blocco si perde di vista la colonna.
        $foglio->freezePane('A2');

        if ($ultimaRiga >= 2) {
            $foglio->setAutoFilter($intestazione[0].'1:'.$colonne[count($colonne) - 1].$ultimaRiga);
        }
    }
}
