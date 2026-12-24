<?php

namespace App\Http\Requests\Admin;

use App\Enums\ShopReservationStatus;
use App\Http\Requests\Site\SiteInquiryRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Data of the admin actions on a reservation; which fields are needed depends on the route.
 */
class ShopReservationActionRequest extends FormRequest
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
        // The salon's local date decides what "today" is.
        $pickup = ['date_format:Y-m-d', 'after_or_equal:'.SiteInquiryRequest::today()->toDateString()];

        return match ($this->route()->getActionMethod()) {
            'confirm' => [
                // The product's current price shown next to the button.
                'seen_price_cents' => ['required', 'integer', 'min:0'],
                'pickup_until' => ['bail', 'nullable', ...$pickup],
            ],
            'cancel' => [
                'seen_status' => ['required', 'string', Rule::in([
                    ShopReservationStatus::PENDING->value,
                    ShopReservationStatus::CONFIRMED->value,
                ])],
            ],
            'pickup' => [
                'pickup_until' => ['bail', 'present', 'nullable', ...$pickup],
                // The version of the reservation the admin started editing from.
                'lock_version' => ['required', 'integer', 'min:1'],
            ],
            default => [],
        };
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'pickup_until.after_or_equal' => 'Срок самовывоза не может быть в прошлом.',
            'pickup_until.*' => 'Укажите дату самовывоза или оставьте поле пустым.',
            'seen_price_cents.*' => 'Обновите страницу и повторите.',
            'seen_status.*' => 'Обновите страницу и повторите.',
            'lock_version.*' => 'Обновите страницу и повторите.',
        ];
    }
}
