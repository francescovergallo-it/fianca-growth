<?php

namespace App\Services\Grants\Fit;

use App\Enums\GrantApplicationStatus;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\GrantProgramField;

/**
 * Quanti progetti può finanziare un bando: dotazione diviso contributo.
 *
 * Il contributo, non l'investimento. E la stima centrale si fa sul contributo
 * medio: la media fra minimo e massimo dei progetti li sovrastimerebbe.
 */
class FundableProjects
{
    private const NEEDED = [
        'total_budget' => 'la dotazione',
        'min_aid_amount' => 'il contributo minimo per progetto',
        'max_aid_amount' => 'il contributo massimo per progetto',
    ];

    private const IN_PROGRESS = [
        GrantApplicationStatus::Richiesta, GrantApplicationStatus::ValutazionePreliminare, GrantApplicationStatus::InPreparazione,
    ];

    /** Archiviate e rinunciate non dicono niente sulla concorrenza. */
    private const DROPPED = [GrantApplicationStatus::Archiviata, GrantApplicationStatus::Rinunciata];

    /**
     * @return array<string, mixed>
     */
    public function for(GrantProgram $program): array
    {
        $missing = $this->missing($program);
        $chosen = $program->expected_aid_amount;

        return [
            'budget' => $program->total_budget,
            'missing' => $missing,
            'result' => $missing === [] ? $this->result($program) : null,
            'expected_is_manual' => $chosen !== null,
            'expected_input' => $chosen,
            'real' => $this->realAverage($program),
            'practices' => $this->practices($program),
        ];
    }

    /** @return array{min: int, max: int, central: int, average: float}|null */
    private function result(GrantProgram $program): ?array
    {
        [$budget, $min, $max] = [(float) $program->total_budget, (float) $program->min_aid_amount, (float) $program->max_aid_amount];
        $average = $program->expected_aid_amount ?? ($min + $max) / 2;

        // Un progetto finanziato a metà non conta: si arrotonda per difetto.
        return $average <= 0.0 ? null : [
            'min' => (int) floor($budget / $max),
            'max' => (int) floor($budget / $min),
            'central' => (int) floor($budget / $average),
            'average' => round($average, 2),
        ];
    }

    /**
     * Che cosa manca, o che cosa nessuno ha ancora confermato.
     *
     * @return array<int, string>
     */
    private function missing(GrantProgram $program): array
    {
        $proposed = $program->readFields()
            ->whereIn('field', array_keys(self::NEEDED))
            ->where('status', GrantProgramField::PROPOSED)
            ->pluck('field')
            ->all();

        $missing = [];

        foreach (self::NEEDED as $key => $label) {
            if ((float) $program->getAttribute($key) <= 0.0) {
                $missing[] = in_array($key, $proposed, true) ? "{$label} (letto dal PDF, da confermare)" : $label;
            }
        }

        return $missing;
    }

    /**
     * La media vera, sulle pratiche dello studio per questo bando e per la
     * sua edizione precedente. Si propone, non si applica da sola.
     *
     * @return array{average: float, count: int}|null
     */
    private function realAverage(GrantProgram $program): ?array
    {
        $amounts = GrantApplication::query()
            ->whereIn('grant_program_id', array_filter([$program->id, $program->previous_edition_id]))
            ->whereNotIn('status', array_column(self::DROPPED, 'value'))
            ->get(['id', 'granted_aid_amount', 'requested_aid_amount'])
            ->map(fn (GrantApplication $row): float => (float) ($row->granted_aid_amount ?? $row->requested_aid_amount))
            ->filter(fn (float $amount): bool => $amount > 0.0);

        return $amounts->isEmpty() ? null : ['average' => round((float) $amounts->avg(), 2), 'count' => $amounts->count()];
    }

    /** @return array{in_progress: int, submitted: int} */
    private function practices(GrantProgram $program): array
    {
        $statuses = GrantApplication::query()->where('grant_program_id', $program->id)->get(['id', 'status'])->pluck('status');
        $inProgress = $statuses->filter(fn (GrantApplicationStatus $status): bool => in_array($status, self::IN_PROGRESS, true))->count();
        $dropped = $statuses->filter(fn (GrantApplicationStatus $status): bool => in_array($status, self::DROPPED, true))->count();

        return ['in_progress' => $inProgress, 'submitted' => $statuses->count() - $inProgress - $dropped];
    }
}
