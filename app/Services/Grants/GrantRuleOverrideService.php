<?php

namespace App\Services\Grants;

use App\Enums\AuditAction;
use App\Models\GrantApplication;
use App\Models\GrantRule;
use App\Models\GrantRuleOverride;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Superare un «Blocco» del bando su una singola pratica, con un motivo.
 *
 * La regola del bando non cambia: vale ancora per tutte le altre pratiche.
 */
class GrantRuleOverrideService
{
    public function __construct(
        private readonly CompassService $compass,
        private readonly AuditLogger $audit,
    ) {}

    public function override(GrantApplication $application, GrantRule $rule, string $reason, User $actor): GrantRuleOverride
    {
        $block = collect($this->compass->violatedBlocks($application))->firstWhere('rule_id', $rule->id);

        if ($block === null) {
            throw new RuntimeException('Questa regola non sta bloccando la pratica.');
        }

        if ($block['override'] !== null) {
            throw new RuntimeException('Questo blocco è già stato superato.');
        }

        return DB::transaction(function () use ($application, $rule, $reason, $actor, $block): GrantRuleOverride {
            $override = GrantRuleOverride::query()->create([
                'tenant_id' => $application->tenant_id,
                'grant_application_id' => $application->id,
                'grant_rule_id' => $rule->id,
                'rule_fingerprint' => $rule->fingerprint(),
                'accepted_gap' => $block['gap'],
                'violation' => $block['text'],
                'reason' => $reason,
                'user_id' => $actor->id,
            ]);

            $this->log($application, $override, $actor, false);

            return $override;
        });
    }

    public function revoke(GrantApplication $application, GrantRuleOverride $override, User $actor): void
    {
        if ($override->revoked_at !== null) {
            return;
        }

        DB::transaction(function () use ($application, $override, $actor): void {
            // Anche quelli precedenti sulla stessa regola: uno decaduto perché lo
            // sforamento era cresciuto tornerebbe valido se poi cala.
            $application->ruleOverrides()
                ->whereNull('revoked_at')
                ->where(fn ($query) => $query
                    ->whereKey($override->id)
                    ->when($override->grant_rule_id, fn ($q, $ruleId) => $q->orWhere('grant_rule_id', $ruleId)))
                ->update(['revoked_at' => Carbon::now(), 'revoked_by' => $actor->id]);

            $this->log($application, $override, $actor, true);
        });
    }

    private function log(GrantApplication $application, GrantRuleOverride $override, User $actor, bool $revoked): void
    {
        $this->audit->log(
            action: $revoked ? AuditAction::GrantRuleOverrideRevoked : AuditAction::GrantRuleOverridden,
            subject: $application,
            meta: ['rule_id' => $override->grant_rule_id, 'violation' => $override->violation, 'reason' => $override->reason],
            actor: $actor,
            clientId: $application->client_id,
        );
    }
}
