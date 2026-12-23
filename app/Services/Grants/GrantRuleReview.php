<?php

namespace App\Services\Grants;

use App\Enums\GrantRuleType;
use App\Enums\SpendingConstraint;
use App\Models\GrantExpenseCategory;
use App\Models\GrantProgram;
use App\Models\GrantRule;

/**
 * Regole del bando ambigue o in conflitto fra loro.
 *
 * Segnala e basta: non corregge e non converte. Quale delle due sia giusta lo
 * dice l'Avviso, non il codice.
 */
class GrantRuleReview
{
    /**
     * @return array<int, string>
     */
    public function issues(GrantProgram $program): array
    {
        $chapters = $program->expenseCategories->where('is_active', true)->values();
        $rules = $program->rules->where('is_active', true)->values();

        return array_values(array_unique([
            ...$this->chapterIssues($chapters->all()),
            ...$this->groupIssues($chapters->all(), $rules->all()),
            ...$this->ruleIssues($chapters->all(), $rules->all()),
            ...$this->intensityIssues($program),
            ...$this->reportingIssues($program),
        ]));
    }

    /**
     * @param  array<int, GrantExpenseCategory>  $chapters
     * @return array<int, string>
     */
    private function chapterIssues(array $chapters): array
    {
        $issues = [];
        $minimums = 0.0;

        foreach ($chapters as $chapter) {
            $minimums += (float) $chapter->min_share_percent;

            if ($chapter->min_share_percent !== null && $chapter->max_share_percent !== null
                && $chapter->min_share_percent > $chapter->max_share_percent) {
                $issues[] = sprintf('«%s»: la quota minima supera la massima.', $chapter->label());
            }

            if ($chapter->min_amount !== null && $chapter->max_amount !== null
                && $chapter->min_amount > $chapter->max_amount) {
                $issues[] = sprintf('«%s»: l\'importo minimo supera il massimo.', $chapter->label());
            }
        }

        if ($minimums > 100.0001) {
            $issues[] = 'Le quote minime dei capitoli sommate superano il 100% dell\'investimento.';
        }

        return $issues;
    }

    /**
     * @param  array<int, GrantExpenseCategory>  $chapters
     * @param  array<int, GrantRule>  $rules
     * @return array<int, string>
     */
    private function groupIssues(array $chapters, array $rules): array
    {
        $issues = [];
        $groups = collect($chapters)->filter(fn (GrantExpenseCategory $c): bool => filled($c->threshold_group))
            ->groupBy('threshold_group');
        $used = collect($rules)->map(fn (GrantRule $r): ?string => $r->scopedThresholdGroup())->filter();

        foreach ($groups as $name => $members) {
            if (! $used->contains($name)) {
                $issues[] = sprintf('Il gruppo di capitoli «%s» non è usato da nessuna regola: da solo non limita niente.', $name);
            } elseif ($members->count() === 1) {
                $issues[] = sprintf('Il gruppo di capitoli «%s» contiene un solo capitolo.', $name);
            }
        }

        return $issues;
    }

    /**
     * @param  array<int, GrantExpenseCategory>  $chapters
     * @param  array<int, GrantRule>  $rules
     * @return array<int, string>
     */
    private function ruleIssues(array $chapters, array $rules): array
    {
        $issues = [];
        $byCode = collect($chapters)->keyBy('code');
        $groups = collect($chapters)->pluck('threshold_group')->filter();

        foreach ($rules as $rule) {
            $name = $rule->type->label();

            foreach ($rule->scopedCategoryCodes() as $code) {
                if (! $byCode->has($code)) {
                    $issues[] = sprintf('La regola «%s» usa il capitolo «%s», che non è fra quelli attivi.', $name, $code);
                }
            }

            $group = $rule->scopedThresholdGroup();

            if ($group !== null && ! $groups->contains($group)) {
                $issues[] = sprintf('La regola «%s» usa il gruppo «%s», che nessun capitolo ha.', $name, $group);
            }

            if ($group !== null && $rule->scopedCategoryCodes() !== []) {
                $issues[] = sprintf('La regola «%s» indica sia un gruppo sia dei capitoli: vale solo il gruppo «%s».', $name, $group);
            }

            if ($rule->severity->blocksProgress() && ! in_array($rule->type, GrantRuleType::amountRules(), true)) {
                $issues[] = sprintf('La regola «%s» è impostata su «Blocco», ma questo tipo di regola può solo avvisare.', $name);
            }

            foreach ($this->chapterOverlap($rule, $byCode->all()) as $issue) {
                $issues[] = $issue;
            }
        }

        foreach ($rules as $i => $a) {
            foreach (array_slice($rules, $i + 1) as $b) {
                $issue = $this->pairIssue($a, $b);

                if ($issue !== null) {
                    $issues[] = $issue;
                }
            }
        }

        return $issues;
    }

