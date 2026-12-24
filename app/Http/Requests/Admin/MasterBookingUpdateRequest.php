<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class MasterBookingUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage-user-accounts') ?? false;
    }

    public function rules(): array
    {
        return [
            'is_bookable' => ['required', 'boolean'],
            'all_services' => ['required', 'boolean'],
            'service_ids' => ['present', 'array', 'max:500'],
            'service_ids.*' => ['integer', 'distinct', 'min:1'],
            'booking_version' => ['required', 'integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return [
            'is_bookable.required' => 'Укажите доступность мастера.',
            'all_services.required' => 'Выберите режим квалификаций.',
            'service_ids.present' => 'Укажите список услуг.',
            'service_ids.*.integer' => 'Выберите услуги из справочника.',
            'booking_version.required' => 'Откройте актуальные настройки мастера.',
        ];
    }
}
