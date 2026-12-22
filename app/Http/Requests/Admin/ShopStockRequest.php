<?php

namespace App\Http\Requests\Admin;

use App\Models\ShopProduct;
use App\Services\Shop\ProductStock;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * "sale": minus quantity, "restock": plus quantity, "count": the stock is exactly quantity.
 */
class ShopStockRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // One per change, kept by the browser until the result is known.
            'idempotency_key' => ['bail', 'required', 'string', 'uuid'],
            'operation' => ['required', 'string', Rule::in([ProductStock::SALE, ProductStock::RESTOCK, ProductStock::COUNT])],
            'quantity' => [
                'required',
                'integer',
                $this->input('operation') === ProductStock::COUNT ? 'min:0' : 'min:1',
                'max:'.ShopProduct::STOCK_MAX,
            ],
            'lock_version' => ['required', 'integer', 'min:1'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'idempotency_key.*' => 'Обновите страницу и повторите.',
            'operation.*' => 'Выберите действие.',
            'quantity.*' => 'Укажите количество целым числом (не больше '.ShopProduct::STOCK_MAX.').',
            'lock_version.*' => 'Обновите страницу и повторите.',
        ];
    }
}
