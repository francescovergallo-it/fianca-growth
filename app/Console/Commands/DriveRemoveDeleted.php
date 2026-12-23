<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RunsPerTenant;
use App\Models\DriveCopy;
use App\Services\Drive\DriveCopyRemover;
use App\Services\Drive\DriveFolderProvisioner;
use Illuminate\Console\Command;

/**
 * Rete di sicurezza: riprova le rimozioni non riuscite e trova le copie di file
 * eliminati per una strada che non passa dai modelli.
 */
class DriveRemoveDeleted extends Command
{
    use RunsPerTenant;

    protected $signature = 'fianca:drive-remove-deleted
        {--apply : Mette davvero in coda le rimozioni; senza, conta soltanto}';

    protected $description = 'Toglie dal Drive le copie dei file eliminati in Growth';

    public function handle(DriveCopyRemover $remover, DriveFolderProvisioner $folders): int
    {
        $apply = (bool) $this->option('apply');

        return $this->eachTenant(function (string $tenant) use ($remover, $folders, $apply): int {
            $count = 0;
            $ready = $folders->readinessProblem();

            $copies = DriveCopy::query()
                ->where('tenant_id', $tenant)
                ->whereNotIn('status', [DriveCopy::FROM_DRIVE, DriveCopy::REMOVED]);

            foreach ($copies->lazyById(100) as $copy) {
                if (! $copy->isOrphan() || $copy->isRemovalUnderWay()) {
                    continue;
                }

                $count++;
                $apply && $ready === null && $remover->withdraw($copy);
            }

            $this->line('Copie di file eliminati ancora da togliere: '.$count);

            if ($count > 0 && $ready !== null) {
                $this->warn('Saltate: '.$ready);
            } elseif ($count > 0 && ! $apply) {
                $this->line('Prova a vuoto: niente è stato tolto. Per togliere davvero aggiungi --apply.');
            }

            return self::SUCCESS;
        });
    }
}
