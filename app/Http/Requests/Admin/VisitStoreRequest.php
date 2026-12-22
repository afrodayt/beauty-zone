<?php

namespace App\Http\Requests\Admin;

use App\Enums\PaymentMethod;
use App\Enums\VisitStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class VisitStoreRequest extends FormRequest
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
            'client_id' => ['required', 'integer', 'exists:clients,id'],
            'service_id' => ['required', 'integer', 'exists:services,id'],
            'device_id' => ['nullable', 'integer', 'exists:devices,id'],
            'master_id' => ['nullable', 'integer', 'exists:users,id'],
            'client_package_id' => ['nullable', 'integer', 'exists:client_packages,id'],
            'zone' => ['required', 'string', 'max:100'],
            'starts_at' => ['required', 'date'],
            'price' => ['required', 'numeric', 'min:0', 'max:99999999.99'],
            'payment_method' => ['required', Rule::in(PaymentMethod::values())],
            'visit_status' => ['required', Rule::in(VisitStatus::values())],
            'master_comment' => ['nullable', 'string'],
            'deduct_from_package' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'required' => 'Заполните поле «:attribute».',
            'integer' => 'Выберите значение поля «:attribute» из списка.',
            'exists' => 'Выбранное значение поля «:attribute» не найдено.',
            'in' => 'Недопустимое значение поля «:attribute».',
            'date' => 'Укажите корректные дату и время в поле «:attribute».',
            'numeric' => 'Поле «:attribute» должно быть числом.',
            'min' => 'Поле «:attribute» не может быть меньше :min.',
            'max' => 'Слишком большое значение поля «:attribute» (максимум: :max).',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'client_id' => 'Клиент',
            'service_id' => 'Услуга',
            'device_id' => 'Оборудование',
            'master_id' => 'Мастер',
            'client_package_id' => 'Пакет клиента',
            'zone' => 'Зона',
            'starts_at' => 'Начало',
            'price' => 'Цена',
            'payment_method' => 'Метод оплаты',
            'visit_status' => 'Статус визита',
        ];
    }
}
