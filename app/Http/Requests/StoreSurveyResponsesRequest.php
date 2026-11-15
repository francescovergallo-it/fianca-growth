<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreSurveyResponsesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'responses' => ['required', 'array', 'min:1'],
            'responses.*.question_id' => ['required', 'integer', 'exists:survey_questions,id'],
            'responses.*.response_value' => ['nullable', 'string'],
            'responses.*.consultant_notes' => ['nullable', 'string'],
        ];
    }
}
