<?php

namespace App\Http\Requests\Admin;

use App\Enums\VisitStatus;
use Illuminate\Validation\Rule;

/**
 * The visit form opened from a site inquiry: a real booking, so it needs a master and an active status.
 */
class InquiryVisitRequest extends VisitStoreRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            // The client may have been deleted while the draft was open.
            'client_id' => ['required', 'integer', Rule::exists('clients', 'id')->withoutTrashed()],
            'master_id' => ['required', 'integer', 'exists:users,id'],
            'visit_status' => ['required', Rule::in(array_column(VisitStatus::occupying(), 'value'))],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...parent::messages(),
            'visit_status.in' => 'Для записи по заявке выберите статус «Запланирован» или «Пришел».',
        ];
    }
}
