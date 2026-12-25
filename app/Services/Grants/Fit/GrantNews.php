<?php

namespace App\Services\Grants\Fit;

use App\Enums\GrantProgramStatus;
use App\Models\GrantProgram;
use App\Models\GrantProgramChange;
use Illuminate\Support\Carbon;

/**
 * È successo qualcosa che giustifica un secondo avviso sullo stesso bando?
 *
 * Solo una riapertura o una proroga: una correzione qualunque non lo è.
 */
class GrantNews
{
    /** @return array{id: int, text: string}|null */
    public function since(GrantProgram $program, ?Carbon $since): ?array
    {
        if ($since === null || $program->effectiveStatus() === GrantProgramStatus::Closed) {
            return null;
        }

        foreach ($program->windowChanges->where('created_at', '>', $since)->sortByDesc('id') as $change) {
            $text = $this->describe($change);

            if ($text !== null) {
                return ['id' => $change->id, 'text' => $text];
            }
        }

        return null;
    }

    private function describe(GrantProgramChange $change): ?string
    {
        if ($change->field === 'status') {
            return $change->new_value === GrantProgramStatus::Open->label()
                && in_array($change->old_value, [GrantProgramStatus::Closed->label(), GrantProgramStatus::Suspended->label()], true)
                    ? 'Il bando ha riaperto.'
                    : null;
        }

        if ($change->field !== 'deadline') {
            return null;
        }

        [$old, $new] = [$this->date($change->old_value), $this->date($change->new_value)];

        return $old !== null && $new !== null && $new->greaterThan($old)
            ? 'La scadenza è stata spostata al '.$new->format('d/m/Y').'.'
            : null;
    }

    private function date(?string $text): ?Carbon
    {
        return preg_match('/^(\d{2})\/(\d{2})\/(\d{4})/', (string) $text, $m) === 1
            ? Carbon::createStrict((int) $m[3], (int) $m[2], (int) $m[1])
            : null;
    }
}