    /**
     * Lo stesso limite scritto due volte: sul capitolo e in una regola.
     *
     * @param  array<string, GrantExpenseCategory>  $byCode
     * @return array<int, string>
     */
    private function chapterOverlap(GrantRule $rule, array $byCode): array
    {
        $codes = $rule->scopedCategoryCodes();
        $chapter = count($codes) === 1 && $rule->scopedThresholdGroup() === null ? ($byCode[$codes[0]] ?? null) : null;

        if ($chapter === null) {
            return [];
        }

        [$own, $value, $unit] = match ($rule->type) {
            GrantRuleType::MinShare => [$chapter->min_share_percent, $rule->param('percent'), '%'],
            GrantRuleType::MaxShare => [$chapter->max_share_percent, $rule->param('percent'), '%'],
            GrantRuleType::MaxAmount => [$chapter->max_amount, $rule->param('amount'), ' €'],
            default => [null, null, ''],
        };

        if ($own === null || $value === null || abs($own - $value) < 0.005) {
            return [];
        }

        return [sprintf(
            '«%s»: il capitolo dice %s%s, la regola «%s» dice %s%s.',
            $chapter->label(), $this->number($own), $unit, $rule->type->label(), $this->number($value), $unit
        )];
    }

    private function pairIssue(GrantRule $a, GrantRule $b): ?string
    {
        $totals = [GrantRuleType::MinTotal, GrantRuleType::MaxTotal];
        $sameScope = $this->scopeKey($a) === $this->scopeKey($b);

        if ($a->type === $b->type) {
            // Più scadenze o più documenti sullo stesso bando sono normali.
            if (! in_array($a->type, GrantRuleType::amountRules(), true)) {
                return null;
            }

            return $sameScope || in_array($a->type, $totals, true)
                ? sprintf('Ci sono due regole «%s» sulla stessa cosa: una delle due è di troppo.', $a->type->label())
                : null;
        }

        foreach ([[$a, $b], [$b, $a]] as [$min, $max]) {
            if ($min->type === GrantRuleType::MinShare && $max->type === GrantRuleType::MaxShare
                && $sameScope && $min->param('percent') > $max->param('percent')) {
                return 'Due regole si contraddicono: la quota minima supera la quota massima sugli stessi capitoli.';
            }

            if ($min->type === GrantRuleType::MinTotal && $max->type === GrantRuleType::MaxTotal
                && $min->param('amount') > $max->param('amount')) {
                return 'Due regole si contraddicono: l\'investimento minimo supera il massimo.';
            }
        }

        return null;
    }

    private function scopeKey(GrantRule $rule): string
    {
        $codes = $rule->scopedCategoryCodes();
        sort($codes);

        return $rule->scopedThresholdGroup() !== null
            ? 'gruppo:'.$rule->scopedThresholdGroup()
            : 'capitoli:'.implode('|', $codes);
    }

    /**
     * @return array<int, string>
     */
    private function intensityIssues(GrantProgram $program): array
    {
        $issues = [];
        $rows = $program->aidIntensities
            ->groupBy(fn ($i): string => ($i->grant_expense_category_id ?? 0).'|'.($i->company_size->value ?? ''));

        foreach ($rows as $same) {
            if ($same->count() > 1) {
                $issues[] = sprintf(
                    'Ci sono %d intensità di aiuto per lo stesso caso (%s, %s).',
                    $same->count(),
                    $same->first()->expenseCategory?->label() ?? 'tutti i capitoli',
                    $same->first()->company_size?->label() ?? 'tutte le dimensioni'
                );
            }
        }

        return $issues;
    }

    /**
     * @return array<int, string>
     */
    private function reportingIssues(GrantProgram $program): array
    {
        $issues = [];

        if ($program->spending_constraint === SpendingConstraint::Altro && blank($program->spending_constraint_note)) {
            $issues[] = 'Variazioni: non è indicato né se sono ammesse né se resta il vincolo al preventivo, e manca la spiegazione. '
                .'Finché resta così, Growth chiede una variazione per ogni cambio.';
        }

        if ($program->sworn_appraisal === GrantProgram::APPRAISAL_NOT_REQUIRED && $program->requires_sworn_appraisal_related === true) {
            $issues[] = 'Perizia giurata: «non richiesta» in generale, ma richiesta per le forniture da imprese collegate. '
                .'Se è così, scegli «Solo in certi casi».';
        }

        return $issues;
    }

    private function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, ',', '.'), '0'), ',');
    }
}
