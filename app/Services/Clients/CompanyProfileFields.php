<?php

namespace App\Services\Clients;

use App\Support\ItalianNumber;

/**
 * I dati aziendali che si leggono dalla visura e che il cliente può proporre.
 *
 * Un elenco solo: quello che non sta qui non esce verso l'Area Cliente e non
 * entra da una sua proposta. Dimensione, note e indirizzi per le notifiche
 * restano dello studio.
 */
class CompanyProfileFields
{
    /** @var array<string, string> */
    public const LABELS = [
        'company_name' => 'Ragione sociale',
        'legal_form' => 'Forma giuridica',
        'vat_number' => 'Partita IVA',
        'fiscal_code' => 'Codice fiscale',
        'rea_number' => 'Numero REA',
        'share_capital' => 'Capitale sociale',
        'ateco_code' => 'Codice ATECO',
        'ateco_description' => 'Descrizione attività',
        'registered_office_address' => 'Sede legale: indirizzo',
        'registered_office_city' => 'Sede legale: città',
        'registered_office_province' => 'Sede legale: provincia',
        'address' => 'Sede operativa: indirizzo',
        'city' => 'Sede operativa: città',
        'province' => 'Sede operativa: provincia',
        'pec' => 'PEC',
        'sdi_code' => 'Codice SDI',
        'contact_name' => 'Referente',
        'contact_email' => 'Email referente',
        'contact_phone' => 'Telefono referente',
    ];

    /** Quelli che una visura contiene. */
    public const FROM_VISURA = [
        'company_name', 'legal_form', 'vat_number', 'fiscal_code', 'rea_number', 'share_capital',
        'ateco_code', 'ateco_description', 'registered_office_address', 'registered_office_city',
        'registered_office_province', 'pec',
    ];

    /**
     * @return array<string, array<int, string>>
     */
    public static function rules(): array
    {
        return [
            'company_name' => ['required', 'string', 'max:255'],
            'legal_form' => ['nullable', 'string', 'max:50'],
            'vat_number' => ['nullable', 'regex:/^\d{11}$/'],
            'fiscal_code' => ['nullable', 'regex:/^(\d{11}|[A-Z0-9]{16})$/'],
            'rea_number' => ['nullable', 'string', 'max:50'],
            'share_capital' => ['nullable', 'numeric', 'min:0', 'max:9999999999999'],
            'ateco_code' => ['nullable', 'regex:/^\d{2}(\.\d{1,2}){0,3}$/'],
            'ateco_description' => ['nullable', 'string', 'max:255'],
            'registered_office_address' => ['nullable', 'string', 'max:255'],
            'registered_office_city' => ['nullable', 'string', 'max:100'],
            'registered_office_province' => ['nullable', 'regex:/^[A-Z]{2}$/'],
            'address' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'],
            'province' => ['nullable', 'regex:/^[A-Z]{2}$/'],
            'pec' => ['nullable', 'email', 'max:255'],
            'sdi_code' => ['nullable', 'regex:/^[A-Z0-9]{6,7}$/'],
            'contact_name' => ['nullable', 'string', 'max:255'],
            'contact_email' => ['nullable', 'email', 'max:255'],
            'contact_phone' => ['nullable', 'string', 'max:50'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            'company_name.required' => 'La ragione sociale serve.',
            'vat_number.regex' => 'La partita IVA ha 11 cifre.',
            'fiscal_code.regex' => 'Il codice fiscale ha 11 cifre, o 16 caratteri per le ditte individuali.',
            'share_capital.numeric' => 'Scrivete solo l\'importo, per esempio 10.000,00.',
            'ateco_code.regex' => 'Il codice ATECO si scrive con i punti, per esempio 41.20.00.',
            'registered_office_province.regex' => 'Usate la sigla di due lettere, per esempio TA.',
            'province.regex' => 'Usate la sigla di due lettere, per esempio TA.',
            'sdi_code.regex' => 'Il codice SDI ha 7 caratteri (6 per gli enti pubblici).',
            'pec.email' => 'Questa PEC non è un indirizzo valido.',
            'contact_email.email' => 'Questa email non è un indirizzo valido.',
        ];
    }

    /**
     * Porta i valori nella forma in cui si salvano, senza giudicarli.
     *
     * @param  array<array-key, mixed>  $values
     * @return array<string, string|null>
     */
    public static function normalize(array $values): array
    {
        $clean = [];

        foreach (array_keys(self::LABELS) as $field) {
            if (! array_key_exists($field, $values)) {
                continue;
            }

            $value = is_scalar($values[$field]) ? trim((string) $values[$field]) : '';

            $value = match ($field) {
                'vat_number' => (string) preg_replace(['/\s+/', '/^IT(?=\d)/i'], '', $value),
                'fiscal_code', 'sdi_code' => strtoupper((string) preg_replace('/\s+/', '', $value)),
                'province', 'registered_office_province' => strtoupper(trim($value, ' ()')),
                'pec', 'contact_email' => strtolower($value),
                'share_capital' => self::amount($value),
                default => $value,
            };

            $clean[$field] = $value === '' ? null : $value;
        }

        return $clean;
    }

    /**
     * «10.000,00», «€ 10.000» e «10000.00» sono lo stesso importo.
     *
     * La lettura è quella condivisa di ItalianNumber, così il capitale sociale
     * si comporta come ogni altro importo: «1.234,56» è milleduecento, e una
     * forma all'inglese come «1,234.56» non viene letta 1,23 ma fermata dalla
     * validazione. Qui, in più, il risultato esce a due decimali.
     */
    public static function amount(string $value): string
    {
        $number = ItalianNumber::toDecimalString($value);

        // Un testo che non è un numero resta com'è: lo ferma la validazione.
        return is_numeric($number) ? number_format((float) $number, 2, '.', '') : $value;
    }
}
