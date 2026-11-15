<?php

namespace App\Console\Commands;

use App\Models\Project;
use App\Services\Intervention\MasterInterventionsImporter;
use Illuminate\Console\Command;

class ImportListeningInterventions extends Command
{
    protected $signature = 'interventions:import-listening
                            {project=1 : ID progetto}
                            {--file= : Percorso JSON priorità (default: fabio_de_bartolomeo_intervention_priorities.json)}';

    protected $description = 'Importa priorità di intervento da file JSON ascolto operatore';

    public function handle(MasterInterventionsImporter $importer): int
    {
        $project = Project::query()->findOrFail((int) $this->argument('project'));
        $file = $this->option('file');
        $path = is_string($file) && $file !== ''
            ? $file
            : database_path('data/fabio_de_bartolomeo_intervention_priorities.json');

        $result = $importer->import($project, $path);

        $this->info("Progetto: {$project->name}");
        $this->info("Batch: {$result['batch']}");
        $this->info("Totale nel file: {$result['total']}");
        $this->info("Importate: {$result['inserted']}");
        $this->info("Saltate (già presenti): {$result['skipped']}");

        return self::SUCCESS;
    }
}
