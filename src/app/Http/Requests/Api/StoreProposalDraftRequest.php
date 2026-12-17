<?php

namespace App\Http\Requests\Api;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreProposalDraftRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'contract_form_agreed' => ['sometimes', 'boolean'],
            'field_values' => ['sometimes', 'array'],
            'field_values.*.procedure_custom_field_id' => ['required', 'integer', 'min:1'],
            'field_values.*.value' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ];
    }
}
