<?php

namespace App\Http\Requests\Admin;

/**
 * Saves an existing price item. The service and the public id cannot change.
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
            'sort_order' => ['required', 'integer', 'min:0', 'max:'.self::SORT_ORDER_MAX],
            'lock_version' => ['required', 'integer', 'min:1'],
        ];
    }
}
