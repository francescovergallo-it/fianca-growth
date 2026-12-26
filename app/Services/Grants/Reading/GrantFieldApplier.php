<?php

namespace App\Services\Grants\Reading;

use App\Enums\GrantDeadlineType;
use App\Enums\GrantPhase;
use App\Models\DocumentType;
use App\Models\GrantDocumentRequirement;
use App\Models\GrantProgram;
use App\Models\User;
use App\Services\Grants\Documents\DocumentChangeApproval;
use App\Services\Grants\GrantCatalogueService;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Scrive sul bando i valori scelti da una persona, passando dal catalogo.
 *
 * Gli elenchi si aggiungono a quello che c'è: niente di scritto a mano sparisce.
 */
class GrantFieldApplier
{
    /** La regola di rendicontazione di cui il campo porta la fonte. */
    private const REPORTING = [
        'requires_cup_in_invoice' => 'cup',
        'requires_cup_in_payment_reason' => 'cup',
        'partial_payment_reporting' => 'partial_payment',
        'sworn_appraisal' => 'sworn_appraisal',
        'requires_supplier_release' => 'supplier_release',
        'incentive_reference_event' => 'spending_start',
    ];

    public function __construct(
        private readonly GrantCatalogueService $catalogue,
        private readonly GrantFieldCatalog $fields,
    ) {}

