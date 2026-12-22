<?php

namespace App\Http\Requests\Site;

use App\Models\ShopProduct;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Format checks for a pickup request. Publication, price and stock are checked afterwards by
 * App\Services\Shop\ReservationRequests, so that a repeated attempt is still recognised.
 *
 * Name and phone follow the order form (SiteInquiryRequest); its helpers are private, hence the copies.
 */
class ShopReservationRequest extends FormRequest
{
    public const QUANTITY_MAX = 99;

    // International number after normalization: "+", country code and 8–15 digits in total.
    private const PHONE_PATTERN = '/^\+[1-9][0-9]{7,14}$/';

    private const FORM_MESSAGE = 'Formulár sa nepodarilo spracovať. Obnovte stránku a skúste to znova.';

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
            'product_id' => ['bail', 'required', 'integer', 'min:1'],
            'expected_price_cents' => ['bail', 'required', 'integer', 'min:0'],
            'expected_title' => ['bail', 'required', 'string', 'max:'.ShopProduct::TITLE_MAX],
            'quantity' => ['bail', 'required', 'integer', 'min:1', 'max:'.self::QUANTITY_MAX],
            'name' => ['bail', 'required', 'string', 'min:2', 'max:100'],
            'phone' => ['bail', 'required', 'string', 'regex:'.self::PHONE_PATTERN],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'idempotency_key.*' => self::FORM_MESSAGE,
            'product_id.*' => self::FORM_MESSAGE,
            'expected_price_cents.*' => self::FORM_MESSAGE,
            'expected_title.*' => self::FORM_MESSAGE,
            'quantity.required' => 'Zadajte počet kusov.',
            'quantity.max' => 'Naraz môžete rezervovať najviac '.self::QUANTITY_MAX.' kusov.',
            'quantity.*' => 'Zadajte počet kusov ako celé číslo, najmenej 1.',
            'name.min' => 'Meno je príliš krátke.',
            'name.max' => 'Meno môže mať najviac 100 znakov.',
            'name.*' => 'Zadajte svoje meno.',
            'phone.required' => 'Zadajte telefónne číslo.',
            'phone.*' => 'Zadajte telefónne číslo s predvoľbou krajiny, napr. +421 912 345 678.',
        ];
    }

    /**
     * @return array{idempotency_key: string, product_id: int, expected_price_cents: int, expected_title: string, quantity: int, name: string, phone: string}
     */
    public function payload(): array
    {
        $data = $this->validated();

        return [
            'idempotency_key' => strtolower($data['idempotency_key']),
            'product_id' => (int) $data['product_id'],
            'expected_price_cents' => (int) $data['expected_price_cents'],
            'expected_title' => $data['expected_title'],
            'quantity' => (int) $data['quantity'],
            'name' => $data['name'],
            'phone' => $data['phone'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'name' => $this->cleanLine($this->input('name')),
            'phone' => $this->normalizePhone($this->input('phone')),
        ]);
    }

    /**
     * One line of text: control and format characters become spaces, runs of spaces collapse.
     */
    private function cleanLine(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }
        $clean = preg_replace('/[\p{Cc}\p{Cf}\p{Z}]+/u', ' ', $value);

        return $clean === null ? $value : trim($clean);
    }

    /**
     * "+421 912 345 678", "00421-912/345.678" and "+421 (0) 912 345 678" all become "+421912345678".
     */
    private function normalizePhone(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }
        $phone = preg_replace(['/\([\s\x{00A0}\x{202F}]*0[\s\x{00A0}\x{202F}]*\)/u', '/[\s\x{00A0}\x{202F}\-().\/]+/u'], '', $value);
        if ($phone === null) {
            return $value;
        }

        return str_starts_with($phone, '00') ? '+'.substr($phone, 2) : $phone;
    }
}
