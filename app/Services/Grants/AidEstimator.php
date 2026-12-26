<?php

namespace App\Services\Grants;

use App\Enums\CompanySizeClass;
use App\Enums\ValidationState;
use App\Models\GrantAidIntensity;
use App\Models\GrantApplication;
use App\Models\GrantExpenseCategory;
use App\Models\GrantProgram;
use Illuminate\Support\Collection;

/**
 * Quanto contributo spetterebbe: sempre e solo una stima.
 *
 * La percentuale deve essere certa per quell'azienda e per quei capitoli:
 * validata, una sola, senza dati mancanti. Altrimenti si dice perché e non si
 * calcola niente: un numero sbagliato qui diventa una promessa al cliente.
 */
class AidEstimator
{
    /**
     * @param  array<int, float>  $amounts  spesa ammissibile per id di capitolo
     * @param  string|null  $whenEmpty  il motivo da dare se non c'è nessuna spesa, dove «0 €» trarrebbe in inganno
     * @return array{amount: float|null, reason: string|null, capped: bool, basis: float}
     */
    public function estimate(GrantApplication $application, array $amounts, ?string $whenEmpty = null): array
    {
        $program = $application->program()->with(['expenseCategories', 'aidIntensities'])->first();
        $amounts = array_filter($amounts, fn (float $amount): bool => $amount > 0.005);
        $total = array_sum($amounts);

        if ($program === null || $program->aidIntensities->isEmpty()) {
            return $this->unknown('Sul bando non è indicata la percentuale di contributo.');
        }

        if ($amounts === [] && $whenEmpty !== null) {
            return $this->unknown($whenEmpty);
        }

        $size = $this->companySize($application);
        $byIntensity = [];
        $basis = 0.0;

        foreach ($amounts as $categoryId => $amount) {
            $category = $program->expenseCategories->firstWhere('id', $categoryId);

            // Senza capitolo non si sa se è ammissibile, né quanto è coperta.
            if ($category === null) {
                continue;
            }

            $intensity = $this->intensityFor($program, $category, $size);

            if (is_string($intensity)) {
                return $this->unknown($intensity);
            }

            $eligible = min($amount, $category->limitsFor($total)['max'] ?? $amount);
            $basis += $eligible;
            $byIntensity[$intensity->id] = ($byIntensity[$intensity->id] ?? 0.0) + $eligible * (float) $intensity->percentage / 100;
        }

        $aid = 0.0;
        $capped = false;

        foreach ($byIntensity as $id => $value) {
            $max = $program->aidIntensities->firstWhere('id', $id)?->max_amount;
            $capped = $capped || ($max !== null && $value > $max);
            $aid += min($value, $max ?? $value);
        }

        // Sul bando sta il massimo più alto: per questa azienda può essere più basso.
        if (preg_match('/^Contributo massimo: /mu', (string) $program->amount_notes) === 1) {
            return $this->unknown('Il contributo massimo cambia con il tipo d\'impresa: controllalo sul bando.');
        }

        if ($program->max_aid_amount !== null && $aid > $program->max_aid_amount) {
            $aid = $program->max_aid_amount;
            $capped = true;
        }

        return ['amount' => round($aid, 2), 'reason' => null, 'capped' => $capped, 'basis' => round($basis, 2)];
    }

    /**
     * La riga più specifica, o il motivo per cui non si può scegliere.
     */
    private function intensityFor(GrantProgram $program, GrantExpenseCategory $category, ?CompanySizeClass $size): GrantAidIntensity|string
    {
        $rows = $program->aidIntensities->filter(fn (GrantAidIntensity $row): bool => $row->grant_expense_category_id === null
            || (int) $row->grant_expense_category_id === (int) $category->id);

        if ($size === null && $rows->contains(fn (GrantAidIntensity $row): bool => $row->company_size !== null)) {
            return 'La percentuale dipende dalla dimensione dell\'azienda, che non è ancora indicata.';
        }

        $rows = $rows->filter(fn (GrantAidIntensity $row): bool => $row->company_size === null || $row->company_size === $size);

        if ($rows->isEmpty()) {
            return "Sul bando manca la percentuale per il capitolo «{$category->name}» e per questa azienda.";
        }

        /** @var Collection<int, GrantAidIntensity> $best */
        $best = $rows->filter(fn (GrantAidIntensity $row): bool => $row->specificity() === $rows->max(fn (GrantAidIntensity $r): int => $r->specificity()));
        $row = $best->first();

        return match (true) {
            $row === null, $row->percentage === null => "Sul bando manca la percentuale per il capitolo «{$category->name}».",
            $best->pluck('percentage')->unique()->count() > 1 => "Per il capitolo «{$category->name}» il bando riporta più percentuali diverse.",
            $row->validation_state !== ValidationState::Validata => 'La percentuale di contributo del bando non è ancora stata validata.',
            default => $row,
        };
    }

    /** Quella calcolata dai bilanci vince: la dichiarata ammette anche «startup». */
    private function companySize(GrantApplication $application): ?CompanySizeClass
    {
        // Riletto: le pagine caricano il cliente con il solo nome.
        $client = $application->client()->first(['id', 'company_size', 'company_size_computed']);

        return CompanySizeClass::tryFrom((string) $client?->company_size_computed)
            ?? CompanySizeClass::tryFrom((string) $client?->company_size);
    }

    /**
     * @return array{amount: null, reason: string, capped: bool, basis: float}
     */
    private function unknown(string $reason): array
    {
        return ['amount' => null, 'reason' => $reason, 'capped' => false, 'basis' => 0.0];
    }
}
