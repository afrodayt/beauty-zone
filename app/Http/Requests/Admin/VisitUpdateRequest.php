<?php

namespace App\Http\Requests\Admin;

class VisitUpdateRequest extends VisitStoreRequest
{
    /**
     * Without a revision (an older client) the visit can be edited, but its package deduction cannot be changed.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [...parent::rules(), 'revision' => ['sometimes', 'string', 'regex:/\A[a-f0-9]{64}\z/']];
    }
}
