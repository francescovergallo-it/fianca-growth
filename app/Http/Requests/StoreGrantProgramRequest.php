<?php

namespace App\Http\Requests;

use App\Enums\AidForm;
use App\Enums\AidScheme;
use App\Enums\CompanySizeClass;
use App\Enums\GrantDeadlineType;
use App\Enums\GrantPhase;
use App\Enums\GrantProgramStatus;
use App\Enums\GrantRuleType;
use App\Enums\NeedCategory;
use App\Enums\RuleSeverity;
use App\Enums\SpendingConstraint;
use App\Http\Requests\Concerns\NormalizesItalianInput;
use App\Models\GrantDocumentRequirement;
use App\Models\GrantProgram;
use App\Rules\AvailableDocumentType;
use App\Rules\FourDigitYear;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Validazione del bando e di tutte le sue righe figlie.
 *
 * La validazione qui non riguarda il merito normativo — quello non è
 * verificabile da codice e resta compito di una persona — ma la coerenza
 * interna: una quota minima maggiore della massima, una regola senza il
 * parametro che la rende verificabile, una finestra che chiude prima di
 * aprirsi. Sono errori che altrimenti si scoprirebbero mesi dopo, sulla
 * bussola di una pratica.
 */
class StoreGrantProgramRequest extends FormRequest
{
    use NormalizesItalianInput;

    /**
     * Gli importi in euro del bando, anche nelle righe figlie.
     *
     * @var array<int, string>
     */
    private const MONEY_FIELDS = [
        'max_aid_amount',
        'min_aid_amount',
        'total_budget',
        'min_investment_amount',
        'max_investment_amount',
        'expense_categories.*.min_amount',
        'expense_categories.*.max_amount',
        'aid_intensities.*.max_amount',
        'document_requirements.*.min_investment_amount',
        'rules.*.params.amount',
    ];

    public function authorize(): bool
    {
        // L'autorizzazione vera è sulla rotta (policy GrantProgram).
        return true;
    }

