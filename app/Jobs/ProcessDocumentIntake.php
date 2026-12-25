<?php

namespace App\Jobs;

use App\Models\DocumentIntake;
use App\Services\Documents\Intake\DocumentIntakeService;
use App\Services\Tenancy\TenantRuntime;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Un pezzo di un lotto di documenti da riconoscere; se resta altro, si riaccoda.
 */
class ProcessDocumentIntake implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(
        public readonly int $intakeId,
        public readonly string $token,
        public readonly bool $list = true,
    ) {}

    public function handle(DocumentIntakeService $intakes, TenantRuntime $tenants): void
    {
        $intake = DocumentIntake::query()->withoutGlobalScopes()->find($this->intakeId);

        if ($intake === null) {
            return;
        }

        if ($tenants->forTenant($intake->tenant_id, fn (): bool => $intakes->work($intake, $this->token, $this->list))) {
            self::dispatch($this->intakeId, $this->token, false);
        }
    }

    public function failed(?Throwable $exception): void
    {
        app(DocumentIntakeService::class)->interrupt($this->intakeId, $this->token);
    }
}
