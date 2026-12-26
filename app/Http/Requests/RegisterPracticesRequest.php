<?php

namespace App\Http\Requests;

use App\Enums\GrantApplicationStatus;
use App\Enums\UserRole;
use App\Http\Requests\Concerns\NormalizesItalianInput;
use App\Models\Client;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\User;
use App\Rules\FourDigitYear;
use App\Services\Grants\PracticeCoherence;
use App\Services\Grants\PracticeSheet;
use App\Services\Grants\Validation\GrantValidationService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Più pratiche già avviate in una volta. O vanno bene tutte, o non se ne
 * registra nessuna: ogni errore dice in quale riga sta.
 */
class RegisterPracticesRequest extends FormRequest
{
    use NormalizesItalianInput;

    public function authorize(): bool
    {
        // L'autorizzazione vera è nel controller (policy GrantApplication).
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->normalizeMoneyInput(['rows.*.planned_investment_amount', 'rows.*.requested_aid_amount', 'rows.*.granted_aid_amount']);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'owner_user_id' => ['nullable', 'integer'],
            'rows' => ['required', 'array', 'list', 'min:1', 'max:'.PracticeSheet::MAX_ROWS],
            'rows.*.client_id' => ['required', 'integer'],
            'rows.*.grant_program_id' => ['required', 'integer'],
            'rows.*.status' => ['required', Rule::in(array_column(GrantApplicationStatus::registrable(), 'value'))],
            'rows.*.code' => ['nullable', 'string', 'max:255'],
            'rows.*.protocol_number' => ['nullable', 'string', 'max:255'],
            'rows.*.cup' => ['nullable', 'string', 'max:50'],
            'rows.*.submitted_at' => ['nullable', 'date_format:Y-m-d', new FourDigitYear],
            'rows.*.granted_at' => ['nullable', 'date_format:Y-m-d', new FourDigitYear],
            'rows.*.planned_investment_amount' => ['nullable', 'numeric', 'min:0'],
            'rows.*.requested_aid_amount' => ['nullable', 'numeric', 'min:0'],
            'rows.*.granted_aid_amount' => ['nullable', 'numeric', 'min:0'],
            // Due pratiche della stessa azienda sullo stesso bando: solo se è voluto.
            'rows.*.another' => ['nullable', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isEmpty()) {
                $this->checkRows($validator);
            }
        });
    }

    private function checkRows(Validator $validator): void
    {
        $rows = $this->array('rows');
        $user = $this->user();
        $clients = Client::query()->visibleTo($user)->whereIn('id', array_column($rows, 'client_id'))->get()->keyBy('id');
        $programs = GrantProgram::query()->whereIn('id', array_column($rows, 'grant_program_id'))->get()->keyBy('id');
        $validation = app(GrantValidationService::class);
        $seen = GrantApplication::query()->whereIn('client_id', $clients->keys())->get(['id', 'client_id', 'grant_program_id', 'code'])
            ->mapWithKeys(fn (GrantApplication $a): array => ["{$a->client_id}:{$a->grant_program_id}" => 'ha già la pratica «'.($a->code ?: $a->id).'» su questo bando'])
            ->all();
        $tenants = [];

        foreach ($rows as $index => $row) {
            $client = $clients->get((int) $row['client_id']);
            $program = $programs->get((int) $row['grant_program_id']);
            $fail = fn (string $field, string $message) => $validator->errors()->add("rows.{$index}.{$field}", $message);

            if ($client === null) {
                $fail('client_id', 'Questa azienda non è fra quelle che segui.');
            } else {
                $tenants[] = $client->tenant_id;
            }

            if ($program === null || ($client !== null && $program->tenant_id !== $client->tenant_id)) {
                $fail('grant_program_id', 'Il bando scelto non è nel vostro catalogo.');
            } elseif ($validation->blocks($program)) {
                $fail('grant_program_id', 'Questo bando va validato prima di associare un\'azienda.');
            }

            $pair = $row['client_id'].':'.$row['grant_program_id'];

            if (isset($seen[$pair]) && ! filter_var($row['another'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                $fail('another', "L'azienda {$seen[$pair]}. Se è davvero un'altra, spunta la casella.");
            }

            $seen[$pair] ??= 'compare già in un\'altra riga con questo bando';

            foreach (PracticeCoherence::problems($row) as $field => $message) {
                $fail($field, $message);
            }
        }

        $owner = $this->input('owner_user_id');

        if ($owner !== null && array_diff($tenants, [User::query()->whereKey((int) $owner)->whereIn('role', UserRole::group('write'))->value('tenant_id')]) !== []) {
            $validator->errors()->add('owner_user_id', 'Il responsabile dev\'essere una persona del vostro studio.');
        }
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'rows' => 'elenco delle pratiche',
            'owner_user_id' => 'responsabile interno',
            'rows.*.client_id' => 'azienda',
            'rows.*.grant_program_id' => 'bando',
            'rows.*.status' => 'stato',
            'rows.*.code' => 'codice pratica',
            'rows.*.protocol_number' => 'protocollo',
            'rows.*.cup' => 'CUP',
            'rows.*.submitted_at' => 'data di presentazione',
            'rows.*.granted_at' => 'data di concessione',
            'rows.*.planned_investment_amount' => 'investimento previsto',
            'rows.*.requested_aid_amount' => 'agevolazione richiesta',
            'rows.*.granted_aid_amount' => 'agevolazione concessa',
        ];
    }
}
