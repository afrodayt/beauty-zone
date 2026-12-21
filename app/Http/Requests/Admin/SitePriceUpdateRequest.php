<?php

namespace App\Http\Requests\Admin;

/**
 * Saves an existing price item. The service, the public id and the position cannot change here
 * (the order is saved by SitePriceReorderRequest).
 * lock_version is the version the admin started editing from.
 */
class SitePriceUpdateRequest extends SitePriceStoreRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...$this->itemRules(),
            'lock_version' => ['required', 'integer', 'min:1'],
        ];
    }
}
