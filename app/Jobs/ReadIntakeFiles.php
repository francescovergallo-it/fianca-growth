<?php

namespace App\Jobs;

use App\Jobs\Concerns\UsesHubAiDelegation;
use App\Models\DocumentIntake;
use App\Models\User;
use App\Services\Documents\Intake\IntakeAiReader;
use App\Services\Tenancy\TenantRuntime;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Legge con l'AI i file incerti di un lotto, a nome di chi l'ha chiesto.
 *
 * Un tentativo solo: ripetere da soli una lettura pagata non è una scelta del programma.
 */
class ReadIntakeFiles implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;
    use UsesHubAiDelegation;

    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(public readonly int $intakeId, public readonly int $userId) {}

    public function handle(IntakeAiReader $reader, TenantRuntime $tenants): void
    {
        $this->inStudio($tenants, function (DocumentIntake $intake) use ($reader): void {
            $user = User::query()->find($this->userId);

            $user === null || ! $user->canWrite()
                ? $reader->stop($intake, 'La persona che ha chiesto la lettura non è più attiva.')
                : $reader->run($intake, $user);
        });
    }

    public function failed(?Throwable $exception): void
    {
        $this->inStudio(app(TenantRuntime::class), fn (DocumentIntake $intake) => app(IntakeAiReader::class)
            ->stop($intake, 'La lettura AI si è interrotta. I file già letti restano: premi di nuovo per gli altri.'));
    }

    private function inStudio(TenantRuntime $tenants, callable $work): void
    {
        $intake = DocumentIntake::query()->withoutGlobalScopes()->find($this->intakeId);

        if ($intake !== null) {
            $tenants->forTenant($intake->tenant_id, fn () => $work($intake));
        }
    }
}
