<?php

namespace App\Http\Requests\Admin;

class PaymentUpdateRequest extends PaymentStoreRequest
{
    public function rules(): array
    {
        return array_diff_key(parent::rules(), ['idempotency_key' => true]);
    }
}
