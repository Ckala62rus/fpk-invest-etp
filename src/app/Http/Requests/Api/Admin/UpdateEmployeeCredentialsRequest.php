<?php

namespace App\Http\Requests\Api\Admin;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Обновление логина и email внутреннего сотрудника ЭТП.
 */
class UpdateEmployeeCredentialsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'login' => strtolower(trim((string) $this->input('login'))),
            'email' => strtolower(trim((string) $this->input('email'))),
        ]);
    }

    public function rules(): array
    {
        /** @var User|int|string|null $employee */
        $employee = $this->route('employee');
        $employeeId = $employee instanceof User ? $employee->id : $employee;

        return [
            'login' => [
                'required',
                'string',
                'min:3',
                'max:64',
                'regex:/^[A-Za-z][A-Za-z0-9._-]*$/',
                Rule::unique('users', 'login')->ignore($employeeId),
            ],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($employeeId)],
            'account_type' => ['prohibited'],
            'roles' => ['prohibited'],
            'password' => ['prohibited'],
            'status' => ['prohibited'],
        ];
    }
}
