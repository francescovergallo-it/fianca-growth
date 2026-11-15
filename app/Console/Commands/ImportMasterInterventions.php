<?php

namespace App\Console\Commands;

use App\Models\Project;
use App\Services\Intervention\MasterInterventionsImporter;
use Illuminate\Console\Command;

class ImportMasterInterventions extends Command
{
    protected $signature = 'interventions:import-master {project=1 : ID progetto}';

    protected $description = 'Importa le 49 priorità MASTER nella tabella interventions';

    public function handle(MasterInterventionsImporter $importer): int
    {
        $project = Project::query()->findOrFail((int) $this->argument('project'));
        $result = $importer->import($project);

        $this->info("Progetto: {$project->name}");
        $this->info("Totale nel file: {$result['total']}");
        $this->info("Importate: {$result['inserted']}");
        $this->info("Saltate: {$result['skipped']}");

        return self::SUCCESS;
    }
}
