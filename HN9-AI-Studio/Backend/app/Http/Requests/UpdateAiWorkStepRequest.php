<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateAiWorkStepRequest extends FormRequest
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
            'provider' => ['sometimes', 'nullable', 'string', 'max:64'],
            'api_key' => ['sometimes', 'nullable', 'string', 'max:512'],
            'model' => ['sometimes', 'nullable', 'string', 'max:200'],
            'voice_id' => ['sometimes', 'nullable', 'string', 'max:200'],
            'experimental' => ['sometimes', 'boolean'],
        ];
    }
}
