<?php

namespace App\Http\Requests\Admin;

/**
 * Saves the price and the period of an existing promotion. Its item cannot change: switch the promotion
 * off and create another one instead. lock_version is the version the admin started editing from.
 */
class SitePromotionUpdateRequest extends SitePromotionStoreRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...$this->promotionRules(),
            'lock_version' => ['required', 'integer', 'min:1'],
        ];
    }
}
