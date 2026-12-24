<?php

namespace App\Http\Requests\Admin;

use App\Services\Site\ServiceCatalog;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Saves the public texts of one service. An empty text returns the default one from the config.
 * Texts are plain: markup is stored as typed and escaped wherever it is shown.
 */
class SiteServiceContentUpdateRequest extends FormRequest
{
    public const DESCRIPTION_MAX = 5000;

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
            // "present": a forgotten field must not silently reset a saved text.
            'summary' => ['present', 'nullable', 'string', 'max:'.ServiceCatalog::TEXT_MAX],
            'description' => ['present', 'nullable', 'string', 'max:'.self::DESCRIPTION_MAX],
            // 0: nothing has been saved for this service yet.
            'lock_version' => ['required', 'integer', 'min:0'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'summary.max' => 'Краткий текст — не больше :max символов.',
            'summary.*' => 'Проверьте краткий текст.',
            'description.max' => 'Полный текст — не больше :max символов.',
            'description.*' => 'Проверьте полный текст.',
            'lock_version.*' => 'Обновите страницу и сохраните ещё раз.',
        ];
    }

    protected function prepareForValidation(): void
    {
        $data = [];

        foreach (['summary', 'description'] as $field) {
            $value = $this->input($field);
            if (! is_string($value)) {
                continue;
            }

            $value = str_replace(["\r\n", "\r"], "\n", $value);
            // Control characters other than tab and line feed.
            $value = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);
            $value = $field === 'summary'
                // One line: it is also the page's meta description.
                ? (string) preg_replace('/[ \t\n]+/', ' ', $value)
                // One blank line between paragraphs, no spaces at line ends.
                : (string) preg_replace(['/[ \t]+$/m', '/\n{3,}/'], ['', "\n\n"], $value);
            $value = trim($value);

            $data[$field] = $value === '' ? null : $value;
        }

        $this->merge($data);
    }
}
