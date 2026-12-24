<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RunsPerTenant;
use App\Models\ClientDocument;
use App\Models\Expense;
use App\Models\GrantProgramDocument;
use App\Services\Drive\DriveCopyService;
use App\Services\Drive\DriveFolderProvisioner;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Copia sul Drive i documenti che erano già in archivio.
 *
 * Quelli nuovi partono da soli. Per i vecchi lo decide una persona, e senza
 * `--apply` si legge soltanto quanti sarebbero.
 */
#[Signature('fianca:drive-copy-existing
    {--client= : Solo l\'azienda con questo id}
    {--apply : Mette davvero in coda le copie}')]
#[Description('Copia sul Drive i documenti già in archivio. Senza --apply dice solo quanti sono')]
class DriveCopyExisting extends Command
{
    use RunsPerTenant;

    public function handle(DriveCopyService $copies, DriveFolderProvisioner $folders): int
    {
        $apply = (bool) $this->option('apply');
        $clientId = $this->option('client');

        return $this->eachTenant(function (string $tenant) use ($copies, $folders, $apply, $clientId): int {
            $problem = $folders->readinessProblem();

            if ($problem !== null) {
                $this->warn('Saltato: '.$problem);

                return self::SUCCESS;
            }

            // Spenta la copia dei documenti dei clienti, restano quelli dei bandi.
            $clientProblem = $folders->clientDocumentsProblem();

            if ($clientProblem !== null) {
                $this->warn('Solo documenti dei bandi. '.$clientProblem);
            }

            $documents = ClientDocument::query()
                ->with(['documentType', 'driveCopy'])
                ->where('tenant_id', $tenant)
                ->whereHas('client')
                ->when($clientId, fn ($query) => $query->where('client_id', (int) $clientId));

            $expenses = Expense::query()
                ->with('driveCopy')
                ->where('tenant_id', $tenant)
                ->whereNotNull('path')
                ->whereHas('application', fn ($inner) => $inner->whereHas('client'))
                ->when($clientId, fn ($query) => $query
                    ->whereHas('application', fn ($inner) => $inner->where('client_id', (int) $clientId)));

            // I documenti dei bandi non sono di un'azienda.
            $official = GrantProgramDocument::query()
                ->with('driveCopy')
                ->where('tenant_id', $tenant)
                ->when($clientId, fn ($query) => $query->whereRaw('1 = 0'));

            $count = ['da copiare' => 0, 'già sul Drive o in attesa' => 0, 'esclusi' => 0];

            foreach ($clientProblem === null ? [$documents, $expenses, $official] : [$official] as $query) {
                foreach ($query->lazyById(100) as $source) {
                    $copy = $source->driveCopy;

                    if ($copies->exclusion($source) !== null) {
                        $count['esclusi']++;
                    } elseif ($copy !== null && ! $copy->canRetry()) {
                        $count['già sul Drive o in attesa']++;
                    } else {
                        $count['da copiare']++;
                        $apply && $copies->request($source);
                    }
                }
            }

            $this->table(array_keys($count), [array_values($count)]);
            $this->line($apply
                ? 'Copie messe in coda: lo stato si legge accanto a ogni documento.'
                : 'Prova a vuoto: niente è stato copiato. Per copiare davvero aggiungi --apply.');

            return self::SUCCESS;
        });
    }
}
