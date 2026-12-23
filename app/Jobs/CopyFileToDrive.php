<?php

namespace App\Jobs;

use App\Models\DriveCopy;
use App\Services\Drive\DriveCopyService;
use App\Services\Tenancy\TenantRuntime;
use App\Support\SecretSanitizer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

/**
 * Copia un file di Growth nella sua cartella del Drive.
 *
 * Tre tentativi: Google a volte non risponde e un minuto dopo sì. Finiti i
 * tentativi il motivo resta scritto accanto al documento, con «Riprova».
 */
class CopyFileToDrive implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 300;

    public function __construct(public readonly int $driveCopyId) {}

    /** @return array<int, int> */
    public function backoff(): array
    {
        return [60, 600];
    }

    /** @return array<int, object> */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping(DriveCopy::jobLockKey($this->driveCopyId)))->shared()->dontRelease()->expireAfter(600),
        ];
    }

    public function handle(DriveCopyService $copies, TenantRuntime $tenants): void
    {
        $copy = DriveCopy::query()->withoutGlobalScopes()->find($this->driveCopyId);

        if ($copy === null) {
            return;
        }

        // Dentro lo studio del file: il Drive condiviso è quello suo, non
        // quello rimasto in memoria dal lavoro precedente.
        $tenants->forTenant($copy->tenant_id, function () use ($copy, $copies): void {
            try {
                $copies->copy($copy);
            } catch (Throwable $exception) {
                $copy->update(['error' => SecretSanitizer::sanitize($exception->getMessage())]);

                throw $exception;
            }
        });
    }

    public function failed(?Throwable $exception): void
    {
        DriveCopy::withoutTenancy()
            ->whereKey($this->driveCopyId)
            ->where('status', DriveCopy::PENDING)
            ->update([
                'status' => DriveCopy::FAILED,
                'error' => SecretSanitizer::sanitize((string) ($exception?->getMessage() ?: 'La copia si è interrotta.')),
            ]);
    }
}
