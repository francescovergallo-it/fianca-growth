<?php

namespace App\Services\Grants\Validation;

use App\Enums\CompanySizeClass;
use App\Enums\GrantPhase;
use App\Models\GrantAidIntensity;
use App\Models\GrantExpenseCategory;
use App\Models\GrantProgram;
use App\Models\GrantRule;

/**
 * I dati rilevanti di un bando, scritti come si leggono.
 *
 * È l'unico elenco di ciò che chiede una nuova validazione: quello che non sta
 * qui (note interne, tag, link, fonti, istruzioni ai clienti) si corregge
 * senza toccarla. I testi restano leggibili anche se domani cambiano i codici.
 */
class GrantProgramSnapshot
{
    public const GROUPS = [
        'deadline' => 'Scadenza',
        'beneficiaries' => 'Beneficiari',
        'territory' => 'Territorio',
        'scheme' => 'Regime di aiuto',
        'requirements' => 'Requisiti',
        'documents' => 'Documenti della fase «Domanda»',
        'spending' => 'Regole di spesa',
    ];

    /**
     * Dove un elenco vuoto cambia l'esito per le aziende, si scrive: chi
     * valida lo legge e lo conferma, invece di non vedere niente.
     */
    public const NO_LIMIT = 'Nessun elenco: vale come «nessun limite»';

    /**
     * @return array<string, array{group: string, label: string, value: string|null}>
     */
    public function of(GrantProgram $program): array
    {
        // Riletto: chi chiama ha appena scritto, o sta per farlo.
        $program = GrantProgram::query()->withoutGlobalScopes()
            ->with(['expenseCategories', 'aidIntensities.expenseCategory', 'rules', 'documentRequirements.documentType'])
            ->findOrFail($program->id);

        $rows = [];

        foreach ($this->fields($program) as $group => $fields) {
            foreach ($fields as $key => [$label, $value]) {
                $value = trim((string) $value);
                $rows[$key] = ['group' => $group, 'label' => $label, 'value' => $value === '' ? null : $value];
            }
        }

        return $rows;
    }

    /**
     * @param  array<string, array{group: string, label: string, value: string|null}>  $before
     * @param  array<string, array{group: string, label: string, value: string|null}>  $after
     * @return array<int, array{key: string, label: string, before: string|null, after: string|null}>
     */
    public function diff(array $before, array $after): array
    {
        $changes = [];

        foreach (array_keys($before + $after) as $key) {
            [$old, $new] = [$before[$key]['value'] ?? null, $after[$key]['value'] ?? null];

            if ($old !== $new) {
                $changes[] = ['key' => (string) $key, 'label' => ($after[$key] ?? $before[$key])['label'], 'before' => $old, 'after' => $new];
            }
        }

        return $changes;
    }

