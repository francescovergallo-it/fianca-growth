<?php

namespace App\Services\Grants\Fit;

use App\Enums\AidScheme;
use App\Enums\CompanySizeClass;
use App\Models\Client;
use App\Models\GrantAidIntensity;
use App\Models\GrantExpenseCategory;
use App\Models\GrantProgram;
use Illuminate\Support\Collection;

/**
 * Due o più bandi affiancati per la stessa azienda.
 *
 * Sulla cumulabilità riporta quello che dicono i bandi, con la fonte: se due
 * aiuti si possano sommare non lo decide questa pagina.
 */
class GrantComparison
{
    public function __construct(
        private readonly EligibilityCheck $eligibility,
        private readonly CompanyTraits $traits,
    ) {}

    /**
     * @param  Collection<int, GrantProgram>  $programs
     * @return array{columns: array<int, array<string, mixed>>, cumulation: array{state: string, text: string}}
     */
    public function build(Collection $programs, ?Client $client): array
    {
        $size = $client === null ? null : $this->traits->size($client);
        $undocumented = $programs->filter(fn (GrantProgram $p): bool => ! $this->isDocumented($p));

        return [
            'columns' => $programs->map(fn (GrantProgram $program): array => $this->column($program, $client, $size))->values()->all(),
            'cumulation' => [
                'state' => $undocumented->isEmpty() ? 'documented' : 'to_verify',
                'text' => implode(' ', array_filter([
                    $undocumented->isEmpty()
                        ? 'Ogni bando dice qualcosa sulla cumulabilità: leggi i testi e le fonti qui sopra.'
                        : 'Da verificare: manca una fonte per '.$undocumented->map(fn (GrantProgram $p): string => "«{$p->name}»")->join(', ', ' e ').'.',
                    $programs->where('aid_scheme', AidScheme::DeMinimis)->count() > 1
                        ? 'Più bandi sono in regime de minimis: usano lo stesso plafond dell\'azienda.'
                        : null,
                ])),
            ],
        ];
    }

    private function isDocumented(GrantProgram $program): bool
    {
        return filled($program->cumulation_notes) && filled($program->cumulation_source);
    }

    /** @return array<string, mixed> */
    private function column(GrantProgram $program, ?Client $client, ?CompanySizeClass $size): array
    {
        $fit = $client === null ? null : $this->eligibility->check($client, GrantRequirements::fromProgram($program));

        return [
            'id' => $program->id,
            'name' => $program->name,
            'funding_entity' => $program->funding_entity,
            'validated' => $program->validation_state?->isValidated() ?? false,
            ...$program->windowPayload(),
            'fit' => $fit === null ? null : [
                'outcome' => $fit['outcome']->value,
                'label' => $fit['outcome']->label(),
                'required' => $fit['required'],
                'other_requirements' => GrantRequirements::hasOther($program),
            ],
            'chapters' => $program->expenseCategories->where('is_active', true)->map(fn (GrantExpenseCategory $row): array => [
                'name' => $row->name,
                'max_share_percent' => $row->max_share_percent,
                'max_amount' => $row->max_amount,
            ])->values()->all(),
            'excluded_expenses' => $program->excluded_expenses,
            // Le percentuali di altre dimensioni confonderebbero; se la dimensione manca si vedono tutte.
            'intensities' => $program->aidIntensities
                ->filter(fn (GrantAidIntensity $row): bool => $size === null || $row->company_size === null || $row->company_size === $size)
                ->map(fn (GrantAidIntensity $row): string => $row->describe())
                ->values()->all(),
            'total_budget' => $program->total_budget,
            'min_aid_amount' => $program->min_aid_amount,
            'max_aid_amount' => $program->max_aid_amount,
            'min_investment_amount' => $program->min_investment_amount,
            'max_investment_amount' => $program->max_investment_amount,
            'amount_notes' => $program->amount_notes,
            'aid_scheme_label' => $program->aid_scheme->label(),
            'cumulation' => [
                'documented' => $this->isDocumented($program),
                'text' => $program->cumulation_notes,
                'source' => $program->cumulation_source,
            ],
        ];
    }
}
