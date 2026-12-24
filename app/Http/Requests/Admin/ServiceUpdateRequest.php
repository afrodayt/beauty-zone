<?php

namespace App\Http\Requests\Admin;

use Illuminate\Validation\Rule;

class ServiceUpdateRequest extends ServiceStoreRequest
{
    public function messages(): array
    {
        return [
            ...parent::messages(),
            'code.in' => 'Код услуги нельзя изменить после создания.',
            'revision.required' => 'Откройте актуальную версию услуги перед сохранением.',
            'revision.regex' => 'Не удалось определить версию услуги. Откройте её заново.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = parent::rules();
        $serviceId = $this->route('service')?->id;

        $rules['code'] = [
            'required',
            'string',
            'max:50',
            Rule::unique('services', 'code')->ignore($serviceId),
            Rule::in([$this->route('service')?->code]),
        ];

        // Require an explicit revision of the form's original operational fields, on both PUT and PATCH.
        $rules['revision'] = ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'];

        // Changed only by PATCH services/{service}/required-device: a full save of a stale form must not undo it.
        unset($rules['required_device_id']);

        return $rules;
    }
}
