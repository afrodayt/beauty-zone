<?php

namespace App\Http\Requests\Admin;

use App\Enums\PackageStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A sold package keeps its client, template, procedures and amount: the balance changes only through visits.
 */
class ClientPackageUpdateRequest extends FormRequest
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
            'revision' => ['required', 'string', 'size:64'],
            'expires_at' => ['present', 'nullable', 'date'],
            'status' => ['required', Rule::in([PackageStatus::ACTIVE->value, PackageStatus::CANCELED->value])],
            'client_id' => ['prohibited'],
            'package_template_id' => ['prohibited'],
            'name' => ['prohibited'],
            'total_procedures' => ['prohibited'],
            'remaining_procedures' => ['prohibited'],
            'purchased_amount' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'prohibited' => 'У назначенного пакета можно изменить только срок действия и отмену.',
            'revision.*' => 'Обновите список пакетов и повторите изменение.',
            'expires_at.*' => 'Укажите корректный срок действия.',
            'status.*' => 'Недопустимый статус пакета.',
        ];
    }
}
