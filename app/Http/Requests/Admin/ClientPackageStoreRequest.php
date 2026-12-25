<?php

namespace App\Http\Requests\Admin;

use App\Services\Admin\CalendarService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ClientPackageStoreRequest extends FormRequest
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
            'idempotency_key' => ['required', 'uuid'],
            // Set after the administrator confirms that the client really buys the same package once more.
            'allow_duplicate' => ['nullable', 'boolean'],
            'client_id' => ['required', 'integer', 'exists:clients,id'],
            'package_template_id' => ['nullable', 'integer', 'exists:package_templates,id'],
            // With a template its service and term are used; without one both are entered.
            'service_id' => [Rule::prohibitedIf($this->filled('package_template_id')), 'required_without:package_template_id', 'nullable', 'integer', Rule::exists('services', 'id')->withoutTrashed()->where('is_active', true)],
            'purchased_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now(CalendarService::TIMEZONE)->toDateString()],
            'name' => ['required', 'string', 'max:255'],
            'total_procedures' => ['required', 'integer', 'min:1'],
            'remaining_procedures' => ['required', 'integer', 'min:1', 'lte:total_procedures'],
            'purchased_amount' => ['required', 'numeric', 'min:0', 'max:99999999.99'],
            'expires_at' => [Rule::prohibitedIf($this->filled('package_template_id')), 'nullable', 'date', 'after:now'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'idempotency_key.*' => 'Обновите страницу и повторите назначение.',
            'client_id.*' => 'Выберите клиента из списка.',
            'package_template_id.*' => 'Выберите шаблон из списка.',
            'service_id.prohibited' => 'Услуга берётся из шаблона.',
            'service_id.*' => 'Выберите услугу: пакет действует только на одну.',
            'purchased_on.before_or_equal' => 'Дата покупки не может быть в будущем.',
            'purchased_on.*' => 'Укажите дату покупки.',
            'name.*' => 'Укажите название пакета (до 255 символов).',
            'total_procedures.*' => 'Количество процедур должно быть целым числом от 1.',
            'remaining_procedures.lte' => 'Оставшиеся процедуры не могут быть больше общего количества.',
            'remaining_procedures.*' => 'В новом пакете должна оставаться хотя бы одна процедура.',
            'purchased_amount.*' => 'Укажите сумму от 0 до 99999999.99 EUR.',
            'expires_at.prohibited' => 'Срок считается от даты покупки по шаблону.',
            'expires_at.after' => 'Срок действия уже прошёл. Укажите будущую дату или оставьте поле пустым.',
            'expires_at.*' => 'Укажите корректный срок действия.',
        ];
    }
}
