<?php

namespace App\Console\Commands;

use App\Models\ImportBatch;
use App\Models\User;
use App\Services\Documents\ImportBatchService;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Conferma, annulla o mostra un import di documenti.
 *
 * L'annullamento è tutto o niente: se un documento dell'import è già usato
 * (allegato a un acquisto, collegato a un requisito, citato da un pagamento),
 * non si annulla niente e il comando dice quale e dove. Un annullamento
 * parziale lascerebbe un archivio che sembra pulito e non lo è.
 */
class ManageImportBatch extends Command
{
    protected $signature = 'fianca:import-batch
        {batch : id dell import}
        {action=show : show, confirm oppure cancel}
        {--actor= : id dell utente da registrare}
        {--note= : motivo dell annullamento}';

    protected $description = 'Conferma, annulla o mostra un import di documenti.';

    public function handle(ImportBatchService $imports): int
    {
        /** @var ImportBatch|null $import */
        $import = ImportBatch::withoutTenancy()
            ->with('application')
            ->find((int) $this->argument('batch'));

        if ($import === null) {
            $this->error('Import non trovato.');

            return self::FAILURE;
        }

        $azione = (string) $this->argument('action');

        if ($azione === 'show') {
            return $this->mostra($import, $imports);
        }

        if (! in_array($azione, ['confirm', 'cancel'], true)) {
            $this->error('Azione non riconosciuta: usa show, confirm oppure cancel.');

            return self::FAILURE;
        }

        $attore = $this->option('actor') === null
            ? null
            : User::query()->find((int) $this->option('actor'));

        if ($attore === null) {
            // Conferma e annullamento portano un nome: «chi l'ha annullato» è
            // la prima domanda quando un documento manca.
            $this->error('Serve un utente da registrare: --actor=<id>.');

            return self::FAILURE;
        }

        try {
            if ($azione === 'confirm') {
                $imports->confirm($import, $attore);
                $this->info(sprintf('Import n. %d confermato.', $import->id));

                return self::SUCCESS;
            }

            $eliminati = $imports->cancel($import, $attore, $this->option('note'));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf('Import n. %d annullato: %d documenti eliminati.', $import->id, $eliminati));
        $this->line('L\'eliminazione è reversibile: i documenti restano recuperabili dal cestino.');

        return self::SUCCESS;
    }

    private function mostra(ImportBatch $import, ImportBatchService $imports): int
    {
        $this->line(sprintf(
            'Import n. %d · pratica %s · %s',
            $import->id,
            $import->application->code ?? ('#'.$import->grant_application_id),
            $import->statusLabel()
        ));
        $this->line(sprintf('Da: %s (%s)', $import->source_label, $import->source));
        $this->line(sprintf(
            'File importati: %d, saltati: %d. Eseguito il %s.',
            $import->files_imported,
            $import->files_skipped,
            $import->created_at?->format('d/m/Y H:i') ?? '—'
        ));

        $inUso = $imports->documentsInUse($import);

        if ($inUso === []) {
            $this->line('Nessun documento dell\'import è ancora usato.');
        } else {
            $this->warn(sprintf('%d documenti sono già usati:', count($inUso)));

            foreach ($inUso as $uso) {
                $this->line(sprintf('    %s → %s', $uso['title'], implode(', ', $uso['used_by'])));
            }
        }

        return self::SUCCESS;
    }
}
