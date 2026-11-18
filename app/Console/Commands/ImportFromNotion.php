<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RunsPerTenant;
use App\Models\NotionImportLog;
use App\Services\Integrations\Notion\NotionImportService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Notion in entrata: note di riunione e anagrafiche.
 *
 * In entrata non ci sono eventi — Notion non ci avvisa quando qualcuno scrive
 * una nota — quindi questo comando è l'unico modo in cui i dati arrivano. Gira
 * di notte dopo il riallineamento in uscita.
 *
 * Le due regole che il comando non viola:
 *
 * - una nota che non si attribuisce a un'azienda **non si importa**, e il
 *   motivo finisce nel registro: scartarla in silenzio significa che chi l'ha
 *   scritta crede che sia arrivata;
 * - l'anagrafica **crea i clienti che non esistono e non modifica mai quelli
 *   esistenti**. Dove i dati divergono, le differenze si segnalano.
 */
#[Signature('fianca:import-notion {--target= : Solo una direzione: meeting_notes, crm}')]
#[Description('Importa da Notion le note di riunione e le anagrafiche, senza mai sovrascrivere quello che esiste')]
class ImportFromNotion extends Command
{
    use RunsPerTenant;

    public function handle(NotionImportService $import): int
    {
        // Una volta per studio: dentro, la configurazione e i dati
        // sono quelli di quello studio. Vedi RunsPerTenant.
        return $this->eachTenant(fn (): int => $this->perStudio($import));
    }

    private function perStudio(NotionImportService $import): int
    {
        if (! $import->isEnabled()) {
            $this->warn('Integrazione Notion non attiva o token non configurato: niente da fare.');

            return self::SUCCESS;
        }

        $target = $this->option('target');

        $disponibili = [
            NotionImportLog::TARGET_MEETING_NOTES,
            NotionImportLog::TARGET_CRM,
        ];

        if ($target !== null && ! in_array($target, $disponibili, true)) {
            $this->error('Direzione non riconosciuta. Valori ammessi: '.implode(', ', $disponibili).'.');

            return self::FAILURE;
        }

        foreach ($disponibili as $direzione) {
            if ($target !== null && $target !== $direzione) {
                continue;
            }

            if ($import->databaseFor($direzione) === null) {
                $this->line("{$direzione}: nessun database configurato, salto.");

                continue;
            }

            $esiti = $direzione === NotionImportLog::TARGET_MEETING_NOTES
                ? $import->importMeetingNotes()
                : $import->importCrm();

            $this->info(sprintf(
                '%s: %d creati, %d aggiornati, %d già allineati%s, %d non importati.',
                $direzione,
                $esiti['created'],
                $esiti['updated'],
                $esiti['unchanged'],
                isset($esiti['differences'])
                    ? sprintf(', %d con differenze da valutare', $esiti['differences'])
                    : '',
                $esiti['skipped']
            ));
        }

        /*
         * Quello che chiede una decisione va DETTO, non lasciato in una
         * pagina che nessuno apre.
         */
        $daGuardare = NotionImportLog::query()
            ->needsAttention()
            ->where('imported_at', '>=', now()->subHour())
            ->count();

        if ($daGuardare > 0) {
            $this->warn(sprintf(
                '%d righe chiedono una decisione: vedi Configurazioni → Integrazioni.',
                $daGuardare
            ));
        }

        $rimosse = $import->pruneLogs();

        if ($rimosse > 0) {
            $this->line("Registro: {$rimosse} righe vecchie rimosse.");
        }

        return self::SUCCESS;
    }
}
