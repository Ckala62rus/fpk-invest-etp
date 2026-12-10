<?php

namespace App\Actions\Auth;

use App\Enums\UserStatus;
use App\Mail\VerifyEmailMail;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

/**
 * Повторно отправляет ссылку подтверждения только пользователю,
 * который ещё ожидает подтверждения основного email.
 */
class ResendEmailVerificationAction
{
    /**
     * Не раскрывает существование учётной записи и не меняет её состояние.
     *
     * @param string $email Email из проверенного публичного запроса
     * @return void
     */
    public function execute(string $email): void
    {
        /** @var User|null $user */
        $user = User::query()->where('email', $email)->first();

        if ($user === null
            || $user->email_verified_at !== null
            || $user->status !== UserStatus::PendingEmail) {
            return;
        }

        Mail::to($user->email)->send(new VerifyEmailMail($user));
    }
}
