<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateAiUsagePricesRequest extends FormRequest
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
            'usd_inr_rate' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'prices' => ['sometimes', 'array'],
            'prices.*.provider_slug' => ['required_with:prices', 'string', 'max:64'],
            'prices.*.model' => ['required_with:prices', 'string', 'max:200'],
            'prices.*.unit_type' => ['required_with:prices', 'string', 'max:32'],
            'prices.*.input_usd_per_1m' => ['nullable', 'numeric', 'min:0'],
            'prices.*.output_usd_per_1m' => ['nullable', 'numeric', 'min:0'],
            'prices.*.usd_per_unit' => ['nullable', 'numeric', 'min:0'],
            'removed' => ['sometimes', 'array'],
            'removed.*.provider_slug' => ['required_with:removed', 'string', 'max:64'],
            'removed.*.model' => ['required_with:removed', 'string', 'max:200'],
            'removed.*.unit_type' => ['required_with:removed', 'string', 'max:32'],
        ];
    }
}
