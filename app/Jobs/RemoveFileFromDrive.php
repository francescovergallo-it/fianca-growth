<?php

namespace App\Jobs;

use App\Models\DriveCopy;
use App\Services\Drive\DriveCopyRemover;
use App\Services\Tenancy\TenantRuntime;
use App\Support\SecretSanitizer;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

/**
 * Toglie dal Drive la copia di un file eliminato in Growth.
 *
 * Se la copia è ancora in corso aspetta che finisca, poi la toglie: i rinvii
 * non contano come errori. Dopo tre errori il motivo resta visibile agli
 * operatori, e il giro notturno riprova.
 */
class RemoveFileFromDrive implements ShouldQueue
{
    use Queueable;

    public int $tries = 15;

    public int $maxExceptions = 3;

    // Sotto i 90 secondi di `retry_after` della coda.
    public int $timeout = 80;

    public function __construct(public readonly int $driveCopyId) {}

    /** @return array<int, int> */
    public function backoff(): array
    {
        return [60, 600];
    }

    /** @return array<int, object> */
    public function middleware(): array
    {
        // Lo stesso blocco della copia, che è registrato con il nome del lavoro.
        return [
            (new WithoutOverlapping(DriveCopy::jobLockKey($this->driveCopyId)))
                ->shared()->releaseAfter(60)->expireAfter(600),
        ];
    }

    public function handle(DriveCopyRemover $remover, TenantRuntime $tenants): void
    {
        $copy = DriveCopy::query()->withoutGlobalScopes()->find($this->driveCopyId);

        if ($copy === null) {
            return;
        }

        $tenants->forTenant($copy->tenant_id, function () use ($copy, $remover): void {
            try {
                $remover->remove($copy);
            } catch (LockTimeoutException) {
                // Un altro documento con lo stesso contenuto sta salendo adesso.
                $this->release(60);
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
            ->where('status', DriveCopy::REMOVING)
            ->update([
                'status' => DriveCopy::NOT_REMOVED,
                'error' => SecretSanitizer::sanitize((string) ($exception?->getMessage() ?: 'La rimozione si è interrotta.')),
            ]);
    }
}
