<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Switches a promotion off or on again. lock_version is the version the admin saw; switching on also needs
 * the regular price the admin saw, because the discount depends on it.
 */
class SitePromotionStateRequest extends FormRequest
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
            'lock_version' => ['required', 'integer', 'min:1'],
            'expected_regular_price_cents' => [
                Rule::requiredIf($this->routeIs('admin.site-promotions.enable')), 'integer', 'min:0',
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            '*' => 'Обновите страницу и попробуйте ещё раз.',
        ];
    }
}
