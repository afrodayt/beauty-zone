<?php

namespace App\Http\Requests\Site;

use App\Services\Site\ServiceCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Format checks for the public order form. Everything that depends on the catalog or on today's
 * date (availability, current amount, date range) is checked afterwards by
 * App\Services\Site\SiteInquiryService, so that a repeated attempt is still recognised.
 */
class SiteInquiryRequest extends FormRequest
{
    // The salon's local date decides what "today" is for the preferred date.
    public const TIMEZONE = 'Europe/Bratislava';

    public const COMMENT_MAX = 1000;

    // International number after normalization: "+", country code and 8–15 digits in total.
    private const PHONE_PATTERN = '/^\+[1-9][0-9]{7,14}$/';

    private const PHONE_MESSAGE = 'Zadajte telefónne číslo s predvoľbou krajiny, napr. +421 912 345 678.';

    private const FORM_MESSAGE = 'Formulár sa nepodarilo spracovať. Obnovte stránku a skúste to znova.';

    public function authorize(): bool
    {
        return true;
    }

    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::today(self::TIMEZONE);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'idempotency_key' => ['bail', 'required', 'string', 'uuid'],
            'service_id' => ['bail', 'required', 'string', 'max:'.ServiceCatalog::ID_MAX],
            'price_id' => ['bail', 'nullable', 'string', 'max:'.ServiceCatalog::ID_MAX],
            'expected_price_cents' => ['bail', 'nullable', 'integer', 'min:0'],
            // The label the visitor saw. Optional only for pages opened before this field existed.
            'expected_price_label' => ['bail', 'nullable', 'string', 'max:'.ServiceCatalog::TEXT_MAX],
            'name' => ['bail', 'required', 'string', 'min:2', 'max:100'],
            'phone' => ['bail', 'required', 'string', 'regex:'.self::PHONE_PATTERN],
            'preferred_date' => ['bail', 'nullable', 'string', 'date_format:Y-m-d'],
            'comment' => ['bail', 'nullable', 'string', 'max:'.self::COMMENT_MAX],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'idempotency_key.*' => self::FORM_MESSAGE,
            'expected_price_cents.*' => self::FORM_MESSAGE,
            'expected_price_label.*' => self::FORM_MESSAGE,
            'service_id.required' => 'Vyberte službu.',
            'service_id.*' => 'Vybraná služba nie je dostupná. Vyberte inú službu.',
            'price_id.*' => 'Vybraná položka cenníka už nie je dostupná. Vyberte inú položku alebo pokračujte bez nej.',
            'name.required' => 'Zadajte svoje meno.',
            'name.min' => 'Meno je príliš krátke.',
            'name.max' => 'Meno môže mať najviac 100 znakov.',
            'name.*' => 'Zadajte svoje meno.',
            'phone.required' => 'Zadajte telefónne číslo.',
            'phone.*' => self::PHONE_MESSAGE,
            'preferred_date.*' => 'Zadajte platný dátum.',
            'comment.max' => 'Poznámka môže mať najviac '.self::COMMENT_MAX.' znakov.',
            'comment.*' => 'Poznámka nie je platná.',
        ];
    }

    /**
     * Validated data in the shape SiteInquiryService expects.
     *
     * @return array{idempotency_key: string, service_id: string, price_id: ?string, expected_price_cents: ?int, expected_price_label: ?string, name: string, phone: string, preferred_date: ?string, comment: ?string}
     */
    public function payload(): array
    {
        $data = $this->validated();
        $priceId = $data['price_id'] ?? null;
        $expected = $data['expected_price_cents'] ?? null;

        return [
            'idempotency_key' => strtolower($data['idempotency_key']),
            'service_id' => $data['service_id'],
            'price_id' => $priceId,
            'expected_price_cents' => $priceId !== null && $expected !== null ? (int) $expected : null,
            'expected_price_label' => $priceId !== null ? ($data['expected_price_label'] ?? null) : null,
            'name' => $data['name'],
            'phone' => $data['phone'],
            'preferred_date' => $data['preferred_date'] ?? null,
            'comment' => $data['comment'] ?? null,
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'price_id' => $this->blankToNull($this->input('price_id')),
            'expected_price_cents' => $this->blankToNull($this->input('expected_price_cents')),
            'expected_price_label' => $this->blankToNull($this->input('expected_price_label')),
            'name' => $this->cleanLine($this->input('name')),
            'phone' => $this->normalizePhone($this->input('phone')),
            'preferred_date' => $this->blankToNull($this->input('preferred_date')),
            'comment' => $this->cleanText($this->input('comment')),
        ]);
    }

    private function blankToNull(mixed $value): mixed
    {
        return is_string($value) && trim($value) === '' ? null : $value;
    }

    /**
     * One line of text: control and format characters become spaces, runs of spaces collapse.
     */
    private function cleanLine(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }
        $clean = preg_replace(['/[\p{Cc}\p{Cf}\p{Z}]+/u'], ' ', $value);

        return $clean === null ? $value : trim($clean);
    }

    /**
     * Multi-line text: unified line breaks, other control characters dropped, blank becomes null.
     */
    private function cleanText(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }
        $clean = preg_replace(['/\r\n?/', '/[^\P{Cc}\n\t]/u'], ["\n", ''], $value);
        if ($clean === null) {
            return $value;
        }
        $clean = trim($clean);

        return $clean === '' ? null : $clean;
    }

    /**
     * "+421 912 345 678", "00421-912/345.678", "(+421) 912 345 678" and "+421 (0) 912 345 678"
     * all become "+421912345678". The "(0)" is the national trunk prefix, not part of the number.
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
        if (str_starts_with($phone, '00')) {
            $phone = '+'.substr($phone, 2);
        }

        return $phone;
    }
}
