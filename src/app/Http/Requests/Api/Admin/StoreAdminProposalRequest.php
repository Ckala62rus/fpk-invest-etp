<?php

namespace App\Http\Requests\Api\Admin;

use App\Http\Requests\Api\SubmitProposalRequest;

/**
 * Запрос создания КП сотрудником от имени выбранного контрагента.
 */
class StoreAdminProposalRequest extends SubmitProposalRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'participant_id' => ['required', 'integer', 'exists:users,id'],
            ...parent::rules(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'participant_id.required' => 'Выберите контрагента.',
            'participant_id.integer' => 'Контрагент указан неверно.',
            'participant_id.exists' => 'Выбранный контрагент не найден.',
            ...parent::messages(),
        ];
    }
}
