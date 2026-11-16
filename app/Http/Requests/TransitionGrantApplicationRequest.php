<?php

namespace App\Http\Requests;

use App\Enums\GrantApplicationStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Passaggio di stato.
 *
 * Qui si valida solo che lo stato esista: se la transizione sia ammessa, e se
 * le precondizioni siano soddisfatte, lo decide
 * GrantApplicationStateMachine. Duplicare quella logica nella validazione
 * significherebbe tenerla aggiornata in due posti.
 */
class TransitionGrantApplicationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'status' => ['required', Rule::enum(GrantApplicationStatus::class)],
            'note' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function targetStatus(): GrantApplicationStatus
    {
        return GrantApplicationStatus::from((string) $this->input('status'));
    }
}
