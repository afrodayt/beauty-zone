<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Product photo from the admin's computer: JPEG, PNG or WebP by its content (no SVG, no remote URL).
 */
class ShopPhotoRequest extends FormRequest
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
            'photo' => [
                'bail',
                'required',
                'file',
                'max:5120',
                'extensions:jpg,jpeg,png,webp',
                'mimetypes:image/jpeg,image/png,image/webp',
                'dimensions:min_width=1,min_height=1,max_width=6000,max_height=6000',
            ],
            // photo_id of the photo the admin saw (empty: none), so that a newer one is not replaced unseen.
            'expected_photo' => ['present', 'nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'photo.max' => 'Фото больше 5 МБ. Уменьшите его и загрузите снова.',
            'photo.uploaded' => 'Фото не загрузилось: возможно, оно слишком большое. Попробуйте файл до 5 МБ.',
            'photo.dimensions' => 'Фото не читается или больше 6000 × 6000 пикселей.',
            'photo.*' => 'Выберите фото в формате JPG, PNG или WebP.',
            'expected_photo.*' => 'Обновите страницу и повторите.',
        ];
    }
}