    /**
     * @return array<string, array<string, array{0: string, 1: string|null}>>
     */
    private function fields(GrantProgram $p): array
    {
        $documents = [];

        foreach ($p->requirementsForPhase(GrantPhase::Application) as $row) {
            $documents['document:'.$row->document_type_id] = [
                (string) ($row->documentType->name ?? 'Documento'),
                ($row->is_mandatory ? 'Obbligatorio' : 'Facoltativo')
                    .($row->min_investment_amount === null ? '' : ', da un investimento di '.$this->euro((float) $row->min_investment_amount))
                    .($row->max_age_days === null ? '' : ", di non più di {$row->max_age_days} giorni"),
            ];
        }

        $chapters = $p->expenseCategories->where('is_active', true)
            ->mapWithKeys(fn (GrantExpenseCategory $row): array => ['chapter:'.$row->id => ['Capitolo «'.$row->label().'»', $this->chapter($row)]])->all();

        $intensities = $p->aidIntensities
            ->mapWithKeys(fn (GrantAidIntensity $row): array => ['intensity:'.$row->id => [
                'Intensità'.($row->company_size === null ? '' : ', '.mb_strtolower($row->company_size->label()))
                    .($row->expenseCategory === null ? '' : ', '.$row->expenseCategory->name),
                $row->describe(),
            ]])->all();

        $rules = $p->rules->where('is_active', true)
            ->mapWithKeys(fn (GrantRule $row): array => ['rule:'.$row->id => ['Regola «'.$row->type->label().'»', $this->rule($row)]])->all();

        $yesNo = fn (?bool $value): ?string => $value === null ? null : ($value ? 'Sì' : 'No');

        return [
            'deadline' => [
                'opens' => ['Apertura', $p->window_opens_at?->format('d/m/Y')],
                'deadline' => ['Scadenza', $p->deadlineText()],
            ],
            'beneficiaries' => [
                'beneficiaries' => ['Beneficiari', $p->beneficiaries],
                'company_sizes' => ['Dimensioni ammesse', $this->list(array_map(
                    fn (mixed $size): string => CompanySizeClass::tryFrom((string) $size)?->label() ?? (string) $size,
                    $p->eligible_company_sizes ?? []
                )) ?: self::NO_LIMIT],
                'ownership' => ['Imprese giovanili e femminili', $this->list(array_values(array_intersect_key(GrantProgram::OWNERSHIP, array_flip($p->ownership_requirements ?? []))))],
                'ateco_included' => ['ATECO ammessi', $this->list($p->ateco_included) ?: self::NO_LIMIT],
                'ateco_excluded' => ['ATECO esclusi', $this->list($p->ateco_excluded)],
            ],
            'territory' => [
                'territory' => ['Territorio', $p->territory],
                'territory_level' => ['Livello', GrantProgram::TERRITORY_LEVELS[$p->territory_level] ?? null],
            ],
            'scheme' => [
                'aid_scheme' => ['Regime di aiuto', $p->aid_scheme->label()],
                'aid_forms' => ['Forma', $this->list($p->aidFormLabels())],
                'min_aid_amount' => ['Contributo minimo', $this->euro($p->min_aid_amount)],
                'max_aid_amount' => ['Contributo massimo', $this->euro($p->max_aid_amount)],
                'cumulation_notes' => ['Cumulabilità', $p->cumulation_notes],
            ],
            'requirements' => [
                'min_investment' => ['Investimento minimo', $this->euro($p->min_investment_amount)],
                'max_investment' => ['Investimento massimo', $this->euro($p->max_investment_amount)],
                'amount_notes' => ['Importi diversi per tipo d\'impresa', $p->amount_notes],
                'selection_mode' => ['Modalità', GrantProgram::SELECTION_MODES[$p->selection_mode] ?? null],
            ],
            'documents' => $documents,
            'spending' => $chapters + $intensities + $rules + [
                'excluded_expenses' => ['Spese non ammesse', $p->excluded_expenses],
                'spending_constraint' => ['Vincolo di spesa', implode('. ', array_filter([$p->spending_constraint->label(), $p->spending_constraint_note]))],
                'incentive' => ['Le spese partono da', implode(', ', array_filter([
                    GrantProgram::INCENTIVE_EVENTS[$p->incentive_reference_event] ?? null,
                    $p->incentive_reference_date?->format('d/m/Y'),
                ]))],
                'partial_payment' => ['Spese pagate in parte', $p->partial_payment_reporting === 'pro_quota' ? 'Ammesse in proporzione' : 'Non ammesse'],
                'reporting_rules' => ['Regole di rendicontazione', $p->reporting_rules],
                'cup_invoice' => ['CUP in fattura', $yesNo($p->requires_cup_in_invoice)],
                'cup_payment' => ['CUP nella causale', $yesNo($p->requires_cup_in_payment_reason)],
                'invoice_payment' => ['Fattura nella causale', $yesNo($p->requires_invoice_in_payment_reason)],
                'cig' => ['CIG richiesto', $yesNo($p->requires_cig)],
                'sworn_appraisal' => ['Perizia giurata', implode('. ', array_filter([
                    GrantProgram::APPRAISALS[$p->sworn_appraisal] ?? null, $p->sworn_appraisal_condition,
                ]))],
                'appraisal_related' => ['Perizia per forniture da collegate', $yesNo($p->requires_sworn_appraisal_related)],
                'supplier_release' => ['Liberatoria del fornitore', $yesNo($p->requires_supplier_release)],
                'retention' => ['Mesi di vincolo', $p->retention_months === null ? null : (string) $p->retention_months],
                'response_days' => ['Giorni per le integrazioni', $p->integration_response_days === null ? null : (string) $p->integration_response_days],
            ],
        ];
    }

    private function chapter(GrantExpenseCategory $row): string
    {
        return implode(', ', array_filter([
            $row->min_share_percent === null ? null : 'minimo '.$this->number($row->min_share_percent).'%',
            $row->max_share_percent === null ? null : 'massimo '.$this->number($row->max_share_percent).'%',
            $row->min_amount === null ? null : 'minimo '.$this->euro($row->min_amount),
            $row->max_amount === null ? null : 'massimo '.$this->euro($row->max_amount),
            $row->threshold_group === null ? null : 'gruppo '.$row->threshold_group,
        ])) ?: 'senza limiti';
    }

    private function rule(GrantRule $row): string
    {
        $codes = $row->scopedCategoryCodes();
        $params = $row->params ?? [];
        ksort($params);

        return implode('. ', array_filter([
            rtrim($row->message, '. '),
            $codes === [] ? null : 'Capitoli: '.implode(', ', $codes),
            $row->scopedThresholdGroup() === null ? null : 'Gruppo: '.$row->scopedThresholdGroup(),
            $params === [] ? null : 'Valori: '.implode(', ', array_map(
                fn (mixed $value): string => is_numeric($value) ? $this->number((float) $value) : (is_scalar($value) ? (string) $value : (string) json_encode($value)),
                array_filter($params, fn (mixed $value): bool => $value !== null && $value !== '')
            )),
            $row->severity->label(),
        ]));
    }

    /** @param  array<int, mixed>|null  $values */
    private function list(?array $values): string
    {
        $values = array_map(strval(...), $values ?? []);
        sort($values);

        return implode(', ', $values);
    }

    private function euro(?float $value): ?string
    {
        return $value === null ? null : $this->number($value).' euro';
    }

    private function number(float $value): string
    {
        $text = number_format($value, 2, ',', '.');

        return str_ends_with($text, ',00') ? substr($text, 0, -3) : $text;
    }
}
