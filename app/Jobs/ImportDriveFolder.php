<?php

namespace App\Jobs;

use App\Models\GrantApplication;
use App\Models\User;
use App\Services\Documents\Import\DocumentFolderImporter;
use App\Services\Documents\Import\DriveFolderSource;
use App\Services\Drive\GoogleDriveBrowser;
use App\Services\Drive\GoogleDriveVisuraFetcher;
use App\Services\Tenancy\TenantRuntime;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Importa in una pratica i documenti di una cartella del Drive condiviso.
 *
 * In coda perché una cartella con decine di file richiede minuti: una
 * richiesta web scadrebbe a metà, con metà dei documenti importati e nessun
 * resoconto. L'import si registra all'inizio, quindi anche un job che si
 * interrompe lascia una riga da confermare o annullare — non documenti
 * orfani.
 */
class ImportDriveFolder implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(
        public readonly int $grantApplicationId,
        public readonly string $folderId,
        public readonly int $userId,
    ) {}

    /**
     * Due import della stessa cartella nella stessa pratica non girano
     * insieme: un doppio clic importerebbe ogni documento due volte.
     *
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('drive-import:'.$this->grantApplicationId.':'.$this->folderId))
                ->dontRelease()
                ->expireAfter(1800),
        ];
    }

    public function handle(DocumentFolderImporter $importer, TenantRuntime $tenants): void
    {
        /** @var GrantApplication|null $pratica */
        $pratica = GrantApplication::withoutTenancy()->find($this->grantApplicationId);
        $utente = User::query()->find($this->userId);

        if ($pratica === null || $utente === null) {
            return;
        }

        $tenants->forTenant((string) ($pratica->tenant_id ?? 'default'), function () use ($pratica, $utente, $importer): void {
            $pratica->load('client');

            try {
                $importer->run($pratica, new DriveFolderSource(
                    $this->folderId,
                    app(GoogleDriveBrowser::class),
                    app(GoogleDriveVisuraFetcher::class),
                    $utente,
                    DocumentFolderImporter::ESTENSIONI,
                ), $utente);
            } catch (Throwable $e) {
                Log::warning('Import dal Drive non riuscito.', [
                    'grant_application_id' => $pratica->id,
                    'folder_id' => $this->folderId,
                    'message' => $e->getMessage(),
                ]);

                throw $e;
            }
        });
    }
}
