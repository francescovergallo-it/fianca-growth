<?php

namespace App\Console\Commands;

use App\Models\AiInteraction;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * Retention dei dati AI, come da baseline §3.
 *
 * - interazioni AI oltre `fianca.ai.retention_months` (default 12 mesi);
 * - file intermedi oltre `fianca.ai.intermediate_files_retention_days`
 *   (default 90 giorni).
 *
 * Schedulato ogni notte in routes/console.php.
 */
class PruneAiData extends Command
{
    protected $signature = 'fianca:prune-ai-data
                            {--dry-run : Mostra cosa verrebbe eliminato senza eliminare}';

    protected $description = 'Elimina interazioni AI e file intermedi oltre i limiti di conservazione';

    /**
     * Cartelle dei file intermedi prodotti dalle elaborazioni AI.
     * I documenti dei clienti NON stanno qui e non vengono toccati.
     *
     * @var array<int, string>
     */
    private const INTERMEDIATE_DIRECTORIES = [
        'private/contract-plans',
        'private/org-charts',
        'private/interventions',
    ];

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        if ($dryRun) {
            $this->warn('Modalità prova: nessuna eliminazione.');
        }

        $this->pruneInteractions($dryRun);
        $this->pruneIntermediateFiles($dryRun);

        return self::SUCCESS;
    }

    private function pruneInteractions(bool $dryRun): void
    {
        $months = max(1, (int) config('fianca.ai.retention_months', 12));
        $threshold = Carbon::now()->subMonths($months);

        $query = AiInteraction::withoutTenancy()->where('created_at', '<', $threshold);
        $count = $query->count();

        $this->line(sprintf(
            'Interazioni AI anteriori al %s: %d',
            $threshold->format('d/m/Y'),
            $count
        ));

        if ($count === 0 || $dryRun) {
            return;
        }

        // A blocchi: la tabella può contenere prompt lunghi.
        $deleted = 0;

        do {
            $chunk = AiInteraction::withoutTenancy()
                ->where('created_at', '<', $threshold)
                ->limit(500)
                ->pluck('id');

            if ($chunk->isEmpty()) {
                break;
            }

            $deleted += AiInteraction::withoutTenancy()->whereIn('id', $chunk)->delete();
        } while (true);

        $this->info("Eliminate {$deleted} interazioni AI.");
    }

    private function pruneIntermediateFiles(bool $dryRun): void
    {
        $days = max(1, (int) config('fianca.ai.intermediate_files_retention_days', 90));
        $threshold = Carbon::now()->subDays($days)->getTimestamp();
        $disk = Storage::disk('local');

        $removed = 0;
        $found = 0;

        foreach (self::INTERMEDIATE_DIRECTORIES as $directory) {
            if (! $disk->directoryExists($directory)) {
                continue;
            }

            foreach ($disk->allFiles($directory) as $file) {
                if ($disk->lastModified($file) >= $threshold) {
                    continue;
                }

                $found++;

                if ($dryRun) {
                    $this->line('  da eliminare: '.$file);

                    continue;
                }

                if ($disk->delete($file)) {
                    $removed++;
                }
            }
        }

        $this->line(sprintf(
            'File intermedi oltre %d giorni: %d%s',
            $days,
            $found,
            $dryRun ? '' : " (eliminati {$removed})"
        ));
    }
}
