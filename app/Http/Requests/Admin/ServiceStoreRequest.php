<?php

namespace App\Http\Requests\Admin;

use App\Enums\UserRole;
use App\Models\Service;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ServiceStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === UserRole::ADMIN;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'code' => [
                'required',
                'string',
                'max:50',
                'regex:/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/',
                Rule::unique('services', 'code'),
            ],
            'color' => ['nullable', 'string', 'max:20'],
            'duration_minutes' => ['required', 'integer', 'min:5', 'max:'.Service::MAX_DURATION_MINUTES],
            'base_price' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'is_active' => ['nullable', 'boolean'],
            'required_device_id' => ['nullable', 'integer', Rule::exists('devices', 'id')->whereNull('deleted_at')],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Введите название услуги.',
            'name.max' => 'Название не должно быть длиннее 255 символов.',
            'code.required' => 'Введите или выберите код услуги.',
            'code.max' => 'Код не должен быть длиннее 50 символов.',
            'duration_minutes.required' => 'Укажите длительность услуги.',
            'duration_minutes.integer' => 'Длительность должна быть целым числом минут.',
            'duration_minutes.min' => 'Минимальная длительность: 5 минут.',
            'duration_minutes.max' => 'Максимальная длительность: '.Service::MAX_DURATION_MINUTES.' минут.',
            'base_price.required' => 'Укажите базовую цену визита.',
            'base_price.numeric' => 'Введите цену числом.',
            'base_price.decimal' => 'Цена может содержать не более двух знаков после запятой.',
            'base_price.min' => 'Цена не может быть отрицательной.',
            'base_price.max' => 'Цена превышает допустимую сумму.',
            'code.regex' => 'Код должен начинаться с латинской буквы и содержать только строчные латинские буквы, цифры и дефисы.',
            'code.unique' => 'Услуга с таким кодом уже существует.',
            'required_device_id.integer' => 'Выберите аппарат из списка.',
            'required_device_id.exists' => 'Выбранный аппарат не найден или удалён.',
        ];
    }
}
