<?php

namespace App\Http\Requests\Admin;

use App\Enums\UserRole;
use Illuminate\Foundation\Http\FormRequest;

class ServiceRequiredDeviceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === UserRole::ADMIN;
    }

    /**
     * Whether the device exists and is not deleted is checked under its lock (RequiredDeviceService).
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['required_device_id' => ['present', 'nullable', 'integer']];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'required_device_id.present' => 'Укажите аппарат или «Не требуется».',
            'required_device_id.integer' => 'Выберите аппарат из списка.',
        ];
    }
}
