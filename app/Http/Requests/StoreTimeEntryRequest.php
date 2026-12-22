<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\AuthorizesProjectWrite;
use App\Rules\FourDigitYear;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Registrazione di ore su una commessa.
 *
 * `action_plan_id` è solo `integer` e non `exists:action_plans,id`: la regola
 * `exists` direbbe soltanto che quell'id esiste da qualche parte, e un id che
 * esiste sulla commessa di un altro cliente passerebbe. Che l'azione
 * appartenga a QUESTA commessa lo verifica `TimeEntryService`, che è l'unico
 * punto da cui le ore si scrivono.
 */
class StoreTimeEntryRequest extends FormRequest
{
    use AuthorizesProjectWrite;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'activity_date' => ['required', 'date', new FourDigitYear, 'before_or_equal:today'],
            // 4,2 sulla colonna: oltre 99,99 ore non entra, e un valore
            // simile su una singola giornata è comunque un errore di
            // battitura.
            'hours' => ['required', 'numeric', 'min:0.25', 'max:24'],
            'phase' => ['required', Rule::in(['ascolto', 'analisi', 'azioni', 'assistenza'])],
            'description' => ['required', 'string', 'max:2000'],
            'activity_type' => ['nullable', Rule::in([
                'field_visit', 'analysis', 'report_writing', 'meeting', 'training', 'audit', 'other',
            ])],
            'action_plan_id' => ['nullable', 'integer'],
            'site_id' => ['nullable', 'integer'],
            'is_billable' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'activity_date.before_or_equal' => 'Non si registrano ore per un giorno futuro.',
            'hours.min' => 'Il minimo registrabile è un quarto d\'ora.',
            'hours.max' => 'Oltre 24 ore in un giorno è un errore di battitura.',
            'description.required' => 'Scrivi cosa è stato fatto: un consuntivo senza descrizione non si rendiconta.',
        ];
    }
}
