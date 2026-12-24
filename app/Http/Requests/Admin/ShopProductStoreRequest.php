<?php

namespace App\Http\Requests\Admin;

use App\Models\ShopProduct;

/**
 * New product. The price field works as in the public price list ("45", "45,50", "1 200,50"):
 * its rule, clean-up and priceCents() are inherited.
 */
class ShopProductStoreRequest extends SitePriceStoreRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...$this->productRules(),
            'stock_quantity' => ['required', 'integer', 'min:0', 'max:'.ShopProduct::STOCK_MAX],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'title.max' => 'Название — не больше :max символов.',
            'title.*' => 'Укажите название товара.',
            'description.*' => 'Описание — не больше '.ShopProduct::DESCRIPTION_MAX.' символов.',
            'price.required' => 'Укажите цену.',
            'price.*' => 'Укажите цену в евро: например 45 или 45,50 (не больше 999 999,99).',
            'stock_quantity.*' => 'Укажите остаток целым числом от 0 до '.ShopProduct::STOCK_MAX.'.',
            'is_published.*' => 'Отметьте, показывать ли товар на сайте.',
            'lock_version.*' => 'Обновите страницу и сохраните ещё раз.',
        ];
    }

    /**
     * @return array{title: string, description: ?string, price_cents: int, is_published: bool}
     */
    public function productValues(): array
    {
        return [
            'title' => $this->validated('title'),
            'description' => $this->validated('description'),
            'price_cents' => $this->priceCents(),
            'is_published' => $this->boolean('is_published'),
        ];
    }

    /**
     * Rules shared with the update request.
     *
     * @return array<string, mixed>
     */
    protected function productRules(): array
    {
        return [
            'title' => ['required', 'string', 'max:'.ShopProduct::TITLE_MAX],
            'description' => ['nullable', 'string', 'max:'.ShopProduct::DESCRIPTION_MAX],
            'price' => $this->itemRules()['price'],
            'is_published' => ['required', 'boolean'],
        ];
    }
}
