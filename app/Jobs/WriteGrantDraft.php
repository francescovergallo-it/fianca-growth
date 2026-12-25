<?php

namespace App\Jobs;

use App\Jobs\Concerns\UsesHubAiDelegation;
use App\Models\GrantDraft;
use App\Models\User;
use App\Services\Grants\Drafts\GrantDraftService;
use App\Services\Tenancy\TenantRuntime;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Scrive l'indice o le sezioni di una bozza, a nome di chi l'ha chiesto. Un
 * tentativo solo: ogni sezione si paga.
 */
class WriteGrantDraft implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;
    use UsesHubAiDelegation;

    public int $tries = 1;

    public int $timeout = 1800;

    /** @param  list<string>|null  $sections  null per l'indice */
    public function __construct(public readonly int $draftId, public readonly ?array $sections, public readonly int $userId, public readonly int $revision) {}

    public function handle(GrantDraftService $drafts, TenantRuntime $tenants): void
    {
        $draft = $this->draft();

        if ($draft === null) {
            return;
        }

        $tenants->forTenant($draft->tenant_id, function () use ($drafts, $draft): void {
            $actor = User::query()->find($this->userId);
            $actor === null ? $drafts->finish($draft, 'Chi ha chiesto la scrittura non c\'è più.') : $drafts->run($draft, $this->sections, $actor, $this->revision);
        });
    }

    public function failed(?Throwable $exception): void
    {
        $draft = $this->draft();

        if ($draft?->ai_task !== null) {
            app(GrantDraftService::class)->finish($draft, 'La scrittura si è interrotta prima di finire. Quello già scritto resta.');
        }
    }

    private function draft(): ?GrantDraft
    {
        return GrantDraft::query()->withoutGlobalScopes()->find($this->draftId);
    }
}
