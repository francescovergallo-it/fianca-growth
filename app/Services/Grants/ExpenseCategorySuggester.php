<?php

namespace App\Services\Grants;

use App\Models\Expense;
use App\Models\GrantExpenseCategory;
use App\Models\InvestmentPlanItem;
use Illuminate\Support\Collection;

/**
 * Propone il capitolo di spesa per una fattura.
 *
 * **Propone.** La conferma è sempre di una persona: questo service non scrive
 * mai `grant_expense_category_id`, scrive solo `suggested_category_id` con una
 * confidenza. Una classificazione automatica sbagliata non si nota fino alla
 * rendicontazione, e a quel punto è una spesa non ammissibile.
 *
 * Due segnali, in ordine di affidabilità:
 *
 * 1. **Il fornitore previsto in piano.** Se il piano dice che quel fornitore
 *    serve il capitolo «macchinari», una sua fattura è quasi certamente
 *    macchinari. Nessuna AI, nessun dato personale che esce.
 * 2. **Le parole nelle descrizioni delle righe.** Confrontate con il nome del
 *    capitolo e con le descrizioni delle voci di piano. È la descrizione della
 *    riga, non il totale, che distingue marketing da macchinari.
 *
 * L'estrazione AI dai PDF è un passo diverso e sta altrove: qui si lavora su
 * dati già strutturati.
 */
class ExpenseCategorySuggester
{
    /** La scelta di chi ha caricato la fattura: vale più di un calcolo, ma resta una proposta. */
    public const FROM_CLIENT = 'client';

    public function proposeFromClient(Expense $expense, GrantExpenseCategory $category): void
    {
        $expense->update([
            'suggested_category_id' => $category->id,
            'suggestion_confidence' => 1,
            'suggestion_source' => self::FROM_CLIENT,
            'suggestion_reason' => 'Lo ha indicato il cliente caricando la fattura.',
        ]);
    }

    /**
     * Calcola il suggerimento e lo scrive sulla spesa.
     *
     * Non tocca il capitolo confermato: se un operatore ha già classificato,
     * il suggerimento resta un'informazione a margine.
     */
    public function suggestFor(Expense $expense): Expense
    {
        $application = $expense->application;

        if ($application === null
            || ($expense->suggestion_source === self::FROM_CLIENT && $expense->suggested_category_id !== null)) {
            return $expense;
        }

        $suggestion = $this->computeSuggestion($expense);

        if ($suggestion === null) {
            $expense->update([
                'suggested_category_id' => null,
                'suggestion_confidence' => null,
                'suggestion_source' => null,
                'suggestion_reason' => null,
            ]);

            return $expense->refresh();
        }

        $expense->update([
            'suggested_category_id' => $suggestion['category_id'],
            'suggestion_confidence' => $suggestion['confidence'],
            'suggestion_source' => $suggestion['source'],
            'suggestion_reason' => $suggestion['reason'],
        ]);

        return $expense->refresh();
    }

    /**
     * @return array{category_id: int, confidence: float, source: string, reason: string}|null
     */
    public function computeSuggestion(Expense $expense): ?array
    {
        $application = $expense->application;

        if ($application === null) {
            return null;
        }

        $planItems = $this->planItems($expense);

        // Segnale 1: il fornitore previsto in piano. Forte e senza AI.
        if ($expense->supplier_id !== null) {
            $matching = $planItems->where('supplier_id', $expense->supplier_id);

            // Un solo capitolo fra le voci di quel fornitore: il segnale è
            // univoco. Se il fornitore serve due capitoli diversi, non si
            // indovina: meglio nessun suggerimento che uno sbagliato.
            $categoryIds = $matching->pluck('grant_expense_category_id')->unique();

            if ($categoryIds->count() === 1) {
                $expense->loadMissing('supplier');

                return [
                    'category_id' => (int) $categoryIds->first(),
                    'confidence' => (float) config(
                        'finanza.expense_suggestion.planned_supplier_confidence',
                        0.8
                    ),
                    'source' => 'planned_supplier',
                    'reason' => sprintf(
                        'In piano il fornitore %s è previsto su questo capitolo.',
                        $expense->supplier->name ?? 'indicato'
                    ),
                ];
            }
        }

        // Segnale 2: le parole delle righe.
        return $this->suggestFromText($expense);
    }

