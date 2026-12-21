<?php

namespace App\Http\Requests\Admin;

use App\Services\Site\ServiceCatalog;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * New public price item. The amount is entered in euros ("45", "45,50" or "45.50")
 * and converted to integer cents without floating point.
 */
class SitePriceStoreRequest extends FormRequest
{
    public const SORT_ORDER_MAX = 99_999;

    private const PRICE_PATTERN = '/^\d{1,6}(?:[.,]\d{1,2})?$/';

    // "1 200,50": spaces (also non-breaking) only as thousands separators, so "45 50" stays invalid.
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
            'service_id' => ['required', 'string', Rule::in($this->serviceIds())],
            ...$this->itemRules(),
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:'.self::SORT_ORDER_MAX],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'service_id' => 'услуга',
            'label' => 'название позиции',
            'price' => 'цена',
            'is_hidden' => 'показ на сайте',
            'sort_order' => 'порядок',
            'lock_version' => 'версия',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'service_id.required' => 'Выберите услугу.',
            'service_id.*' => 'Выберите услугу из списка.',
            'label.required' => 'Укажите название позиции.',
            'label.max' => 'Название позиции — не больше :max символов.',
            'label.*' => 'Укажите название позиции.',
            'price.required' => 'Укажите цену.',
            'price.*' => 'Укажите цену в евро: например 45 или 45,50 (не больше 999 999,99).',
            'is_hidden.*' => 'Отметьте, показывать ли позицию на сайте.',
            'sort_order.required' => 'Укажите порядок.',
            'sort_order.*' => 'Порядок — целое число от 0 до '.self::SORT_ORDER_MAX.'.',
            'lock_version.*' => 'Обновите страницу и сохраните ещё раз.',
        ];
    }

    public function priceCents(): int
    {
        return self::toCents((string) $this->validated('price'));
    }

    /**
     * "45" → 4500, "45,5" → 4550, "45.05" → 4505. Expects a value that passed PRICE_PATTERN.
     */
    public static function toCents(string $price): int
    {
        [$euros, $fraction] = array_pad(preg_split('/[.,]/', $price), 2, '');

        return (int) $euros * 100 + (int) str_pad($fraction, 2, '0');
    }

    /**
     * Rules shared with the update request.
     *
     * @return array<string, mixed>
     */
    protected function itemRules(): array
    {
        return [
            'label' => ['required', 'string', 'max:'.ServiceCatalog::TEXT_MAX],
            'price' => ['required', 'regex:'.self::PRICE_PATTERN],
            'is_hidden' => ['required', 'boolean'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $data = [];

        if (is_string($this->input('label'))) {
            $data['label'] = trim($this->input('label'));
        }

        $price = $this->input('price');
        if (is_string($price)) {
            $price = (string) preg_replace('/^[\s\x{00A0}\x{202F}]+|[\s\x{00A0}\x{202F}]+$/u', '', $price);
            $data['price'] = preg_match(self::GROUPED_PATTERN, $price) === 1
                ? preg_replace('/[ \x{00A0}\x{202F}]/u', '', $price)
                : $price;
        } elseif (is_int($price)) {
            $data['price'] = (string) $price;
        }

        $this->merge($data);
    }

    /**
     * @return list<string>
     */
    private function serviceIds(): array
    {
        return array_column(app(ServiceCatalog::class)->publicCatalog()['services'], 'id');
    }
}
