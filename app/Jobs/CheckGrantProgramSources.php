<?php

namespace App\Jobs;

use App\Models\GrantProgram;
use App\Services\Grants\Sources\GrantSourceService;
use App\Services\Tenancy\TenantRuntime;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * «Controlla ora»: rilegge le fonti di un bando. Nessuna AI, solo le pagine.
 */
class CheckGrantProgramSources implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public int $uniqueFor = 600;

    public function __construct(public readonly int $programId) {}

    public function uniqueId(): string
    {
        return (string) $this->programId;
    }

    public function handle(GrantSourceService $sources, TenantRuntime $tenants): void
    {
        $program = GrantProgram::query()->withoutGlobalScopes()->find($this->programId);

        if ($program !== null) {
            $tenants->forTenant($program->tenant_id, fn () => $sources->checkProgram($program));
        }
    }
}
