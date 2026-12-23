<?php

namespace App\Services\Documents\Import;

use App\Models\DocumentType;
use App\Models\GrantApplication;
use App\Models\ImportBatch;
use App\Models\User;
use App\Services\Documents\ClientDocumentService;
use App\Services\Documents\ImportBatchService;
use Illuminate\Http\UploadedFile;
use RuntimeException;

/**
 * L'import dei documenti di una pratica, da qualunque sorgente.
 *
 * Le regole stanno qui, una volta sola, per la cartella locale e per il Drive:
 *
 * - **non classifica dal contenuto.** Il tipo si riconosce dal nome del file,
 *   per parole chiave — ripetibile e spiegabile — e quello che non si
 *   riconosce entra come «Altro documento», visibile. Un documento con il tipo
 *   sbagliato è peggio di uno senza tipo, perché il secondo si vede;
 * - **non abbina a un acquisto.** L'abbinamento passa dalla coda dove lo
 *   conferma una persona;
 * - **non inventa la data del documento**: sta sul documento, non nel nome
 *   del file né nella data di modifica;
 * - **un file rifiutato non ferma l'import**: si conta, si dice quale, si va
 *   avanti;
 * - **ogni import si registra** (autore, sorgente, conteggi) e ogni documento
 *   porta l'id del suo import, così si annulla per intero.
 */
class DocumentFolderImporter
{
    /**
     * Le estensioni che si importano: elenco chiuso, non «tutto tranne».
     *
     * Una cartella copiata da un NAS contiene file di sistema, miniature, lock
     * di Office: importarli riempirebbe l'archivio di spazzatura con l'aria di
     * documenti.
     *
     * @var array<int, string>
     */
    public const ESTENSIONI = ['pdf', 'xml', 'p7m', 'jpg', 'jpeg', 'png', 'docx', 'xlsx', 'doc', 'xls'];

    /**
     * Il tipo di documento riconosciuto dal nome del file.
     *
     * @var array<string, array<int, string>>
     */
    private const INDIZI = [
        'visura_camerale' => ['visura'],
        'durc' => ['durc'],
        'bilancio' => ['bilancio'],
        'contratto' => ['contratto'],
        'preventivo' => ['preventivo', 'offerta'],
        'accettazione_preventivo' => ['accettazione', 'preventivo firmato'],
        'conferma_ordine' => ['conferma ordine', 'conferma d ordine', 'ordine'],
        'ddt' => ['ddt', 'bolla', 'documento di trasporto'],
        'fattura' => ['fattura', 'ft '],
        'contabile_bonifico' => ['contabile', 'bonifico', 'cro'],
        'estratto_conto' => ['estratto conto', 'estrattoconto'],
        'liberatoria_fornitore' => ['liberatoria'],
        'contratto_leasing' => ['leasing'],
        'perizia_giurata_collegate' => ['perizia'],
        'domanda_presentata' => ['domanda'],
        'provvedimento_concessione' => ['concessione', 'determina', 'provvedimento'],
    ];

    public function __construct(
        private readonly ClientDocumentService $documents,
        private readonly ImportBatchService $imports,
    ) {}

    /**
     * @return array{
     *     batch: ImportBatch|null,
     *     imported: int,
     *     skipped: int,
     *     per_type: array<string, int>,
     *     rows: array<int, array{name: string, type: string}>,
     *     problems: array<int, string>,
     * }
     */
    public function run(GrantApplication $pratica, ImportSource $sorgente, ?User $attore, bool $prova = false): array
    {
        $cliente = $pratica->client;

        if ($cliente === null) {
            throw new RuntimeException('La pratica non è collegata a nessuna azienda.');
        }

        if ($attore === null && ! $prova) {
            throw new RuntimeException(
                'Serve un utente da registrare come autore: un documento importato senza autore '
                .'non si può ricondurre a nessuno.'
            );
        }

        $import = $prova ? null : $this->imports->open($pratica, $sorgente->origin(), $sorgente->label(), $attore);

        $importati = 0;
        $saltati = 0;
        $problemi = [];
        $perTipo = [];
        $righe = [];

        foreach ($sorgente->files() as $file) {
            $nome = $file['name'];
            $estensione = mb_strtolower(pathinfo($nome, PATHINFO_EXTENSION));

            if (! in_array($estensione, self::ESTENSIONI, true) || str_starts_with($nome, '~$')) {
                continue;
            }

            $codice = $this->tipoRiconosciuto($nome);
            $perTipo[$codice] = ($perTipo[$codice] ?? 0) + 1;
            $righe[] = ['name' => $nome, 'type' => $codice];

            if ($prova) {
                $importati++;

                continue;
            }

            $tipo = DocumentType::query()->where('code', $codice)->first()
                ?? DocumentType::query()->where('code', 'altro')->first();

            if ($tipo === null) {
                $problemi[] = sprintf('%s: nessun tipo di documento disponibile in catalogo.', $nome);
                $saltati++;

                continue;
            }

            try {
                $this->documents->store(
                    client: $cliente,
                    type: $tipo,
                    file: new UploadedFile($file['path'], $nome, null, null, true),
                    data: [
                        'title' => pathinfo($nome, PATHINFO_FILENAME),
                        'notes' => $sorgente->origin() === ImportBatch::SOURCE_DRIVE
                            ? sprintf('Importato dal Drive condiviso, cartella %s', $sorgente->label())
                            : sprintf('Importato da cartella: %s', $sorgente->label()),
                        'import_batch_id' => $import?->id,
                        'drive_file_id' => $file['drive_file_id'] ?? null,
                    ],
                    actor: $attore,
                );

                $importati++;
            } catch (RuntimeException $errore) {
                $problemi[] = sprintf('%s: %s', $nome, $errore->getMessage());
                $saltati++;
            }
        }

        /*
         * I file che la sorgente non ha procurato contano come saltati.
         *
         * Un file del Drive che non si è scaricato non è «non importabile»:
         * è un file che manca, e il resoconto lo deve dire insieme agli altri.
         */
        foreach ($sorgente->problems() as $problema) {
            $problemi[] = $problema;
            $saltati++;
        }

        if ($import !== null) {
            $this->imports->recordCounts($import, $importati, $saltati);
        }

        ksort($perTipo);

        return [
            'batch' => $import,
            'imported' => $importati,
            'skipped' => $saltati,
            'per_type' => $perTipo,
            'rows' => $righe,
            'problems' => $problemi,
        ];
    }

    /**
     * Il tipo riconosciuto dal nome del file, o `altro`.
     *
     * Confronto su parola intera: «ordine» dentro «straordinario» non è una
     * conferma d'ordine, e un riconoscimento falso in un import massivo passa
     * inosservato.
     */
    public function tipoRiconosciuto(string $nome): string
    {
        $normalizzato = mb_strtolower(
            (string) preg_replace('/[_\-.]+/', ' ', pathinfo($nome, PATHINFO_FILENAME))
        );

        foreach (self::INDIZI as $codice => $parole) {
            foreach ($parole as $parola) {
                $pattern = '/(?<![\p{L}\p{N}])'.preg_quote($parola, '/').'(?![\p{L}\p{N}])/u';

                if (preg_match($pattern, $normalizzato) === 1) {
                    return $codice;
                }
            }
        }

        return 'altro';
    }
}
