<?php

namespace App\Jobs;

use App\Jobs\Concerns\UsesHubAiDelegation;
use App\Models\GrantSpaceQuestion;
use App\Services\Grants\Space\GrantSpaceService;
use App\Services\Tenancy\TenantRuntime;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Risponde a una domanda sui documenti di un bando, a nome di chi l'ha fatta.
 *
 * Un tentativo solo: ripetere da soli una richiesta pagata non è una scelta
 * del programma.
 */
class AnswerGrantQuestion implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;
    use UsesHubAiDelegation;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public readonly int $questionId) {}

    public function handle(GrantSpaceService $space, TenantRuntime $tenants): void
    {
        $question = $this->question();

        if ($question !== null) {
            $tenants->forTenant($question->tenant_id, fn () => $space->run($question));
        }
    }

    public function failed(?Throwable $exception): void
    {
        $question = $this->question();

        if ($question?->status === GrantSpaceQuestion::QUEUED) {
            app(GrantSpaceService::class)->fail($question, 'La risposta si è interrotta prima di finire. Puoi richiederla.');
        }
    }

    private function question(): ?GrantSpaceQuestion
    {
        return GrantSpaceQuestion::query()->withoutGlobalScopes()->find($this->questionId);
    }
}
