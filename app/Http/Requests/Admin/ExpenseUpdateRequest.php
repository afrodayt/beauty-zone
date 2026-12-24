<?php

namespace App\Http\Requests\Admin;

class ExpenseUpdateRequest extends ExpenseStoreRequest
{
    public function rules(): array
    {
        return array_diff_key(parent::rules(), ['idempotency_key' => true]);
    }
}
