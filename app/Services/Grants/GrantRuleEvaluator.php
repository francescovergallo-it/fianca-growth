<?php

namespace App\Services\Grants;

use App\Enums\GrantRuleType;
use App\Models\GrantExpenseCategory;
use App\Models\GrantProgram;
use App\Models\GrantRule;
use Illuminate\Support\Collection;

/**
 * Verifica le regole parametriche di un bando su un insieme di importi.
 *
 * Questa classe non conosce NESSUNA percentuale. Riceve una regola — che è una
 * riga di `grant_rules` — e gli importi per capitolo, e dice se la regola è
 * rispettata. La percentuale del 10% di MiniPIA sta nel campo `params` di
 * quella riga, non qui.
 *
 * Il risultato non è un booleano: è un messaggio che l'operatore può leggere e
 * una quantità mancante in euro. «Innovazione è sotto soglia» non dice cosa
 * fare; «mancano circa 4.200 € in Innovazione/Marketing» sì.
 */
class GrantRuleEvaluator
{
    /**
     * Valuta tutte le regole sugli importi del bando.
     *
     * @param  array<int, float>  $amountsByCategory  importi per id di capitolo
     * @return array<int, array<string, mixed>>
     */
    public function evaluate(GrantProgram $program, array $amountsByCategory, ?float $totalOverride = null): array
    {
        $categories = $program->expenseCategories->keyBy('id');
        $total = $totalOverride ?? array_sum($amountsByCategory);

        $results = [];

        foreach ($program->rules as $rule) {
            if (! $rule->is_active) {
                continue;
            }

            // Le regole su scadenze e validità dei documenti non si valutano
            // sugli importi: vivono nel motore di avvisi.
            if (! in_array($rule->type, GrantRuleType::amountRules(), true)) {
                continue;
            }

            $result = $this->evaluateRule($rule, $categories, $amountsByCategory, $total);

            if ($result !== null) {
                $results[] = $result;
            }
        }

        return $results;
    }

    /**
     * @param  Collection<int, GrantExpenseCategory>  $categories
     * @param  array<int, float>  $amountsByCategory
     * @return array<string, mixed>|null
     */
    private function evaluateRule(
        GrantRule $rule,
        $categories,
        array $amountsByCategory,
        float $total
    ): ?array {
        // Una regola senza il suo parametro non verifica nulla. Si segnala
        // invece di ignorarla: tacere la farebbe sembrare rispettata, che è
        // il caso peggiore.
        if ($rule->isIncomplete()) {
            return $this->result($rule, false, 'La regola non è configurata completamente e non è stata verificata.', null, null, true);
        }

        return match ($rule->type) {
            GrantRuleType::MinShare => $this->evaluateMinShare($rule, $categories, $amountsByCategory, $total),
            GrantRuleType::MaxShare => $this->evaluateMaxShare($rule, $categories, $amountsByCategory, $total),
            GrantRuleType::MaxAmount => $this->evaluateMaxAmount($rule, $categories, $amountsByCategory, $total),
            GrantRuleType::MinTotal => $this->evaluateMinTotal($rule, $total),
            GrantRuleType::MaxTotal => $this->evaluateMaxTotal($rule, $total),
            default => null,
        };
    }

    /**
     * @param  Collection<int, GrantExpenseCategory>  $categories
     * @param  array<int, float>  $amountsByCategory
     * @return array<string, mixed>
     */
    private function evaluateMinShare(
        GrantRule $rule,
        $categories,
        array $amountsByCategory,
        float $total
    ): array {
        $percent = (float) $rule->param('percent');
        $scopedIds = $this->scopedCategoryIds($rule, $categories);
        $amount = $this->sumFor($scopedIds, $amountsByCategory);

        // Con totale zero la quota non è calcolabile. La regola NON si
        // dichiara rispettata: un piano vuoto non soddisfa una quota minima,
        // semplicemente non è ancora misurabile.
        if ($total <= 0) {
            return $this->result(
                $rule,
                false,
                'Quota non calcolabile: il totale è zero.',
                null,
                null,
                true
            );
        }

        $share = ($amount / $total) * 100;
        $satisfied = $share >= $percent - 0.0001;

        // Quanto manca, in euro, sul totale PROIETTATO. È il numero che
        // l'operatore usa per decidere cosa fare, e si calcola tenendo conto
        // che aggiungere spesa alza anche il totale:
        //   (amount + x) / (total + x) = p  ->  x = (p*total - amount)/(1 - p)
        $missing = null;

        if (! $satisfied) {
            $p = $percent / 100;
            $missing = $p < 1.0
                ? max(0.0, ($p * $total - $amount) / (1 - $p))
                : null;
        }

        return $this->result($rule, $satisfied, null, $share, $missing);
    }

    /**
     * @param  Collection<int, GrantExpenseCategory>  $categories
     * @param  array<int, float>  $amountsByCategory
     * @return array<string, mixed>
     */
    private function evaluateMaxShare(
        GrantRule $rule,
        $categories,
        array $amountsByCategory,
        float $total
    ): array {
        $percent = (float) $rule->param('percent');
        $scopedIds = $this->scopedCategoryIds($rule, $categories);
        $amount = $this->sumFor($scopedIds, $amountsByCategory);

        if ($total <= 0) {
            // Nessuna spesa non può sforare un massimo.
            return $this->result($rule, true, null, 0.0, null);
        }

        $share = ($amount / $total) * 100;
        $satisfied = $share <= $percent + 0.0001;

        // Quanto si è in eccesso: l'importo che non sarà ammissibile su
        // questo capitolo, a totale invariato.
        $excess = $satisfied ? null : max(0.0, $amount - ($percent / 100) * $total);

        return $this->result($rule, $satisfied, null, $share, null, false, $excess);
    }

