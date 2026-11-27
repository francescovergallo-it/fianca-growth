<?php

namespace App\Console\Commands;

use App\Models\DocumentType;
use App\Models\GrantApplication;
use App\Models\ImportBatch;
use App\Models\User;
use App\Services\Documents\ClientDocumentService;
use App\Services\Documents\ImportBatchService;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;
use RuntimeException;

/**
 * Importa i documenti di una pratica da una cartella locale.
 *
 * A che serve
 * -----------
 * Le pratiche MiniPIA già gestite hanno i loro documenti su un NAS o su un
 * Drive condiviso, in cartelle organizzate a mano. Caricarli uno per uno
 * dall'interfaccia, per decine di pratiche, significherebbe non caricarli.
 *
 * Perché una cartella LOCALE e non il NAS
 * ---------------------------------------
 * Il NAS **non si collega** alla piattaforma in questa fase: è una scelta del
 * brief, e una buona. Collegarlo vorrebbe dire credenziali di rete dentro
 * l'applicazione, un percorso che cambia, e un import che legge una cartella
 * che qualcuno sta riorganizzando. Il personale copia i file in una cartella,
 * e da lì si importa.
 *
 * Quello che l'import NON fa
 * --------------------------
 * **Non classifica.** Ogni file entra in archivio con il tipo che si riesce a
 * riconoscere dal nome, e se non si riconosce entra come «Altro documento» —
 * visibile, da classificare. Indovinare il tipo dal contenuto, su un import
 * massivo, produrrebbe centinaia di documenti classificati male e nessuno che
 * se ne accorge: un documento con il tipo sbagliato è peggio di uno senza
 * tipo, perché il secondo si vede.
 *
 * **Non abbina a un acquisto.** L'abbinamento passa dalla coda «da abbinare»
 * (fase 4), dove una persona conferma. Un import che abbina da sé riempirebbe
 * i dossier di documenti plausibili e sbagliati.
 */
class ImportFolder extends Command
{
    protected $signature = 'fianca:import-folder
        {application : id della pratica}
        {path : cartella locale da cui importare}
        {--dry-run : elenca che cosa farebbe, senza importare}
        {--actor= : id dell utente da registrare come autore}';

    protected $description = 'Importa i documenti di una pratica da una cartella locale.';

    /**
     * Le estensioni che si importano.
     *
     * Un elenco chiuso e non «tutto tranne»: una cartella copiata da un NAS
     * contiene file di sistema, miniature, lock di Office, e importarli
     * riempirebbe l'archivio di spazzatura con l'aria di documenti.
     *
     * @var array<int, string>
     */
    private const ESTENSIONI = ['pdf', 'xml', 'p7m', 'jpg', 'jpeg', 'png', 'docx', 'xlsx', 'doc', 'xls'];

    /**
     * Il tipo di documento riconosciuto dal nome del file.
     *
     * Parole chiave e non intelligenza: è ripetibile, si spiega («conteneva la
     * parola DDT») e si corregge aggiungendo una parola. Dove non riconosce
     * niente usa «Altro documento», che è visibile e si classifica a mano.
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
        'domanda_presentata' => ['domanda'],
        'provvedimento_concessione' => ['concessione', 'determina', 'provvedimento'],
    ];

    public function handle(ClientDocumentService $documenti, ImportBatchService $imports): int
    {
        /*
         * `withoutTenancy()` restituisce un Builder generico: senza l'ipotesi
         * di tipo, PHPStan non sa che riga torna - e nemmeno chi legge.
         */
        /** @var GrantApplication|null $pratica */
        $pratica = GrantApplication::withoutTenancy()
            ->with('client')
            ->find((int) $this->argument('application'));

        if ($pratica === null) {
            $this->error('Pratica non trovata.');

            return self::FAILURE;
        }

        $cliente = $pratica->client;

        if ($cliente === null) {
            $this->error('La pratica non è collegata a nessuna azienda.');

            return self::FAILURE;
        }

        $cartella = (string) $this->argument('path');

        if (! is_dir($cartella)) {
            $this->error("La cartella «{$cartella}» non esiste.");

            return self::FAILURE;
        }

        $prova = (bool) $this->option('dry-run');

        $attore = $this->risolviAttore();

        if ($attore === null && ! $prova) {
            /*
             * Un import senza autore non si registra.
             *
             * Fra sei mesi, su un documento importato, la prima domanda è
             * «chi l'ha messo qui»: una traccia senza nome non risponde, e
             * un nome inventato risponde male.
             */
            $this->error(
                'Serve un utente da registrare come autore: --actor=<id>. '
                .'Un documento importato senza autore non si può ricondurre a nessuno.'
            );

            return self::FAILURE;
        }

        $this->line(sprintf(
            '%sImport nella pratica %s (%s) da %s',
            $prova ? 'PROVA A VUOTO — ' : '',
            $pratica->code ?? ('#'.$pratica->id),
            $cliente->company_name,
            $cartella
        ));
        $this->newLine();

        $file = $this->fileDaImportare($cartella);

        if ($file === []) {
            $this->warn('Nessun file importabile nella cartella.');
            $this->line('Estensioni accettate: '.implode(', ', self::ESTENSIONI));

            return self::SUCCESS;
        }

        /*
         * L'import si registra prima di importare.
         *
         * Ogni documento porta l'id del suo import: è quello che permette di
         * annullarlo per intero, invece di cercare le note per testo.
         */
        $import = $prova
            ? null
            : $imports->open($pratica, ImportBatch::SOURCE_FOLDER, $cartella, $attore);

