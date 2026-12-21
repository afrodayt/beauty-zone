<?php

namespace App\Http\Requests\Admin;

use App\Services\Site\ServiceCatalog;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * New order of every item of one service (hidden ones included), saved at once.
 *
 * - ids: the item ids in the new order.
 * - expected_ids: the order the admin started from. The save is refused (409) when the service's
 *   items or their order changed meanwhile, so a concurrent reorder or a new item is never lost.
 */
class SitePriceReorderRequest extends FormRequest
{
    public const ITEMS_MAX = 500;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $id = ['required', 'string', 'max:'.ServiceCatalog::ID_MAX, 'distinct:strict'];

        return [
            'service_id' => ['required', 'string', Rule::in($this->serviceIds())],
            'ids' => ['required', 'array', 'list', 'max:'.self::ITEMS_MAX],
            'ids.*' => $id,
            'expected_ids' => ['required', 'array', 'list', 'max:'.self::ITEMS_MAX],
            'expected_ids.*' => $id,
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
            'ids.*.distinct' => 'Позиция указана в порядке дважды.',
            'expected_ids.*.distinct' => 'Позиция указана в порядке дважды.',
            'ids.*' => 'Обновите страницу и переместите позицию ещё раз.',
            'expected_ids.*' => 'Обновите страницу и переместите позицию ещё раз.',
        ];
    }

    /**
     * The new order must hold exactly the items the admin started from: nothing added, dropped or repeated.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $ids = $this->input('ids');
                $expected = $this->input('expected_ids');
                sort($ids, SORT_STRING);
                sort($expected, SORT_STRING);

                if ($ids !== $expected) {
                    $validator->errors()->add('ids', 'Новый порядок не совпадает со списком позиций. Обновите страницу.');
                }
            },
        ];
    }

    /**
     * @return list<string>
     */
    public function ids(): array
    {
        return $this->validated('ids');
    }

    /**
     * @return list<string>
     */
    public function expectedIds(): array
    {
        return $this->validated('expected_ids');
    }

    /**
     * @return list<string>
     */
    private function serviceIds(): array
    {
        return array_column(app(ServiceCatalog::class)->publicCatalog()['services'], 'id');
    }
}
