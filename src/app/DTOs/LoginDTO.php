<?php

namespace App\DTOs;

/**
 * DTO для входа в электронно-торговую площадку
 *
 * Получение логинаа ИНН и пароля
 */
readonly class LoginDTO
{
    public function __construct(
        public string  $identifier,
        public ?string $password = null,
    ) {}

    public static function fromArray(array $data): self
    {
        return new self(
            identifier: $data['identifier'] ?? $data['inn'] ?? '',
            password: $data['password'] ?? null,
        );
    }

    public function toArray(): array
    {
        return [
            'identifier' => $this->identifier,
            'password' => $this->password,
        ];
    }
}
