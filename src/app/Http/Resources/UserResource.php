<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Ресурс пользователя ЭТП (электронной торговой площадки) для собственных данных.
 *
 * @mixin \App\Models\User
 */
class UserResource extends JsonResource
{
    /**
     * Преобразует пользователя в безопасный API-формат.
     *
     * @param Request $request Текущий HTTP-запрос
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'inn' => $this->inn,
            'login' => $this->login,
            'account_type' => $this->account_type,
            'email' => $this->email,
            'status' => $this->status->value,
            'email_verified_at' => $this->email_verified_at?->toIso8601String(),
            'approved_at' => $this->approved_at?->toIso8601String(),
            'blocked_until' => $this->blocked_until?->toIso8601String(),
            'block_reason' => $this->block_reason,
            // Служебное поле доступно только главным администраторам и администраторам торгов.
            'admin_notes' => $this->when(
                $request->user()?->hasAnyRole(['super_admin', 'trade_admin']) ?? false,
                $this->admin_notes,
            ),
            'deleted_at' => $this->deleted_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'roles' => $this->whenLoaded('roles', fn () => $this->getRoleNames()->values()),
            'profile' => $this->whenLoaded(
                'profile',
                fn () => $this->profile === null ? null : new UserProfileResource($this->profile),
            ),
        ];
    }
}
