<?php

namespace App\Console\Commands;

use App\Models\ClientDocument;
use Illuminate\Console\Command;

/**
 * Verifica che un ripristino sia completo e non solo riuscito.
 *
 * Il database contiene i **percorsi** dei documenti, non i documenti. Un
 * ripristino del solo database — o con un archivio dello storage più vecchio
 * del dump — dà una piattaforma che parte, mostra le pratiche, elenca i
 * documenti, e risponde «file non trovato» a ogni download. È lo scenario
 * peggiore proprio perché **sembra funzionare**: nessun errore nei log, niente
 * da indagare, e ce ne si accorge quando un cliente chiede un suo documento.
 *
 * Questo comando confronta le due metà: per ogni riga in `client_documents`
 * guarda se il file c'è davvero sotto la radice dello storage ripristinato.
 *
 * Non è una verifica dell'integrità dei byte: un file troncato passerebbe. Per
 * quello ci sono gli `file_hash` già in tabella, e `--check-hash` li usa — ma
 * costa un hash per documento, quindi non è il comportamento predefinito su
 * archivi grandi.
 */
class VerifyRestore extends Command
{
    protected $signature = 'fianca:verify-restore
        {--root= : radice dello storage ripristinato (obbligatoria)}
        {--check-hash : confronta anche gli hash, non solo la presenza}
        {--limit=0 : ferma il controllo dopo N documenti (0 = tutti)}';

    protected $description = 'Controlla che i file dei documenti esistano nello storage ripristinato.';

    public function handle(): int
    {
        /*
         * La radice arriva come argomento e non dall'ambiente.
         *
         * Con la configurazione in cache - cioe' in produzione, dove questo
         * comando serve - `env()` restituisce null: il comando avrebbe
         * cercato i file sotto una radice vuota e li avrebbe dichiarati tutti
         * mancanti. Un allarme falso durante un ripristino e' peggio di
         * nessun allarme, perche' manda a cercare un guasto che non c'e'
         * mentre il sistema e' giu'.
         */
        $root = (string) $this->option('root');

        if ($root === '') {
            $this->error('Serve la radice dello storage ripristinato: --root=/percorso');

            return self::FAILURE;
        }

        $root = rtrim(str_replace('\\', '/', $root), '/');

        if (! is_dir($root)) {
            $this->error("La radice non esiste o non e' una directory: {$root}");

            return self::FAILURE;
        }

        /*
         * `withoutTenancy()`: la verifica guarda TUTTI gli studi.
         *
         * Un ripristino parziale che perde i documenti di un solo studio è
         * esattamente il guasto che un controllo filtrato per studio non
         * vedrebbe - e sarebbe quello studio a scoprirlo.
         */
        $query = ClientDocument::withoutTenancy()->orderBy('id');

        $limite = (int) $this->option('limit');

        $totali = 0;
        $mancanti = [];
        $diversi = [];
        $senzaPercorso = 0;

        $controllaHash = (bool) $this->option('check-hash');

        $query->chunk(500, function ($documenti) use (
            $root, &$totali, &$mancanti, &$diversi, &$senzaPercorso, $controllaHash, $limite
        ): bool {
            foreach ($documenti as $documento) {
                /** @var ClientDocument $documento */
                $totali++;

                $percorso = (string) $documento->path;

                if ($percorso === '') {
                    // Una riga senza percorso non è un file mancante: è una
                    // riga incoerente, e va contata a parte per non far
                    // sembrare rotto il ripristino.
                    $senzaPercorso++;

                    continue;
                }

                $file = $root.'/'.ltrim(str_replace('\\', '/', $percorso), '/');

                if (! is_file($file)) {
                    $mancanti[] = [
                        'id' => $documento->id,
                        'title' => (string) $documento->title,
                        'path' => $percorso,
                    ];

                    continue;
                }

                if ($controllaHash && filled($documento->file_hash)) {
                    if (hash_file('sha256', $file) !== $documento->file_hash) {
                        $diversi[] = [
                            'id' => $documento->id,
                            'title' => (string) $documento->title,
                            'path' => $percorso,
                        ];
                    }
                }

                if ($limite > 0 && $totali >= $limite) {
                    return false;
                }
            }

            return true;
        });

        $this->line(sprintf('    %d documenti controllati sotto %s', $totali, $root));

        if ($senzaPercorso > 0) {
            $this->warn(sprintf(
                '    %d righe senza percorso: non sono file mancanti, sono righe incoerenti.',
                $senzaPercorso
            ));
        }

        if ($mancanti === [] && $diversi === []) {
            /*
             * Zero documenti non è un successo, e dirlo «ok» sarebbe la
             * bugia più comoda: su un database vuoto questo comando passerebbe
             * sempre, e la prova di ripristino risulterebbe superata senza
             * aver verificato niente.
             */
            if ($totali === 0) {
                /*
                 * Due righe corte e non un paragrafo.
                 *
                 * Una riga lunga viene mandata a capo dalla larghezza del
                 * terminale, e una frase spezzata a metà si legge peggio
                 * proprio quando conta — oltre a rendere fragile il test che
                 * la verifica.
                 */
                $this->warn('    NESSUN documento in archivio: non ha controllato nulla.');
                $this->warn('    Su un database con documenti sarebbe un successo; qui no.');

                return self::SUCCESS;
            }

            $this->info('    ok: tutti i file dei documenti sono presenti nello storage ripristinato.');

            return self::SUCCESS;
        }

        foreach (array_slice($mancanti, 0, 10) as $riga) {
            $this->error(sprintf('    manca: #%d %s (%s)', $riga['id'], $riga['title'], $riga['path']));
        }

        if (count($mancanti) > 10) {
            $this->error(sprintf('    ... e altri %d file mancanti.', count($mancanti) - 10));
        }

        foreach (array_slice($diversi, 0, 10) as $riga) {
            $this->error(sprintf('    diverso: #%d %s (%s)', $riga['id'], $riga['title'], $riga['path']));
        }

        $this->newLine();
        $this->error(sprintf(
            '    %d file mancanti e %d diversi su %d documenti. Il ripristino NON e\' completo: '
            .'la piattaforma partirebbe e ogni download di questi documenti risponderebbe '
            .'«file non trovato».',
            count($mancanti),
            count($diversi),
            $totali
        ));

        return self::FAILURE;
    }
}
