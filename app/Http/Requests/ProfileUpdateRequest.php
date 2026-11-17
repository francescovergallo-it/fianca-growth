<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProfileUpdateRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required',
                'string',
                'lowercase',
                'email',
                'max:255',
                Rule::unique(User::class)->ignore($this->user()->id),
            ],

            /*
             * Riepiloghi automatici via email.
             *
             * Un interruttore solo, per qualunque ruolo: governa il
             * riepilogo giornaliero dell'Area Cliente e quello settimanale
             * «programmato contro fatto». Due colonne separate avrebbero
             * prodotto due interruttori da spiegare per la stessa richiesta:
             * «non mandarmi riepiloghi via email».
             *
             * Il digest giornaliero degli AVVISI non lo guarda, e non deve:
             * quello e' la coda di lavoro dello studio.
             */
            'email_digest_enabled' => ['nullable', 'boolean'],
        ];
    }
}
