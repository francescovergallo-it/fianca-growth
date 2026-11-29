<?php

namespace App\Console\Commands;

use App\Services\Radar\RadarCollector;
use App\Services\Radar\RadarEnricher;
use App\Services\Radar\RadarRunner;
use App\Services\Radar\RadarScoring;
use App\Services\Radar\RadarSourceException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Il giro giornaliero del radar bandi.
 *
 * Raccoglie dalle fonti di config/radar.php, scarta quello che non è un
 * avviso, dà il punteggio e mette in coda le voci rilevanti; poi chiede la
 * scheda al modello per le migliori, entro il limite giornaliero.
 *
 * Una volta al giorno basta: i portali della PA non pubblicano più spesso.
 *
 * Per provare una fonte prima di attivarla, senza salvare niente:
 *   php artisan fianca:radar-collect --source=gal_magna_grecia --dry-run
 */
#[Signature('fianca:radar-collect
    {--source= : Solo questa fonte (anche se spenta)}
    {--dry-run : Mostra cosa terrebbe, senza salvare}
    {--without-ai : Salta le schede del modello}')]
#[Description('Radar bandi: raccoglie gli avvisi dalle fonti pubbliche e li mette in coda')]
class RadarCollect extends Command
{
    public function handle(RadarCollector $collector, RadarEnricher $enricher, RadarRunner $runner): int
    {
        if (! config('radar.enabled') && $this->option('source') === null) {
            $this->warn('Radar spento (FIANCA_RADAR_ENABLED=false).');

            return self::SUCCESS;
        }

        $dryRun = (bool) $this->option('dry-run');

        $full = ! $dryRun && $this->option('source') === null;

        try {
            if ($full) {
                // Il giro completo passa dal blocco: se il tasto «Fai il giro
                // adesso» ne ha gia' avviato uno, questo non parte.
                $outcome = $runner->run(withAi: ! $this->option('without-ai'));

                if (! $outcome['started']) {
                    $this->warn('Un giro del radar è già in corso: questo non parte.');

                    return self::SUCCESS;
                }

                $result = $outcome['collect'];
            } else {
                $result = $collector->collect($this->option('source'), $dryRun);
            }
        } catch (RadarSourceException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        foreach ($result['detail'] as $key => $line) {
            str_starts_with($line, 'KO')
                ? $this->warn(sprintf('  %-28s %s', $key, $line))
                : $this->line(sprintf('  %-28s %s', $key, $line));
        }

        $c = $result['counts'];

        if ($dryRun) {
            $this->newLine();
            $this->info(sprintf('Prova: %d voci terrebbe, %d scartate. Nulla salvato.', count($result['kept']), $c['discarded']));

            foreach ($result['kept'] as $row) {
                $this->line(sprintf(
                    '  %4.1f  %-10s %s',
                    $row['score'],
                    $row['deadline_on'] ?? '—',
                    mb_substr($row['title'], 0, 90)
                ));
                $this->line('        '.implode(', ', array_map(
                    fn (string $t): string => RadarScoring::THEME_LABELS[$t] ?? $t,
                    $row['themes']
                )));
            }

            return self::SUCCESS;
        }

        $this->info(sprintf(
            'Fonti: %d ok, %d in errore. Voci: %d nuove, %d aggiornate, %d scartate, %d scadute.',
            $c['sources_ok'], $c['sources_failed'], $c['new'], $c['updated'], $c['discarded'], $c['expired']
        ));

        $sheets = $full ? ($outcome['sheets'] ?? null) : (! $this->option('without-ai') ? $enricher->enrichPending() : null);

        if ($sheets !== null) {
            $this->info(sprintf(
                'Schede: %d fatte, %d non erano bandi, %d non riuscite.',
                $sheets['done'], $sheets['not_a_call'], $sheets['failed']
            ));
        }

        return self::SUCCESS;
    }
}
