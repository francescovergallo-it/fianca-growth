<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RunsPerTenant;
use App\Services\Grants\Sources\GrantSourceService;
use App\Services\Settings\SettingsManager;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Il ricontrollo delle fonti dei bandi a catalogo. Legge pagine pubbliche,
 * senza AI, e avvisa: stato e date li cambia una persona.
 */
#[Signature('fianca:controlla-fonti-bandi')]
#[Description('Rilegge le fonti ufficiali dei bandi a catalogo e segnala sospensioni, riaperture e novità')]
class CheckGrantSources extends Command
{
    use RunsPerTenant;

    public function handle(GrantSourceService $sources, SettingsManager $settings): int
    {
        return $this->eachTenant(function () use ($sources, $settings): int {
            $total = ['checked' => 0, 'failed' => 0];

            $due = $sources->due(
                (int) $settings->get('studio.source_check_days', config('finanza.source_checks.days')),
                (int) $settings->get('studio.source_check_closed_days', config('finanza.source_checks.closed_days')),
                (int) config('finanza.source_checks.closed_within_days'),
            );

            foreach ($due as $program) {
                try {
                    foreach ($sources->checkProgram($program) as $key => $count) {
                        $total[$key] += $count;
                    }
                } catch (Throwable $exception) {
                    // Un bando che dà errore non ferma gli altri.
                    Log::warning('[Fonti bandi] Controllo non riuscito.', ['program_id' => $program->id, 'error' => $exception->getMessage()]);
                    $total['failed']++;
                }
            }

            $this->info(sprintf('Bandi: %d. Fonti lette: %d, non riuscite: %d.', count($due), $total['checked'], $total['failed']));

            return self::SUCCESS;
        });
    }
}