        $importati = 0;
        $saltati = 0;
        $problemi = [];
        $perTipo = [];

        foreach ($file as $percorso) {
            $nome = basename($percorso);
            $codice = $this->tipoRiconosciuto($nome);

            $perTipo[$codice] = ($perTipo[$codice] ?? 0) + 1;

            if ($prova) {
                $this->line(sprintf('    %s → %s', $nome, $codice));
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
                $documenti->store(
                    client: $cliente,
                    type: $tipo,
                    file: new UploadedFile($percorso, $nome, null, null, true),
                    data: [
                        'title' => pathinfo($nome, PATHINFO_FILENAME),
                        'notes' => sprintf('Importato da cartella: %s', $cartella),
                        'import_batch_id' => $import?->id,

                        /*
                         * Nessuna data inventata.
                         *
                         * La data del documento sta sul documento, non nel
                         * nome del file: dedurla dalla data di modifica
                         * produrrebbe scadenze calcolate su quando qualcuno
                         * ha copiato il file.
                         */
                    ],
                    actor: $attore,
                );

                $importati++;
            } catch (RuntimeException $errore) {
                /*
                 * Un file rifiutato non ferma l'import.
                 *
                 * Su centinaia di file, fermarsi al primo problema
                 * significherebbe ricominciare ogni volta: si conta, si dice
                 * quale, e si va avanti.
                 */
                $problemi[] = sprintf('%s: %s', $nome, $errore->getMessage());
                $saltati++;
            }
        }

        $this->newLine();
        $this->line(sprintf(
            '%s: %d file, %d saltati.',
            $prova ? 'Sarebbero importati' : 'Importati',
            $importati,
            $saltati
        ));

        $this->newLine();
        $this->line('Per tipo riconosciuto dal nome:');

        ksort($perTipo);

        foreach ($perTipo as $codice => $quanti) {
            $this->line(sprintf('    %-32s %d', $codice, $quanti));
        }

        if (($perTipo['altro'] ?? 0) > 0) {
            $this->newLine();
            $this->warn(sprintf(
                '%d file non riconosciuti dal nome: sono entrati come «Altro documento» e '
                .'vanno classificati a mano. Non si indovina il tipo dal contenuto: un '
                .'documento con il tipo sbagliato è peggio di uno senza tipo, perché il '
                .'secondo si vede.',
                $perTipo['altro']
            ));
        }

        /*
         * I problemi si stampano tutti.
         *
         * Sono i file su cui c'era qualcosa da guardare: troncarli nasconde
         * esattamente quello che serve per rimediare.
         */
        if ($problemi !== []) {
            $this->newLine();
            $this->warn(sprintf('%d file con problemi:', count($problemi)));

            foreach ($problemi as $problema) {
                $this->line('    '.$problema);
            }
        }

        if ($import !== null) {
            $imports->recordCounts($import, $importati, $saltati);

            $this->newLine();
            $this->line(sprintf('Import n. %d registrato, DA CONFERMARE.', $import->id));
            $this->line(sprintf('    conferma: php artisan fianca:import-batch %d confirm --actor=<id>', $import->id));
            $this->line(sprintf('    annulla:  php artisan fianca:import-batch %d cancel --actor=<id>', $import->id));
        }

        $this->newLine();
        $this->line('Nessun documento è stato abbinato a un acquisto: l\'abbinamento passa');
        $this->line('dalla coda «da abbinare», dove lo conferma una persona.');

        return self::SUCCESS;
    }

    /**
     * I file importabili, ricorsivamente.
     *
     * @return array<int, string>
     */
    private function fileDaImportare(string $cartella): array
    {
        $trovati = [];

        $iteratore = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($cartella, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iteratore as $voce) {
            if (! $voce instanceof \SplFileInfo || ! $voce->isFile()) {
                continue;
            }

            $estensione = mb_strtolower($voce->getExtension());

            if (! in_array($estensione, self::ESTENSIONI, true)) {
                continue;
            }

            /*
             * I file temporanei di Office si saltano.
             *
             * Iniziano per `~$` e sono lock, non documenti: importarli
             * produrrebbe righe in archivio che nessuno riesce ad aprire.
             */
            if (str_starts_with($voce->getFilename(), '~$')) {
                continue;
            }

            $trovati[] = $voce->getPathname();
        }

        sort($trovati);

        return $trovati;
    }

    /**
     * Il tipo riconosciuto dal nome del file, o `altro`.
     */
    private function tipoRiconosciuto(string $nome): string
    {
        $normalizzato = mb_strtolower(
            (string) preg_replace('/[_\-.]+/', ' ', pathinfo($nome, PATHINFO_FILENAME))
        );

        foreach (self::INDIZI as $codice => $parole) {
            foreach ($parole as $parola) {
                /*
                 * Confronto su parola intera.
                 *
                 * «ordine» dentro «straordinario» non è una conferma
                 * d'ordine, e un riconoscimento falso in un import massivo
                 * passa inosservato.
                 */
                $pattern = '/(?<![\p{L}\p{N}])'.preg_quote($parola, '/').'(?![\p{L}\p{N}])/u';

                if (preg_match($pattern, $normalizzato) === 1) {
                    return $codice;
                }
            }
        }

        return 'altro';
    }

    private function risolviAttore(): ?User
    {
        $id = $this->option('actor');

        if ($id === null) {
            return null;
        }

        return User::query()->find((int) $id);
    }
}