    /**
     * Gli importi si scrivono all'italiana anche qui: si normalizzano prima
     * di `numeric`, con la stessa logica del form.
     */
    protected function prepareForValidation(): void
    {
        $this->normalizeMoneyInput(self::MONEY_FIELDS);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['nullable', 'string', 'max:255'],
            'code' => ['nullable', 'string', 'max:100'],
            'edition' => ['nullable', 'string', 'max:100'],
            'funding_entity' => ['nullable', 'string', 'max:255'],
            'measure' => ['nullable', 'string', 'max:255'],
            'territory' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'official_url' => ['nullable', 'url', 'max:500'],

            'aid_scheme' => ['required', Rule::enum(AidScheme::class)],
            'aid_forms' => ['nullable', 'array'],
            'aid_forms.*' => [Rule::enum(AidForm::class)],
            'cumulation_notes' => ['nullable', 'string', 'max:5000'],
            'cumulation_source' => ['nullable', 'string', 'max:500'],

            /*
             * Durata del vincolo dopo la fine dell'investimento.
             *
             * Serve a confrontarla con la scadenza del titolo di
             * disponibilita' della sede: un contratto che finisce prima e'
             * valido alla domanda e insufficiente per la misura. Nullable,
             * perche' un avviso calcolato su una durata inventata e' peggio
             * del controllo che non c'era.
             */
            'retention_months' => ['nullable', 'integer', 'min:0', 'max:360'],

            /*
             * I dati della rendicontazione, letti sull'Avviso.
             *
             * I sì/no sono TRE stati: vuoto = «nessuno l'ha letto», ed è
             * diverso da «no». Ogni controllo che li usa dichiara «non
             * verificato» quando sono vuoti, invece di assumere una risposta.
             */
            'partial_payment_reporting' => ['sometimes', 'required', Rule::in(['none', 'pro_quota'])],
            'spending_constraint' => ['sometimes', 'required', Rule::enum(SpendingConstraint::class)],
            'spending_constraint_note' => ['nullable', 'string', 'max:5000'],
            'requires_cup_in_payment_reason' => ['nullable', 'boolean'],
            'requires_invoice_in_payment_reason' => ['nullable', 'boolean'],
            'integration_response_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'requires_supplier_release' => ['nullable', 'boolean'],
            'supplier_release_template' => ['nullable', 'string', 'max:10000'],
            'requires_sworn_appraisal_related' => ['nullable', 'boolean'],
            'requires_cup_in_invoice' => ['nullable', 'boolean'],
            'sworn_appraisal' => ['nullable', Rule::in(array_keys(GrantProgram::APPRAISALS))],
            'sworn_appraisal_condition' => [
                'nullable', 'string', 'max:2000',
                'required_if:sworn_appraisal,'.GrantProgram::APPRAISAL_CONDITIONAL,
            ],
            'supplier_release_url' => ['nullable', 'url:http,https', 'max:500'],
            'max_aid_amount' => ['nullable', 'numeric', 'min:0'],
            'min_aid_amount' => ['nullable', 'numeric', 'min:0', 'max:99999999999'],
            'territory_level' => ['nullable', Rule::in(array_keys(GrantProgram::TERRITORY_LEVELS))],
            'selection_mode' => ['nullable', Rule::in(array_keys(GrantProgram::SELECTION_MODES))],
            'beneficiaries' => ['nullable', 'string', 'max:5000'],
            'total_budget' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'min_investment_amount' => ['nullable', 'numeric', 'min:0', 'max:99999999999'],
            'max_investment_amount' => ['nullable', 'numeric', 'min:0', 'max:99999999999'],
            'amount_notes' => ['nullable', 'string', 'max:5000'],
            'excluded_expenses' => ['nullable', 'string', 'max:5000'],
            'reporting_rules' => ['nullable', 'string', 'max:5000'],
            'requires_cig' => ['nullable', 'boolean'],
            'reporting_sources' => ['nullable', 'array:'.implode(',', array_keys(GrantProgram::REPORTING_RULES))],
            'reporting_sources.*' => ['array:source,note'],
            'reporting_sources.*.source' => ['nullable', 'string', 'max:500'],
            'reporting_sources.*.note' => ['nullable', 'string', 'max:2000'],
            'incentive_reference_event' => ['nullable', Rule::in(array_keys(GrantProgram::INCENTIVE_EVENTS))],
            'incentive_reference_date' => [
                'nullable', 'date', new FourDigitYear,
                'required_if:incentive_reference_event,'.GrantProgram::INCENTIVE_FROM_FIXED_DATE,
            ],

            'window_opens_at' => ['nullable', 'date', new FourDigitYear],
            'window_closes_at' => [
                'nullable', 'date', new FourDigitYear,
                'required_if:deadline_type,'.GrantDeadlineType::Fixed->value,
                'required_with:window_closes_time',
            ],
            'deadline_type' => ['nullable', Rule::enum(GrantDeadlineType::class)],
            'window_closes_time' => ['nullable', 'date_format:H:i'],
            'window_source' => ['nullable', 'string', 'max:2048'],
            'window_note' => ['nullable', 'string', 'max:2000'],
            'status' => ['required', Rule::enum(GrantProgramStatus::class)],

            'ownership_requirements' => ['nullable', 'array'],
            'ownership_requirements.*' => ['string', Rule::in(array_keys(GrantProgram::OWNERSHIP))],
            'eligible_company_sizes' => ['nullable', 'array'],
            'eligible_company_sizes.*' => ['string', Rule::in(CompanySizeClass::values())],
            'ateco_included' => ['nullable', 'array'],
            'ateco_included.*' => ['string', 'max:20'],
            'ateco_excluded' => ['nullable', 'array'],
            'ateco_excluded.*' => ['string', 'max:20'],
            'need_categories' => ['nullable', 'array'],
            // Dall'elenco della piattaforma: una parola scritta a mano non si
            // abbinerebbe a nessuna azienda. Quelle già salvate si possono tenere.
            'need_categories.*' => ['string', Rule::in([...NeedCategory::values(), ...$this->savedNeeds()])],
            'tags' => ['nullable', 'array'],
            'tags.*' => ['string', 'max:60'],

            'notes' => ['nullable', 'string', 'max:5000'],
            'google_drive_folder_id' => ['nullable', 'string', 'max:255'],
            'awarded_practice_drive_file_id' => ['nullable', 'string', 'max:255'],
            'closed_practice_drive_file_id' => ['nullable', 'string', 'max:255'],
            'is_active' => ['boolean'],

            // Capitoli di spesa.
            'expense_categories' => ['array'],
            'expense_categories.*.id' => ['nullable', 'integer'],
            'expense_categories.*.code' => ['required', 'string', 'max:50'],
            'expense_categories.*.name' => ['required', 'string', 'max:255'],
            'expense_categories.*.description' => ['nullable', 'string', 'max:2000'],
            'expense_categories.*.min_share_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'expense_categories.*.max_share_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'expense_categories.*.min_amount' => ['nullable', 'numeric', 'min:0'],
            'expense_categories.*.max_amount' => ['nullable', 'numeric', 'min:0'],
            'expense_categories.*.counts_toward_threshold' => ['boolean'],
            'expense_categories.*.threshold_group' => ['nullable', 'string', 'max:255'],
            'expense_categories.*.sort_order' => ['nullable', 'integer', 'min:0'],
            'expense_categories.*.is_active' => ['boolean'],

            // Intensità di aiuto.
            'aid_intensities' => ['array'],
            'aid_intensities.*.id' => ['nullable', 'integer'],
            'aid_intensities.*.category_code' => ['nullable', 'string', 'max:50'],
            'aid_intensities.*.company_size' => ['nullable', 'string', Rule::in(CompanySizeClass::values())],
            'aid_intensities.*.percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'aid_intensities.*.max_amount' => ['nullable', 'numeric', 'min:0'],
            'aid_intensities.*.notes' => ['nullable', 'string', 'max:2000'],

            // Regole parametriche.
            'rules' => ['array'],
            'rules.*.id' => ['nullable', 'integer'],
            'rules.*.type' => ['required', Rule::enum(GrantRuleType::class)],
            'rules.*.message' => ['required', 'string', 'max:1000'],
            'rules.*.source' => ['nullable', 'string', 'max:500'],
            'rules.*.note' => ['nullable', 'string', 'max:2000'],
            'rules.*.severity' => ['required', Rule::enum(RuleSeverity::class)],
            'rules.*.scope' => ['nullable', 'array'],
            'rules.*.params' => ['nullable', 'array'],
            'rules.*.is_active' => ['boolean'],
            'rules.*.sort_order' => ['nullable', 'integer', 'min:0'],

            // Fasi e documenti richiesti.
            'has_interim_reports' => ['sometimes', 'boolean'],
            'phases_without_documents' => ['sometimes', 'array'],
            'phases_without_documents.*' => [Rule::in(array_keys(GrantPhase::options()))],
            'document_requirements' => ['array'],
            'document_requirements.*.document_type_id' => ['required', 'integer', new AvailableDocumentType],
            'document_requirements.*.phase' => ['required', Rule::enum(GrantPhase::class)],
            'document_requirements.*.is_mandatory' => ['boolean'],
            // Lo decide il tipo di documento: si accetta e non si usa.
            'document_requirements.*.scope' => [
                'nullable',
                Rule::in([GrantDocumentRequirement::SCOPE_BASE, GrantDocumentRequirement::SCOPE_SPECIFIC]),
            ],
            'document_requirements.*.client_instructions' => ['nullable', 'string', 'max:2000'],
            'document_requirements.*.internal_notes' => ['nullable', 'string', 'max:5000'],
            'document_requirements.*.needs_review' => ['boolean'],
            'document_requirements.*.min_investment_amount' => ['nullable', 'numeric', 'min:0'],
            'document_requirements.*.max_age_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'document_requirements.*.template_path' => ['nullable', 'string', 'max:500'],
            'document_requirements.*.template_url' => ['nullable', 'url', 'max:500'],
            'document_requirements.*.sort_order' => ['nullable', 'integer', 'min:0'],
            'document_requirements.*.is_active' => ['boolean'],
        ];
    }

    /** @return array<int, string> */
    private function savedNeeds(): array
    {
        $program = $this->route('grantProgram');

        return $program instanceof GrantProgram ? ($program->need_categories ?? []) : [];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $this->validateWindow($validator);
            $this->validateCategoryCodesAreUnique($validator);
            $this->validateCodesInUse($validator);
            $this->validateRuleScopes($validator);
            $this->validateCategoryShares($validator);
            $this->validateRuleParams($validator);
        });
    }

    private function validateWindow(Validator $validator): void
    {
        $opens = $this->input('window_opens_at');
        $closes = $this->input('window_closes_at');

        if (is_string($opens) && is_string($closes) && $opens !== '' && $closes !== '' && $closes < $opens) {
            $validator->errors()->add(
                'window_closes_at',
                'La chiusura dello sportello non può precedere l\'apertura.'
            );
        }

        $min = $this->input('min_investment_amount');
        $max = $this->input('max_investment_amount');

        if (is_numeric($min) && is_numeric($max) && (float) $min > (float) $max) {
            $validator->errors()->add('max_investment_amount', 'L\'investimento massimo non può essere inferiore al minimo.');
        }

        [$min, $max] = [$this->input('min_aid_amount'), $this->input('max_aid_amount')];

        if (is_numeric($min) && is_numeric($max) && (float) $min > (float) $max) {
            $validator->errors()->add('min_aid_amount', 'Il contributo minimo non può superare il massimo.');
        }
    }

    /**
     * Il codice del capitolo è la chiave con cui si riconosce una riga fra un
     * salvataggio e il successivo: due codici uguali farebbero perdere una
     * delle due righe senza dirlo.
     */
    private function validateCategoryCodesAreUnique(Validator $validator): void
    {
        $codes = [];

        foreach ((array) $this->input('expense_categories', []) as $index => $row) {
            $code = is_array($row) ? trim((string) ($row['code'] ?? '')) : '';

            if ($code === '') {
                continue;
            }

            if (in_array($code, $codes, true)) {
                $validator->errors()->add(
                    "expense_categories.{$index}.code",
                    "Il codice «{$code}» è già usato da un altro capitolo di questo bando."
                );
            }

            $codes[] = $code;
        }
    }

    /**
     * Con almeno una pratica il codice di un capitolo non cambia più.
     */
    private function validateCodesInUse(Validator $validator): void
    {
        $program = $this->route('grantProgram');

        if (! $program instanceof GrantProgram || ! $program->isInUse()) {
            return;
        }

        $codes = $program->expenseCategories()->pluck('code', 'id');

        foreach ((array) $this->input('expense_categories', []) as $index => $row) {
            $current = is_array($row) ? $codes->get((int) ($row['id'] ?? 0)) : null;

            if ($current !== null && trim((string) ($row['code'] ?? '')) !== $current) {
                $validator->errors()->add(
                    "expense_categories.{$index}.code",
                    "Il bando ha già delle pratiche: il codice resta «{$current}». Puoi correggere il nome."
                );
            }
        }
    }

    /**
     * Una regola su un capitolo che non esiste non verifica niente, e in
     * pagina somiglia a una regola rispettata.
     */
    private function validateRuleScopes(Validator $validator): void
    {
        if (! is_array($this->input('expense_categories'))) {
            return;
        }

        $chapters = collect((array) $this->input('expense_categories'))->filter(fn ($row): bool => is_array($row));
        $codes = $chapters->map(fn (array $row): string => trim((string) ($row['code'] ?? '')))->all();

        $groups = $chapters->map(fn (array $row): string => trim((string) ($row['threshold_group'] ?? '')))->filter()->all();

        // Un capitolo tolto dal modulo resta nel bando, disattivato: la regola
        // che lo cita la segnala la pagina del bando, qui non si rifiuta.
        $program = $this->route('grantProgram');

        if ($program instanceof GrantProgram) {
            $saved = $program->expenseCategories()->get(['code', 'threshold_group']);
            $codes = [...$codes, ...$saved->pluck('code')->all()];
            $groups = [...$groups, ...$saved->pluck('threshold_group')->filter()->all()];
        }

        foreach ((array) $this->input('rules', []) as $index => $row) {
            if (! is_array($row) || ! filter_var($row['is_active'] ?? true, FILTER_VALIDATE_BOOLEAN)) {
                continue;
            }

            $scope = is_array($row['scope'] ?? null) ? $row['scope'] : [];
            $wanted = is_array($scope['category_codes'] ?? null) ? $scope['category_codes'] : [];
            $unknown = array_diff(array_map(fn ($code): string => is_scalar($code) ? (string) $code : '', $wanted), $codes);

            if ($unknown !== []) {
                $validator->errors()->add("rules.{$index}.scope", sprintf(
                    'Questi capitoli non ci sono nel bando: %s.', implode(', ', $unknown)
                ));
            }

            $group = $scope['threshold_group'] ?? null;

            if (is_string($group) && $group !== '' && ! in_array($group, $groups, true)) {
                $validator->errors()->add("rules.{$index}.scope", "Nessun capitolo appartiene al gruppo «{$group}».");
            }
        }
    }

    private function validateCategoryShares(Validator $validator): void
    {
        foreach ((array) $this->input('expense_categories', []) as $index => $row) {
            if (! is_array($row)) {
                continue;
            }

            $min = $row['min_share_percent'] ?? null;
            $max = $row['max_share_percent'] ?? null;

            if (is_numeric($min) && is_numeric($max) && (float) $min > (float) $max) {
                $validator->errors()->add(
                    "expense_categories.{$index}.max_share_percent",
                    'La quota massima non può essere inferiore alla quota minima.'
                );
            }

            $minAmount = $row['min_amount'] ?? null;
            $maxAmount = $row['max_amount'] ?? null;

            if (is_numeric($minAmount) && is_numeric($maxAmount) && (float) $minAmount > (float) $maxAmount) {
                $validator->errors()->add(
                    "expense_categories.{$index}.max_amount",
                    'L\'importo massimo non può essere inferiore all\'importo minimo.'
                );
            }
        }
    }

    /**
     * Una regola senza il suo parametro non verifica niente: resterebbe muta
     * sulla bussola senza che nessuno se ne accorga. È il peggiore dei casi,
     * perché somiglia a una regola rispettata.
     */
    private function validateRuleParams(Validator $validator): void
    {
        foreach ((array) $this->input('rules', []) as $index => $row) {
            if (! is_array($row)) {
                continue;
            }

            $type = GrantRuleType::tryFrom((string) ($row['type'] ?? ''));

            if ($type === null) {
                continue;
            }

            $params = is_array($row['params'] ?? null) ? $row['params'] : [];

            foreach ($type->requiredParams() as $key) {
                $value = $params[$key] ?? null;

                if ($value === null || $value === '') {
                    $validator->errors()->add(
                        "rules.{$index}.params.{$key}",
                        sprintf(
                            'La regola «%s» richiede il parametro "%s", altrimenti non verifica nulla.',
                            $type->label(),
                            $key
                        )
                    );
                }
            }

            // Le regole di quota lavorano su un ambito: senza ambito non si sa
            // di quali capitoli calcolare la percentuale.
            if (in_array($type, [GrantRuleType::MinShare, GrantRuleType::MaxShare], true)) {
                $scope = is_array($row['scope'] ?? null) ? $row['scope'] : [];
                $codes = $scope['category_codes'] ?? [];
                $group = $scope['threshold_group'] ?? null;

                if ((! is_array($codes) || $codes === []) && ! is_string($group)) {
                    $validator->errors()->add(
                        "rules.{$index}.scope",
                        'Indica i capitoli di spesa o il gruppo su cui si calcola la quota.'
                    );
                }
            }
        }
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'name' => 'nome del bando',
            'aid_scheme' => 'regime di aiuto',
            'status' => 'stato dello sportello',
            'window_opens_at' => 'apertura dello sportello',
            'window_closes_at' => 'chiusura dello sportello',
            'deadline_type' => 'tipo di scadenza',
            'window_closes_time' => 'ora di chiusura',
            'window_source' => 'fonte',
            'window_note' => 'nota',
            'sworn_appraisal' => 'perizia giurata',
            'sworn_appraisal_condition' => 'per che cosa serve la perizia',
            'supplier_release_url' => 'link al modello di liberatoria',
            'max_aid_amount' => 'contributo massimo',
            'min_aid_amount' => 'contributo minimo',
            'cumulation_source' => 'fonte della cumulabilità',
        ];
    }
}
