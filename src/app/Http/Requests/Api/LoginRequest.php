<?php

namespace App\Http\Requests\Api;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Запрос входа участника ЭТП (электронной торговой площадки) по ИНН и паролю.
 */
class LoginRequest extends FormRequest
{
    /**
     * Вход доступен без предварительной авторизации.
     *
     * @return bool
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Правила проверки учётных данных входа.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'identifier' => ['required_without:inn', 'string', 'max:64'],
            'inn' => ['sometimes', 'string', 'max:12'],
            'password' => ['required', 'string'],
        ];
    }

    /**
     * Русские сообщения об ошибках валидации для фронтенда.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'identifier.required' => 'Укажите ИНН или логин.',
            'identifier.string' => 'ИНН или логин должен быть строкой.',
            'identifier.max' => 'ИНН или логин не должен превышать :max символов.',
            'password.required' => 'Поле пароля обязательно для заполнения.',
            'password.string' => 'Пароль должен быть строкой.',
        ];
    }
}
