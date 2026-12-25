<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class PackageTemplateStoreRequest extends FormRequest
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
            'name' => ['required', 'string', 'max:255'],
            'service_id' => ['nullable', 'integer', 'exists:services,id'],
            'procedure_count' => ['required', 'integer', 'min:1'],
            'price' => ['required', 'numeric', 'min:0', 'max:99999999.99'],
            'duration_days' => ['required', 'integer', 'min:1', 'max:3650'],
            'description' => ['nullable', 'string'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.*' => 'Укажите название шаблона (до 255 символов).',
            'service_id.*' => 'Выберите услугу из списка.',
            'procedure_count.*' => 'Количество процедур должно быть целым числом от 1.',
            'price.*' => 'Укажите цену от 0 до 99999999.99 EUR.',
            'duration_days.*' => 'Длительность должна быть от 1 до 3650 дней.',
            'revision.*' => 'Обновите список шаблонов и повторите изменение.',
        ];
    }
}
