<?php

namespace App\Console\Commands;

use App\Models\Project;
use App\Services\Intervention\MasterInterventionsImporter;
use App\Services\ProcessMapping\ListeningProcessImporter;
use Illuminate\Console\Command;

class ImportListeningProcesses extends Command
{
    protected $signature = 'processes:import-listening
                            {project=1 : ID progetto}
                            {--file= : Percorso JSON processi (default: database/data/fabio_de_bartolomeo_listening.json)}
                            {--with-interventions : Importa anche le priorità di intervento collegate}';

    protected $description = 'Importa processi e procedure da file JSON di ascolto operatore';

    public function handle(ListeningProcessImporter $processImporter, MasterInterventionsImporter $interventionImporter): int
    {
        $project = Project::query()->findOrFail((int) $this->argument('project'));
        $file = $this->option('file');

        $result = $processImporter->import($project, is_string($file) && $file !== '' ? $file : null);

        $this->info("Progetto: {$project->name}");
        $this->info("Totale nel file: {$result['total']}");
        $this->info("Importati: {$result['inserted']}");
        $this->info("Saltati (già presenti): {$result['skipped']}");
        $this->info('Profilo Fabio aggiornato: '.($result['updated_operator'] ? 'sì' : 'no'));

        if ($result['codes'] !== []) {
            $this->line('Codici inseriti: '.implode(', ', $result['codes']));
        }

        if ($this->option('with-interventions')) {
            $this->newLine();
            $this->info('Import priorità di intervento...');
            $intResult = $interventionImporter->import(
                $project,
                database_path('data/fabio_de_bartolomeo_intervention_priorities.json')
            );
            $this->info("Priorità importate: {$intResult['inserted']} (saltate: {$intResult['skipped']})");
        }

        return self::SUCCESS;
    }
}
