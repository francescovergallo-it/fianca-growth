<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SendProjectUpdateEmailRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'recipient_email' => ['required', 'email', 'max:255'],
            'cc_emails' => ['nullable', 'string', 'max:1000'],
            'report_scope' => ['required', 'in:general,detail'],
            'subject' => ['nullable', 'string', 'max:150'],
            'message' => ['nullable', 'string', 'max:5000'],
            'attach_csv' => ['nullable', 'boolean'],
            'attach_xlsx' => ['nullable', 'boolean'],
        ];
    }
}