    /**
     * @param  Collection<int, GrantExpenseCategory>  $categories
     * @param  array<int, float>  $amountsByCategory
     * @return array<string, mixed>
     */
    private function evaluateMaxAmount(
        GrantRule $rule,
        $categories,
        array $amountsByCategory,
        float $total
    ): array {
        $max = (float) $rule->param('amount');
        $scopedIds = $this->scopedCategoryIds($rule, $categories);

        // Nessun ambito indicato: il massimale vale sull'intero bando.
        $amount = $scopedIds === [] ? $total : $this->sumFor($scopedIds, $amountsByCategory);

        $satisfied = $amount <= $max + 0.0001;

        return $this->result(
            $rule,
            $satisfied,
            null,
            null,
            null,
            false,
            $satisfied ? null : $amount - $max
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function evaluateMinTotal(GrantRule $rule, float $total): array
    {
        $min = (float) $rule->param('amount');
        $satisfied = $total >= $min - 0.0001;

        return $this->result(
            $rule,
            $satisfied,
            null,
            null,
            $satisfied ? null : $min - $total
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function evaluateMaxTotal(GrantRule $rule, float $total): array
    {
        $max = (float) $rule->param('amount');
        $satisfied = $total <= $max + 0.0001;

        return $this->result(
            $rule,
            $satisfied,
            null,
            null,
            null,
            false,
            $satisfied ? null : $total - $max
        );
    }

    /**
     * Id dei capitoli su cui la regola si applica.
     *
     * Due modi di indicarli, entrambi dati: l'elenco dei codici, oppure il
     * gruppo di soglia. Il secondo è ciò che rende «innovazione + marketing ≥
     * 10%» configurabile senza nominare i capitoli nella regola.
     *
     * @param  Collection<int, GrantExpenseCategory>  $categories
     * @return array<int, int>
     */
    private function scopedCategoryIds(GrantRule $rule, $categories): array
    {
        $group = $rule->scopedThresholdGroup();

        if ($group !== null) {
            return $categories
                ->filter(fn (GrantExpenseCategory $category): bool => $category->threshold_group === $group)
                ->keys()
                ->map(fn ($id): int => (int) $id)
                ->values()
                ->all();
        }

        $codes = $rule->scopedCategoryCodes();

        if ($codes === []) {
            return [];
        }

        return $categories
            ->filter(fn (GrantExpenseCategory $category): bool => in_array($category->code, $codes, true))
            ->keys()
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * @param  array<int, int>  $categoryIds
     * @param  array<int, float>  $amountsByCategory
     */
    private function sumFor(array $categoryIds, array $amountsByCategory): float
    {
        $sum = 0.0;

        foreach ($categoryIds as $id) {
            $sum += $amountsByCategory[$id] ?? 0.0;
        }

        return $sum;
    }

    /**
     * Compone il risultato, con il messaggio pronto da leggere.
     *
     * @return array<string, mixed>
     */
    private function result(
        GrantRule $rule,
        bool $satisfied,
        ?string $override = null,
        ?float $share = null,
        ?float $missing = null,
        bool $notEvaluated = false,
        ?float $excess = null,
    ): array {
        return [
            'rule_id' => $rule->id,
            'type' => $rule->type->value,
            'type_label' => $rule->type->label(),
            'severity' => $rule->severity->value,
            'severity_label' => $rule->severity->label(),
            'severity_classes' => $rule->severity->badgeClasses(),
            'blocks_progress' => $rule->severity->blocksProgress(),
            'satisfied' => $satisfied,
            'not_evaluated' => $notEvaluated,

            // Il messaggio del bando, più il dettaglio quantitativo: senza il
            // numero, l'operatore sa che c'è un problema ma non cosa fare.
            'message' => $override ?? $rule->message,
            'detail' => $this->detail($satisfied, $share, $missing, $excess),

            'current_share' => $share,
            'missing_amount' => $missing,
            'excess_amount' => $excess,

            // Quanto si è lontani dalla regola: punti percentuali per le
            // quote, euro per gli importi. Null se non è misurabile.
            'gap' => match (true) {
                $satisfied, $notEvaluated => null,
                $share !== null => abs($share - (float) $rule->param('percent')),
                default => $missing ?? $excess,
            },

            // Il dato normativo è validato?
            'validation_state' => $rule->validation_state->value,
            'validation_notice' => $rule->validation_state->notice(),
        ];
    }

    private function detail(bool $satisfied, ?float $share, ?float $missing, ?float $excess): ?string
    {
        if ($satisfied) {
            return $share !== null
                ? sprintf('Attualmente al %s%%.', $this->formatNumber($share, 1))
                : null;
        }

        $parts = [];

        if ($share !== null) {
            $parts[] = sprintf('attualmente al %s%%', $this->formatNumber($share, 1));
        }

        if ($missing !== null && $missing > 0) {
            $parts[] = sprintf('mancano circa %s euro', $this->formatNumber($missing, 0));
        }

        if ($excess !== null && $excess > 0) {
            $parts[] = sprintf('in eccesso di circa %s euro', $this->formatNumber($excess, 0));
        }

        return $parts === [] ? null : ucfirst(implode(', ', $parts)).'.';
    }

    private function formatNumber(float $value, int $decimals): string
    {
        return number_format($value, $decimals, ',', '.');
    }
}
