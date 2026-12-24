<?php

namespace App\Http\Requests\Admin;

class PackageTemplateUpdateRequest extends PackageTemplateStoreRequest
{
    public function rules(): array
    {
        return [...parent::rules(), 'revision' => ['required', 'string', 'size:64']];
    }
}
