<?php

namespace App\Http\Requests;

use App\Enums\ClientNotice;
use App\Enums\GrantApplicationStatus;
use App\Http\Requests\Concerns\NormalizesItalianInput;
use App\Models\GrantApplication;
use App\Rules\FourDigitYear;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Passaggio di stato.
 *
 * Qui si valida solo che lo stato esista: se la transizione sia ammessa, e se
 * le precondizioni siano soddisfatte, lo decide
 * GrantApplicationStateMachine. Duplicare quella logica nella validazione
 * significherebbe tenerla aggiornata in due posti.
 *
 * Per «Ammessa» si accettano anche data, importi e provvedimento.
 */
class TransitionGrantApplicationRequest extends FormRequest
{
    use NormalizesItalianInput;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->normalizeMoneyInput(['granted_aid_amount', 'admitted_investment_amount']);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'status' => ['required', Rule::enum(GrantApplicationStatus::class)],
            'note' => ['nullable', 'string', 'max:2000'],
            'accept_missing' => ['boolean'],

            // L'avviso al cliente, dove il passaggio lo prevede.
            'client_notice' => ['nullable', ClientNotice::rule()],
            'client_text' => ['nullable', 'string', 'max:1000'],

            'granted_at' => ['nullable', 'date', 'before_or_equal:today', new FourDigitYear],
            'granted_aid_amount' => ['nullable', 'numeric', 'min:0'],
            'admitted_investment_amount' => ['nullable', 'numeric', 'min:0'],
            'grant_document' => ['nullable', 'file', 'max:'.(int) config('finanza.documents.max_file_size_kb', 20480)],
        ];
    }

    /**
     * Gli stessi controlli della modifica della pratica.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $application = $this->route('grantApplication');

            if (! $application instanceof GrantApplication) {
                return;
            }

            $granted = $this->input('granted_aid_amount');

            if (is_numeric($granted) && $application->requested_aid_amount !== null
                && (float) $granted > $application->requested_aid_amount) {
                $validator->errors()->add(
                    'granted_aid_amount',
                    'L\'agevolazione concessa risulta superiore a quella richiesta: verifica gli importi.'
                );
            }

            if ($this->filled('granted_at') && $validator->errors()->missing('granted_at')
                && $application->submitted_at !== null
                && $this->date('granted_at')?->lt($application->submitted_at)) {
                $validator->errors()->add('granted_at', 'La concessione non può precedere la presentazione.');
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'granted_at' => 'data di concessione',
            'granted_aid_amount' => 'agevolazione concessa',
            'admitted_investment_amount' => 'investimento ammesso',
            'grant_document' => 'provvedimento',
        ];
    }

    public function targetStatus(): GrantApplicationStatus
    {
        return GrantApplicationStatus::from((string) $this->input('status'));
    }
}
