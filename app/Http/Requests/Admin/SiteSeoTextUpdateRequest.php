<?php

namespace App\Http\Requests\Admin;

use App\Models\SiteSeoText;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Saves the title and description of one public page. An empty text returns the default one.
 * Texts are plain: markup is stored as typed and escaped wherever it is shown.
 */
class SiteSeoTextUpdateRequest extends FormRequest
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
            // "present": a forgotten field must not silently reset a saved text.
            'title' => ['present', 'nullable', 'string', 'max:'.SiteSeoText::TITLE_MAX],
            'description' => ['present', 'nullable', 'string', 'max:'.SiteSeoText::DESCRIPTION_MAX],
            // 0: nothing has been saved for this page yet.
            'lock_version' => ['required', 'integer', 'min:0'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'title.max' => 'Заголовок — не больше :max символов.',
            'title.*' => 'Проверьте заголовок.',
            'description.max' => 'Описание — не больше :max символов.',
            'description.*' => 'Проверьте описание.',
            'lock_version.*' => 'Обновите страницу и сохраните ещё раз.',
        ];
    }

    protected function prepareForValidation(): void
    {
        $data = [];

        foreach (['title', 'description'] as $field) {
            $value = $this->input($field);
            if (! is_string($value)) {
                continue;
            }

            // One line without invisible characters (zero-width, text direction), so that an empty-looking
            // text counts as empty. The same rules are in seoTextDraft.js.
            $value = preg_replace(['/\p{Cf}+/u', '/[\s\p{Z}\p{Cc}]+/u'], ['', ' '], $value);

            $data[$field] = match (true) {
                // Not valid UTF-8: refused by the "string" rule.
                $value === null => false,
                trim($value) === '' => null,
                default => trim($value),
            };
        }

        $this->merge($data);
    }
}
