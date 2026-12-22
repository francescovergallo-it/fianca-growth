<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\AuthorizesProjectWrite;
use App\Http\Requests\Concerns\NormalizesItalianInput;
use Illuminate\Foundation\Http\FormRequest;

class StoreDigitalChannelRequest extends FormRequest
{
    use AuthorizesProjectWrite;
    use NormalizesItalianInput;

    protected function prepareForValidation(): void
    {
        $this->normalizeMoneyInput(['monthly_budget']);
    }

    public function rules(): array
    {
        return [
            'channel_stage' => ['nullable', 'in:current,to_adopt'],
            'channel_type' => ['required', 'in:website,seo,social_facebook,social_instagram,social_linkedin,social_tiktok,google_ads,meta_ads,linkedin_ads,email_newsletter,blog,youtube,other'],
            'is_active' => ['nullable', 'boolean'],
            'has_analytics' => ['nullable', 'boolean'],
            'has_strategy' => ['nullable', 'boolean'],
            'monthly_budget' => ['nullable', 'numeric', 'min:0'],
            'performance_notes' => ['nullable', 'string'],
            'gap_notes' => ['nullable', 'string'],
        ];
    }
}
