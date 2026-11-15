<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\AuthorizesProjectWrite;
use Illuminate\Foundation\Http\FormRequest;

class StoreSurveyResponsesRequest extends FormRequest
{
    use AuthorizesProjectWrite;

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