    /**
     * @return array{category_id: int, confidence: float, source: string, reason: string}|null
     */
    private function suggestFromText(Expense $expense): ?array
    {
        $application = $expense->application;
        $program = $application?->program;

        if ($program === null) {
            return null;
        }

        $text = $this->expenseText($expense);

        if ($text === '') {
            return null;
        }

        $words = $this->significantWords($text);

        if ($words === []) {
            return null;
        }

        $planItems = $this->planItems($expense);
        $best = null;

        foreach ($program->expenseCategories()->where('is_active', true)->get() as $category) {
            $score = $this->scoreCategory($category, $words, $planItems);

            if ($best === null || $score['score'] > $best['score']) {
                $best = ['category' => $category, ...$score];
            }
        }

        if ($best === null || $best['score'] <= 0) {
            return null;
        }

        /** @var GrantExpenseCategory $category */
        $category = $best['category'];

        return [
            'category_id' => (int) $category->id,
            'confidence' => round(min(0.75, $best['score']), 3),
            'source' => 'description_match',
            'reason' => sprintf(
                'Nella descrizione della fattura ricorrono: %s.',
                implode(', ', array_slice($best['matched'], 0, 4))
            ),
        ];
    }

    /**
     * Punteggio di un capitolo rispetto alle parole della fattura.
     *
     * Il tetto a 0,75 nella confidenza è voluto: una corrispondenza testuale
     * non deve mai apparire tanto sicura quanto il fornitore previsto in
     * piano.
     *
     * @param  array<int, string>  $words
     * @param  Collection<int, InvestmentPlanItem>  $planItems
     * @return array{score: float, matched: array<int, string>}
     */
    private function scoreCategory(GrantExpenseCategory $category, array $words, $planItems): array
    {
        $targets = [$category->name];

        if ($category->description !== null) {
            $targets[] = $category->description;
        }

        // Le descrizioni delle voci di piano di quel capitolo sono il segnale
        // migliore: sono le parole che l'operatore stesso ha usato.
        foreach ($planItems->where('grant_expense_category_id', $category->id) as $item) {
            $targets[] = $item->description;
        }

        $targetWords = $this->significantWords(implode(' ', $targets));

        if ($targetWords === []) {
            return ['score' => 0.0, 'matched' => []];
        }

        $matched = array_values(array_intersect($words, $targetWords));

        if ($matched === []) {
            return ['score' => 0.0, 'matched' => []];
        }

        // Frazione delle parole del capitolo coperte dalla fattura, con un
        // minimo di 0,3 per una singola corrispondenza: una parola sola è un
        // indizio, non una prova.
        $score = 0.3 + 0.1 * (count($matched) - 1);

        return ['score' => min(0.75, $score), 'matched' => $matched];
    }

    /**
     * @return Collection<int, InvestmentPlanItem>
     */
    private function planItems(Expense $expense)
    {
        $application = $expense->application;

        $version = $application?->planVersions()
            ->where('is_current', true)
            ->where('is_draft', false)
            ->first();

        if ($version === null) {
            return collect();
        }

        return $version->items()->get();
    }

    private function expenseText(Expense $expense): string
    {
        $expense->loadMissing('lines');

        $parts = $expense->lines
            ->map(fn ($line): string => (string) $line->description)
            ->filter()
            ->all();

        if ($expense->notes !== null) {
            $parts[] = $expense->notes;
        }

        return trim(implode(' ', $parts));
    }

    /**
     * Parole significative di un testo.
     *
     * Si scartano le parole corte e quelle funzionali: senza, «di», «per» e
     * «con» farebbero somigliare qualunque fattura a qualunque capitolo.
     *
     * @return array<int, string>
     */
    private function significantWords(string $text): array
    {
        $normalized = mb_strtolower($text);
        $normalized = (string) preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $normalized);

        $stopWords = [
            'di', 'da', 'del', 'della', 'dello', 'dei', 'degli', 'delle',
            'il', 'lo', 'la', 'le', 'gli', 'un', 'uno', 'una',
            'per', 'con', 'su', 'tra', 'fra', 'and', 'the',
            'servizio', 'servizi', 'fornitura', 'acquisto', 'prestazione',
            'iva', 'totale', 'importo', 'euro', 'numero', 'fattura',
        ];

        $words = preg_split('/\s+/u', $normalized) ?: [];

        $significant = [];

        foreach ($words as $word) {
            if (mb_strlen($word) < 4) {
                continue;
            }

            if (in_array($word, $stopWords, true)) {
                continue;
            }

            $significant[] = $word;
        }

        return array_values(array_unique($significant));
    }
}