    /**
     * @param  array<string, array{value: mixed, source: string|null, passage: string|null, note?: string|null, condition?: string|null}>  $changes
     *
     * @throws ValidationException se i valori si contraddicono
     */
    public function apply(GrantProgram $program, array $changes, User $actor, ?DocumentChangeApproval $approval = null): void
    {
        $simple = [];

        foreach ($changes as $key => $change) {
            if (! $this->fields->isRows($key) || $this->fields->type($key) === 'terms') {
                $simple = $this->simple($program, $simple, $key, $change);
            }
        }

        if ($simple !== []) {
            $this->assertCoherent($program, $simple);
            $program = $this->catalogue->update($program, $simple, $actor);
        }

        // In quest'ordine: un'intensità può citare un capitolo appena aggiunto.
        foreach (['expense_categories', 'aid_intensities', 'document_requirements'] as $key) {
            if (isset($changes[$key])) {
                // Chi conferma un documento smentisce «in questa fase non ne servono».
                $extra = $key === 'document_requirements' && $program->phases_without_documents !== null
                    ? ['phases_without_documents' => array_values(array_diff($program->phases_without_documents, [GrantPhase::Application->value]))]
                    : [];

                $program = $this->catalogue->update($program, $extra + [$key => match ($key) {
                    'expense_categories' => $this->chapters($program, $changes[$key]['value']),
                    'aid_intensities' => $this->intensities($program, $changes[$key]['value']),
                    'document_requirements' => $this->requirements($program, $changes[$key]['value']),
                }], $actor, $approval);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array{value: mixed, source: string|null, passage: string|null, note?: string|null, condition?: string|null}  $change
     * @return array<string, mixed>
     */
    private function simple(GrantProgram $program, array $data, string $key, array $change): array
    {
        ['value' => $value, 'source' => $source, 'passage' => $passage] = $change;

        if ($this->fields->type($key) === 'terms') {
            $data[$key] = array_values(array_unique([...((array) $program->getAttribute($key)), ...$value]));

            return $data;
        }

        $data[$key] = $value;

        if ($this->fields->canVary($key)) {
            // Cambia solo la riga di questo importo: le altre note restano.
            $notes = (string) ($data['amount_notes'] ?? $program->amount_notes);
            $lines = array_filter(preg_split('/\\R/u', $notes) ?: [], fn (string $line): bool => trim($line) !== '' && ! str_starts_with($line, $this->fields->label($key).': '));
            $data['amount_notes'] = implode("\n", [...$lines, ...array_filter([$change['note'] ?? null])]) ?: null;
        }

        if ($source !== null && in_array($key, ['window_opens_at', 'window_closes_at'], true)) {
            $data['window_source'] = $source;
        }

        if ($key === 'cumulation_notes') {
            // Senza la fonte la cumulabilità resta «Da verificare».
            $data['cumulation_source'] = $source === null ? null : mb_substr($source, 0, 500);
        }

        if ($key === 'window_closes_at') {
            $type = $program->deadline_type;
            $data['deadline_type'] = ($type === GrantDeadlineType::UntilExhausted ? $type : GrantDeadlineType::Fixed)->value;
        }

        if ($this->fields->needsPurpose($key, $value) && filled($change['condition'] ?? null)) {
            $data['sworn_appraisal_condition'] = $change['condition'];
        } elseif ($key === 'sworn_appraisal' && $value === GrantProgram::APPRAISAL_CONDITIONAL && blank($program->sworn_appraisal_condition)) {
            $data['sworn_appraisal_condition'] = $passage
                ?? throw ValidationException::withMessages(['field' => 'Per «Solo in certi casi» scrivi anche per che cosa serve la perizia.']);
        }

        if ($source !== null && isset(self::REPORTING[$key])) {
            $sources = $data['reporting_sources'] ?? $program->reporting_sources ?? [];
            $sources[self::REPORTING[$key]]['source'] = $source;
            $data['reporting_sources'] = $sources;
        }

        return $data;
    }

    /** @param  array<string, mixed>  $data */
    private function assertCoherent(GrantProgram $program, array $data): void
    {
        $value = fn (string $key): mixed => array_key_exists($key, $data) ? $data[$key] : $this->fields->current($program, $key);
        [$opens, $closes] = [$value('window_opens_at'), $value('window_closes_at')];
        [$min, $max] = [$value('min_investment_amount'), $value('max_investment_amount')];
        [$minAid, $maxAid] = [$value('min_aid_amount'), $value('max_aid_amount')];

        $problem = match (true) {
            $opens !== null && $closes !== null && $closes < $opens => 'La scadenza viene prima dell\'apertura: controlla le due date.',
            isset($data['window_closes_time']) && $closes === null => 'Conferma prima la data di scadenza, poi l\'ora.',
            $min !== null && $max !== null && $min > $max => 'L\'investimento minimo supera il massimo: controlla i due importi.',
            $minAid !== null && $maxAid !== null && $minAid > $maxAid => 'Il contributo minimo supera il massimo: controlla i due importi.',
            default => null,
        };

        if ($problem !== null) {
            throw ValidationException::withMessages(['field' => $problem]);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function chapters(GrantProgram $program, array $rows): array
    {
        $all = $program->expenseCategories()->get()->map->only([
            'id', 'code', 'name', 'description', 'min_share_percent', 'max_share_percent',
            'min_amount', 'max_amount', 'counts_toward_threshold', 'threshold_group', 'sort_order', 'is_active',
        ])->all();

        foreach ($rows as $row) {
            $index = collect($all)->search(fn (array $known): bool => Str::slug($known['name']) === Str::slug($row['name']));

            if ($index === false) {
                $all[] = $row + ['code' => $this->newCode($row['name'], array_column($all, 'code')), 'sort_order' => count($all)];

                continue;
            }

            // Un limite non trovato non cancella quello già scritto.
            $limits = array_intersect_key($row, array_flip(['min_share_percent', 'max_share_percent', 'min_amount', 'max_amount']));
            $all[$index] = ['is_active' => true, 'description' => $all[$index]['description'] ?? $row['description']]
                + array_filter($limits, fn (mixed $limit): bool => $limit !== null) + $all[$index];
        }

        foreach ($all as $row) {
            $wrong = fn (string $min, string $max): bool => isset($row[$min], $row[$max]) && (float) $row[$min] > (float) $row[$max];

            if ($wrong('min_share_percent', 'max_share_percent') || $wrong('min_amount', 'max_amount')) {
                throw ValidationException::withMessages(['field' => "Nel capitolo «{$row['name']}» il minimo supera il massimo: correggilo dal modulo del bando."]);
            }
        }

        return $all;
    }

    /** @param  array<int, string>  $taken */
    private function newCode(string $name, array $taken): string
    {
        $base = mb_substr(Str::upper(Str::slug($name)), 0, 40);
        $code = $base;

        for ($n = 2; in_array($code, $taken, true); $n++) {
            $code = $base.'-'.$n;
        }

        return $code;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function intensities(GrantProgram $program, array $rows): array
    {
        $all = $program->aidIntensities()->get()->map(fn ($row): array => [
            'company_size' => $row->company_size?->value,
        ] + $row->only(['id', 'grant_expense_category_id', 'percentage', 'max_amount', 'notes']))->all();

        $chapters = $program->expenseCategories()->where('is_active', true)->get();

        foreach ($rows as $row) {
            $chapter = $row['chapter'] === null ? null
                : $chapters->first(fn ($known): bool => Str::slug($known->name) === Str::slug($row['chapter']));

            if ($row['chapter'] !== null && $chapter === null) {
                throw ValidationException::withMessages(['field' => "L'intensità riguarda il capitolo «{$row['chapter']}», che nel bando non c'è: conferma prima i capitoli di spesa."]);
            }

            $new = ['grant_expense_category_id' => $chapter?->id] + array_diff_key($row, ['chapter' => true]);
            $same = collect($all)->contains(fn (array $known): bool => $known['grant_expense_category_id'] === $new['grant_expense_category_id']
                && $known['company_size'] === $new['company_size']
                && (float) $known['percentage'] === (float) $new['percentage']
                && (float) $known['max_amount'] === (float) $new['max_amount']);

            if (! $same) {
                $all[] = $new;
            }
        }

        return $all;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function requirements(GrantProgram $program, array $rows): array
    {
        // Le vecchie righe di «Valutazione» già unite sono spente: rimandarle
        // spegnerebbe anche quella buona, che è la stessa riga di «Domanda».
        // Fra due righe ancora da unire vale quella di «Domanda», che viene dopo.
        $all = $program->documentRequirements()->get()
            ->reject(fn (GrantDocumentRequirement $row): bool => ! $row->is_active && $row->phase === GrantPhase::Evaluation)
            ->sortBy(fn (GrantDocumentRequirement $row): int => $row->phase === GrantPhase::Evaluation ? 0 : 1)
            ->map(fn (GrantDocumentRequirement $row): array => [
                'phase' => $row->phase->current()->value,
            ] + $row->only([
                'document_type_id', 'is_mandatory', 'client_instructions', 'internal_notes', 'needs_review',
                'min_investment_amount', 'max_age_days', 'template_path', 'template_url', 'sort_order', 'is_active',
            ]))
            ->keyBy(fn (array $row): string => $row['phase'].'|'.$row['document_type_id'])
            ->all();

        $types = DocumentType::query()->whereIn('code', array_filter(array_column($rows, 'type')))->pluck('id', 'code');

        foreach ($rows as $row) {
            $typeId = $types->get((string) $row['type']);

            if ($typeId === null) {
                continue;
            }

            $key = GrantPhase::Application->value.'|'.$typeId;

            // Confermare un documento spento lo riaccende: qualcuno lo sta chiedendo.
            $all[$key] = isset($all[$key]) ? ['is_active' => true] + $all[$key] : [
                'document_type_id' => $typeId,
                'phase' => GrantPhase::Application->value,
                'is_mandatory' => $row['mandatory'],
                'client_instructions' => $row['notes'],
                'sort_order' => count($all),
            ];
        }

        return array_values($all);
    }
}
