<?php

namespace App\Services\Grants\Sources;

use App\Enums\GrantDeadlineType;
use App\Enums\GrantProgramStatus;
use App\Models\GrantProgram;
use App\Models\GrantProgramSource;
use Illuminate\Support\Collection;

/**
 * Confronta quello che dicono le fonti con quello che c'è sul bando, e le
 * fonti fra loro. Non scrive sul bando: propone.
 */
class GrantSourceReview
{
    /**
     * @return Collection<int, GrantProgramSource>
     */
    public function sources(GrantProgram $program): Collection
    {
        return GrantProgramSource::query()->withoutGlobalScopes()
            ->where('grant_program_id', $program->id)
            ->orderBy('id')
            ->get(GrantProgramSource::LIGHT);
    }

    /**
     * Che cosa cambierebbe seguendo questa fonte. Null se non dice niente di diverso.
     *
     * @return array{reopening: bool, differences: array<int, array{key: string, label: string, here: string, there: string}>, attributes: array<string, mixed>}|null
     */
    public function proposal(GrantProgram $program, GrantProgramSource $source): ?array
    {
        if (! $source->is_active || $source->isDismissed()) {
            return null;
        }

        $here = $program->effectiveStatus();
        $there = $source->read_status;
        $date = $source->read_deadline?->toDateString();
        $newDate = $date !== null && $date !== $program->window_closes_at?->toDateString();
        $stopped = in_array($here, [GrantProgramStatus::Closed, GrantProgramStatus::Suspended], true);

        $reopening = $stopped
            && ! in_array($there, [GrantProgramStatus::Closed, GrantProgramStatus::Suspended], true)
            && (($newDate && $date >= GrantProgram::nowInItaly()->toDateString())
                || ($there === GrantProgramStatus::Open && $source->reopened_hint));

        // Su un bando chiuso interessa solo se riapre: le pagine vecchie restano online.
        if ($here === GrantProgramStatus::Closed && ! $reopening) {
            return null;
        }

        $status = $there ?? ($reopening ? GrantProgramStatus::Open : null);
        $differences = [];
        $attributes = [];

        if ($status !== null && $status !== $here && ! $this->opensLater($program, $here, $status)) {
            $differences[] = ['key' => 'status', 'label' => 'Stato', 'here' => $here->label(), 'there' => $status->label()];
            $attributes['status'] = $status->value;
        }

        $type = $source->read_exhaustion ? GrantDeadlineType::UntilExhausted : GrantDeadlineType::Fixed;

        if ($newDate) {
            $differences[] = ['key' => 'deadline', 'label' => 'Scadenza', 'here' => $program->deadlineText(), 'there' => (string) $source->read_deadline?->format('d/m/Y')];
            $attributes += ['window_closes_at' => $date, 'window_closes_time' => null, 'deadline_type' => $type->value];
        } elseif ($date === null && $source->read_exhaustion && ($program->deadlineMissing() || $reopening)
            && ($program->deadlineType() !== GrantDeadlineType::UntilExhausted || $program->window_closes_at !== null)) {
            $differences[] = ['key' => 'deadline', 'label' => 'Scadenza', 'here' => $program->deadlineText(), 'there' => 'Fino a esaurimento delle risorse'];
            $attributes += ['window_closes_at' => null, 'window_closes_time' => null, 'deadline_type' => $type->value];
        } elseif ($reopening && $program->hasPassedDeadline()) {
            // Riapre senza dire fino a quando: la data vecchia non vale più.
            $differences[] = ['key' => 'deadline', 'label' => 'Scadenza', 'here' => $program->deadlineText(), 'there' => 'Non indicata'];
            $attributes += ['window_closes_at' => null, 'window_closes_time' => null, 'deadline_type' => GrantDeadlineType::Unknown->value];
        }

        return $differences === [] ? null : ['reopening' => $reopening, 'differences' => $differences, 'attributes' => $attributes];
    }

    /**
     * Le fonti si contraddicono? In parole, o null.
     *
     * Una lettura che qualcuno ha già scartato non conta più.
     *
     * @param  Collection<int, GrantProgramSource>  $sources
     */
    public function conflict(Collection $sources): ?string
    {
        $sources = $sources->filter(fn (GrantProgramSource $s): bool => $s->is_active && ! $s->isDismissed());

        // «Domande dal…» si legge come aperto anche prima dell'apertura.
        $statuses = $sources->filter(fn (GrantProgramSource $s): bool => $s->read_status !== null);
        $groups = $statuses->map(fn (GrantProgramSource $s): string => $s->read_status === GrantProgramStatus::Upcoming
            ? GrantProgramStatus::Open->value : (string) $s->read_status?->value)->unique();

        if ($groups->count() > 1) {
            return $this->sentence($statuses, fn (GrantProgramSource $s): string => (string) $s->read_status?->label());
        }

        $dates = $sources->filter(fn (GrantProgramSource $s): bool => $s->read_deadline !== null);

        return $dates->map(fn (GrantProgramSource $s): ?string => $s->read_deadline?->toDateString())->unique()->count() > 1
            ? $this->sentence($dates, fn (GrantProgramSource $s): string => 'scadenza '.$s->read_deadline?->format('d/m/Y'))
            : null;
    }

    /**
     * Quello che c'è da dire su un bando, da tutte le sue fonti.
     *
     * @return array{conflict: string|null, reopenings: array<int, string>, differences: array<int, string>, changed: array<int, string>, fingerprint: string}
     */
    public function summary(GrantProgram $program): array
    {
        $sources = $this->sources($program);
        $closed = $program->effectiveStatus() === GrantProgramStatus::Closed;
        $reopenings = $differences = $changed = $marks = [];

        foreach ($sources as $source) {
            $proposal = $this->proposal($program, $source);

            if ($proposal !== null) {
                $text = $source->name.' indica '.implode(', ', array_map(
                    fn (array $d): string => sprintf('%s «%s» (qui «%s»)', mb_strtolower($d['label']), $d['there'], $d['here']),
                    $proposal['differences']
                ));
                $proposal['reopening'] ? $reopenings[] = $text : $differences[] = $text;
                $marks[] = $source->readingToken();
            }

            if ($source->is_active && $source->text_changes !== null) {
                $changed[] = $source->name;
                $marks[] = hash('sha256', (string) json_encode($source->text_changes));
            }
        }

        $conflict = $closed ? null : $this->conflict($sources);

        if ($conflict !== null) {
            $marks[] = $conflict;
        }

        sort($marks);

        return [
            'conflict' => $conflict,
            'reopenings' => $reopenings,
            'differences' => $differences,
            'changed' => $changed,
            'fingerprint' => hash('sha256', implode('|', $marks)),
        ];
    }

    private function opensLater(GrantProgram $program, GrantProgramStatus $here, GrantProgramStatus $there): bool
    {
        return $here === GrantProgramStatus::Upcoming
            && $there === GrantProgramStatus::Open
            && $program->window_opens_at !== null;
    }

    /**
     * @param  Collection<int, GrantProgramSource>  $sources
     * @param  callable(GrantProgramSource): string  $value
     */
    private function sentence(Collection $sources, callable $value): string
    {
        return $sources->map(fn (GrantProgramSource $s): string => $s->name.': '.$value($s))->implode('; ');
    }
}
