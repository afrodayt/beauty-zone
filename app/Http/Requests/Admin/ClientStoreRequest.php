<?php

namespace App\Http\Requests\Admin;

use App\Enums\ClientAcquisitionSource;
use App\Enums\ClientCohort;
use App\Enums\ClientStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class ClientStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (! array_key_exists('cohort', $this->all()) && ! array_key_exists('acquisition_source', $this->all()))
            || Gate::allows('manage-client-acquisition');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'full_name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:50'],
            'birth_date' => ['nullable', 'date'],
            'status' => ['required', Rule::in(ClientStatus::values())],
            'notes' => ['nullable', 'string'],
            'contra_pregnancy' => ['nullable', 'boolean'],
            'contra_allergy' => ['nullable', 'boolean'],
            'contra_skin_damage' => ['nullable', 'boolean'],
            'contra_varicose' => ['nullable', 'boolean'],
            'cohort' => ['sometimes', 'nullable', Rule::in(ClientCohort::values())],
            'acquisition_source' => ['sometimes', 'nullable', Rule::in(ClientAcquisitionSource::values())],
        ];
    }
}
