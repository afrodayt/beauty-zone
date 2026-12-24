<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class MasterScheduleUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage-user-accounts') ?? false;
    }

    public function rules(): array
    {
        $time = ['nullable', 'string', 'regex:/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/'];

        return [
            'weekly_schedule' => ['present', 'nullable', 'array', 'list', 'size:7'],
            'weekly_schedule.*' => ['nullable', 'array:start,end'],
            'weekly_schedule.*.start' => $time,
            'weekly_schedule.*.end' => $time,
            'exceptions' => ['present', 'array', 'list', 'max:100'],
            'exceptions.*' => ['required', 'array:from,to,type,start,end'],
            'exceptions.*.from' => ['required', 'date_format:Y-m-d'],
            'exceptions.*.to' => ['required', 'date_format:Y-m-d'],
            'exceptions.*.type' => ['required', Rule::in(['closed', 'hours'])],
            'exceptions.*.start' => $time,
            'exceptions.*.end' => $time,
            'schedule_version' => ['required', 'integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return [
            'weekly_schedule.size' => 'Укажите семь дней недели.',
            'weekly_schedule.*.start.regex' => 'Введите время в формате ЧЧ:ММ (00:00–23:59).',
            'weekly_schedule.*.end.regex' => 'Введите время в формате ЧЧ:ММ (00:00–23:59).',
            'exceptions.*.from.date_format' => 'Укажите корректную дату начала исключения.',
            'exceptions.*.to.date_format' => 'Укажите корректную дату окончания исключения.',
            'exceptions.*.start.regex' => 'Введите время в формате ЧЧ:ММ (00:00–23:59).',
            'exceptions.*.end.regex' => 'Введите время в формате ЧЧ:ММ (00:00–23:59).',
            'schedule_version.required' => 'Откройте актуальный график мастера.',
        ];
    }
}
