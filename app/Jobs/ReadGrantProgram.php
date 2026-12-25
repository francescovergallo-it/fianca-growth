<?php

namespace App\Jobs;

use App\Jobs\Concerns\UsesHubAiDelegation;
use App\Models\GrantProgram;
use App\Services\Grants\Reading\GrantReadingService;
use App\Services\Tenancy\TenantRuntime;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Scarica e legge i documenti ufficiali di un bando, a nome di chi l'ha chiesto.
 *
 * Un tentativo solo: ripetere da soli una lettura pagata non è una scelta del
 * programma. C'è «Riprova».
 */
class ReadGrantProgram implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;
    use UsesHubAiDelegation;

    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(public readonly int $programId, public readonly bool $download = true, public readonly ?float $limit = null) {}

    public function handle(GrantReadingService $readings, TenantRuntime $tenants): void
    {
        $program = GrantProgram::query()->withoutGlobalScopes()->find($this->programId);

        if ($program !== null) {
            $tenants->forTenant($program->tenant_id, fn () => $readings->run($program, $this->download, $this->limit ?? GrantReadingService::defaultLimit()));
        }
    }

    public function failed(?Throwable $exception): void
    {
        app(GrantReadingService::class)->fail($this->programId, 'La lettura si è interrotta prima di finire. I documenti già scaricati restano in archivio.');
    }
}
