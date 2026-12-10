<?php

namespace App\Http\Controllers\Auth;

use App\Actions\Auth\ResendEmailVerificationAction;
use App\Http\Controllers\ApiController;
use App\Http\Requests\Api\ResendEmailVerificationRequest;
use Illuminate\Http\JsonResponse;

/**
 * Контроллер повторной отправки ссылки подтверждения email.
 */
class ResendEmailVerificationController extends ApiController
{
    /**
     * Отправляет новую временную ссылку, не раскрывая существование или статус email.
     *
     * @param ResendEmailVerificationRequest $request Проверенный публичный запрос с email
     * @param ResendEmailVerificationAction $action Действие повторной отправки письма
     * @return JsonResponse Единый нейтральный JSON-ответ
     */
    public function __invoke(
        ResendEmailVerificationRequest $request,
        ResendEmailVerificationAction $action,
    ): JsonResponse {
        $data = $request->validated();

        $action->execute($data['email']);

        return $this->success(null, 'Если адрес ожидает подтверждения, письмо отправлено.');
    }
}
