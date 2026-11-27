<?php

namespace App\Console\Commands;

use App\Models\GrantApplication;
use App\Models\User;
use App\Services\Documents\Import\DocumentFolderImporter;
use App\Services\Documents\Import\DriveFolderSource;
use App\Services\Documents\Import\ImportSource;
use App\Services\Documents\Import\LocalFolderSource;
use App\Services\Drive\GoogleDriveBrowser;
use App\Services\Drive\GoogleDriveVisuraFetcher;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Importa i documenti di una pratica da una cartella locale o del Drive.
 *
 * Le pratiche MiniPIA già gestite hanno i documenti su un NAS o su un Drive
 * condiviso: caricarli uno per uno dall'interfaccia, per decine di pratiche,
 * significherebbe non caricarli.
 *
 * Il NAS **non si collega** alla piattaforma: il personale copia i file in una
 * cartella locale, e da lì si importa. Il Drive condiviso invece si legge
 * direttamente, con i servizi Drive che la piattaforma già usa.
 *
 * Le regole (riconoscimento dal nome, nessun abbinamento, registro,
 * annullamento) stanno in DocumentFolderImporter, uguali per le due sorgenti.
 */
class ImportFolder extends Command
{
    protected $signature = 'fianca:import-folder
        {application : id della pratica}
        {path? : cartella locale da cui importare}
        {--drive= : id di una cartella del Drive condiviso, al posto del percorso}
        {--dry-run : elenca che cosa farebbe, senza importare}
        {--actor= : id dell utente da registrare come autore}';

    protected $description = 'Importa i documenti di una pratica da una cartella locale o del Drive condiviso.';

    public function handle(DocumentFolderImporter $importer): int
    {
        /** @var GrantApplication|null $pratica */
        $pratica = GrantApplication::withoutTenancy()
            ->with('client')
            ->find((int) $this->argument('application'));

        if ($pratica === null) {
            $this->error('Pratica non trovata.');

            return self::FAILURE;
        }

        if ($pratica->client === null) {
            $this->error('La pratica non è collegata a nessuna azienda.');

            return self::FAILURE;
        }

        $prova = (bool) $this->option('dry-run');
        $attore = $this->option('actor') === null ? null : User::query()->find((int) $this->option('actor'));

        if ($attore === null && ! $prova) {
            $this->error(
                'Serve un utente da registrare come autore: --actor=<id>. '
                .'Un documento importato senza autore non si può ricondurre a nessuno.'
            );

            return self::FAILURE;
        }

        $sorgente = $this->sorgente($attore);

        if ($sorgente === null) {
            return self::FAILURE;
        }

        $this->line(sprintf(
            '%sImport nella pratica %s (%s) da %s',
            $prova ? 'PROVA A VUOTO — ' : '',
            $pratica->code ?? ('#'.$pratica->id),
            $pratica->client->company_name,
            $sorgente->label()
        ));
        $this->newLine();

        try {
            $esito = $importer->run($pratica, $sorgente, $attore, $prova);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($esito['rows'] === [] && $esito['problems'] === []) {
            $this->warn('Nessun file importabile nella cartella.');
            $this->line('Estensioni accettate: '.implode(', ', DocumentFolderImporter::ESTENSIONI));

            return self::SUCCESS;
        }

        if ($prova) {
            foreach ($esito['rows'] as $riga) {
                $this->line(sprintf('    %s → %s', $riga['name'], $riga['type']));
            }
        }

        $this->newLine();
        $this->line(sprintf(
            '%s: %d file, %d saltati.',
            $prova ? 'Sarebbero importati' : 'Importati',
            $esito['imported'],
            $esito['skipped']
        ));

        $this->newLine();
        $this->line('Per tipo riconosciuto dal nome:');

        foreach ($esito['per_type'] as $codice => $quanti) {
            $this->line(sprintf('    %-32s %d', $codice, $quanti));
        }

        if (($esito['per_type']['altro'] ?? 0) > 0) {
            $this->newLine();
            $this->warn(sprintf(
                '%d file non riconosciuti dal nome: sono entrati come «Altro documento» e '
                .'vanno classificati a mano. Non si indovina il tipo dal contenuto: un '
                .'documento con il tipo sbagliato è peggio di uno senza tipo, perché il '
                .'secondo si vede.',
                $esito['per_type']['altro']
            ));
        }

        // I problemi si stampano tutti: troncarli nasconde quello che serve.
        if ($esito['problems'] !== []) {
            $this->newLine();
            $this->warn(sprintf('%d file con problemi:', count($esito['problems'])));

            foreach ($esito['problems'] as $problema) {
                $this->line('    '.$problema);
            }
        }

        if ($esito['batch'] !== null) {
            $id = $esito['batch']->id;

            $this->newLine();
            $this->line(sprintf('Import n. %d registrato, DA CONFERMARE.', $id));
            $this->line(sprintf('    conferma: php artisan fianca:import-batch %d confirm --actor=<id>', $id));
            $this->line(sprintf('    annulla:  php artisan fianca:import-batch %d cancel --actor=<id>', $id));
        }

        $this->newLine();
        $this->line('Nessun documento è stato abbinato a un acquisto: l\'abbinamento passa');
        $this->line('dalla coda «da abbinare», dove lo conferma una persona.');

        return self::SUCCESS;
    }

    private function sorgente(?User $attore): ?ImportSource
    {
        $drive = $this->option('drive');
        $percorso = $this->argument('path');

        if (filled($drive) && filled($percorso)) {
            $this->error('O una cartella locale o una cartella del Drive, non entrambe.');

            return null;
        }

        if (filled($drive)) {
            return new DriveFolderSource(
                (string) $drive,
                app(GoogleDriveBrowser::class),
                app(GoogleDriveVisuraFetcher::class),
                $attore,
                DocumentFolderImporter::ESTENSIONI,
            );
        }

        if (blank($percorso)) {
            $this->error('Indica la cartella locale, oppure --drive=<id> per una cartella del Drive.');

            return null;
        }

        $locale = new LocalFolderSource((string) $percorso);

        if (! $locale->exists()) {
            $this->error("La cartella «{$percorso}» non esiste.");

            return null;
        }

        return $locale;
    }
}
