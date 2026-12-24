<?php

namespace App\Http\Requests\Admin;

class ClientUpdateRequest extends ClientStoreRequest
{
    public function rules(): array
    {
        return [...parent::rules(), 'revision' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/']];
    }
}
