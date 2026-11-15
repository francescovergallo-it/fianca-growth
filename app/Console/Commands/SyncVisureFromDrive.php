<?php

namespace App\Console\Commands;

use App\Jobs\IngestVisuraFromDrive;
use App\Models\Project;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('app:sync-visure-from-drive')]
#[Description('Sincronizza automaticamente le visure da Google Drive')]
class SyncVisureFromDrive extends Command
{
    public function handle(): int
    {
        $projects = Project::query()
            ->whereNotNull('google_drive_folder_id')
            ->whereIn('visura_sync_status', ['idle', 'synced', 'error'])
            ->get(['id', 'name', 'visura_sync_status']);

        if ($projects->isEmpty()) {
            $this->info('Nessun progetto candidabile alla sync visura.');

            return self::SUCCESS;
        }

        foreach ($projects as $project) {
            IngestVisuraFromDrive::dispatch($project->id);
            $project->update(['visura_sync_status' => 'queued']);
        }

        $this->info("Job di ingest visura accodati: {$projects->count()}");

        return self::SUCCESS;
    }
}
