<?php

namespace App\Http\Requests\Admin;

use App\Services\Site\ServiceCatalog;
use Illuminate\Foundation\Http\FormRequest;

/**
 * New promotion of an existing price item. Only the promotion price is entered (in euros, the same
 * formats as in the price editor: "45", "45,50", "1 200,50"); the regular price is the item's own.
 * expected_regular_price_cents is the regular price the admin saw while setting the discount: if it has
 * changed since, nothing is saved. idempotency_key is one per "create" attempt.
 *
 * Format checks only. What depends on today, on the item and on other promotions (promotion price below
 * the regular one, start not in the past, one open promotion per item) is checked by
 * App\Services\Admin\SitePromotionService against the locked item.
 */
class SitePromotionStoreRequest extends FormRequest
{
    // Same formats as SitePriceStoreRequest (amounts up to 999 999,99 €).
    private const PRICE_PATTERN = '/^\d{1,6}(?:[.,]\d{1,2})?$/';

    private const GROUPED_PATTERN = '/^\d{1,3}(?:[ \x{00A0}\x{202F}]\d{3})+(?:[.,]\d{1,2})?$/u';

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
            'idempotency_key' => ['bail', 'required', 'string', 'uuid'],
            'price_id' => ['bail', 'required', 'string', 'max:'.ServiceCatalog::ID_MAX],
            ...$this->promotionRules(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'price_id.*' => 'Выберите позицию прайса.',
            'promo_price.required' => 'Укажите акционную цену.',
            'promo_price.*' => 'Укажите акционную цену в евро: например 39 или 39,90.',
            'starts_on.required' => 'Укажите дату начала.',
            'starts_on.*' => 'Укажите дату начала в формате ГГГГ-ММ-ДД.',
            'ends_on.required' => 'Укажите дату окончания.',
            'ends_on.after_or_equal' => 'Окончание не может быть раньше начала.',
            'ends_on.*' => 'Укажите дату окончания в формате ГГГГ-ММ-ДД.',
            'lock_version.*' => 'Обновите страницу и сохраните ещё раз.',
            'idempotency_key.*' => 'Обновите страницу и сохраните ещё раз.',
            'expected_regular_price_cents.*' => 'Обновите страницу и сохраните ещё раз.',
        ];
    }

    /**
     * @return array{promo_price_cents: int, expected_regular_price_cents: int, starts_on: string, ends_on: string}
     */
    public function promotion(): array
    {
        return [
            'promo_price_cents' => SitePriceStoreRequest::toCents((string) $this->validated('promo_price')),
            'expected_regular_price_cents' => (int) $this->validated('expected_regular_price_cents'),
            'starts_on' => (string) $this->validated('starts_on'),
            'ends_on' => (string) $this->validated('ends_on'),
        ];
    }

    /**
     * Rules shared with the update request.
     *
     * @return array<string, mixed>
     */
    protected function promotionRules(): array
    {
        return [
            'promo_price' => ['bail', 'required', 'string', 'regex:'.self::PRICE_PATTERN],
            'expected_regular_price_cents' => ['bail', 'required', 'integer', 'min:0'],
            'starts_on' => ['bail', 'required', 'string', 'date_format:Y-m-d'],
            'ends_on' => ['bail', 'required', 'string', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $price = $this->input('promo_price');

        if (is_string($price)) {
            $price = (string) preg_replace('/^[\s\x{00A0}\x{202F}]+|[\s\x{00A0}\x{202F}]+$/u', '', $price);
            $this->merge([
                'promo_price' => preg_match(self::GROUPED_PATTERN, $price) === 1
                    ? preg_replace('/[ \x{00A0}\x{202F}]/u', '', $price)
                    : $price,
            ]);
        } elseif (is_int($price)) {
            $this->merge(['promo_price' => (string) $price]);
        }
    }
}
