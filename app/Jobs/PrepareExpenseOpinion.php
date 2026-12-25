<?php

namespace App\Jobs;

use App\Models\ExpenseOpinion;
use App\Services\Grants\Opinions\ExpenseOpinionService;
use App\Services\Tenancy\TenantRuntime;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Prepara la bozza dalle regole e dai PDF del bando, senza AI: aprire i PDF
 * richiede qualche secondo, e il cliente non deve aspettarlo.
 */
class PrepareExpenseOpinion implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public readonly int $opinionId) {}

    public function handle(ExpenseOpinionService $opinions, TenantRuntime $tenants): void
    {
        $opinion = ExpenseOpinion::query()->withoutGlobalScopes()->find($this->opinionId);

        // Se intanto qualcuno ha già una bozza, la sua resta.
        if ($opinion !== null && $opinion->draft === null) {
            $tenants->forTenant($opinion->tenant_id, fn () => $opinions->prepare($opinion));
        }
    }
}
