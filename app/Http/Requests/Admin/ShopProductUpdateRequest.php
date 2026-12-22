<?php

namespace App\Http\Requests\Admin;

/**
 * Saves an existing product. The stock is not part of it (ShopStockRequest).
 * lock_version is the version the admin started editing from.
 */
class ShopProductUpdateRequest extends ShopProductStoreRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...$this->productRules(),
            'lock_version' => ['required', 'integer', 'min:1'],
        ];
    }
}
