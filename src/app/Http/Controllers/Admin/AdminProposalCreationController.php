<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Proposal\SubmitProposalAction;
use App\DTOs\SubmitProposalDTO;
use App\Enums\UserStatus;
use App\Exceptions\DomainException;
use App\Http\Controllers\ApiController;
use App\Http\Requests\Api\Admin\StoreAdminProposalRequest;
use App\Http\Resources\ProposalResource;
use App\Models\Procedure;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Создание КП сотрудником от имени выбранного контрагента.
 */
class AdminProposalCreationController extends ApiController
{
    /**
     * @throws AccessDeniedHttpException|DomainException
     */
    public function store(
        StoreAdminProposalRequest $request,
        Procedure $procedure,
        SubmitProposalAction $action,
    ): JsonResponse {
        /** @var User $actor */
        $actor = $request->user();
        $this->assertCanCreate($actor, $procedure);

        /** @var User $participant */
        $participant = User::query()->findOrFail((int) $request->validated('participant_id'));
        if ($participant->status !== UserStatus::Active || ! $participant->hasRole('participant')) {
            throw new DomainException(
                message: 'Выберите активного контрагента с ролью участника.',
                statusCode: 422,
            );
        }

        $proposal = $action->execute(
            SubmitProposalDTO::fromRequest($procedure, $participant, $request, $actor),
        );

        return $this->created(
            new ProposalResource($proposal),
            'Коммерческое предложение создано от имени контрагента.',
        );
    }

    /**
     * @throws AccessDeniedHttpException
     */
    private function assertCanCreate(User $actor, Procedure $procedure): void
    {
        if ($actor->hasRole('super_admin')) {
            return;
        }

        if ($actor->hasRole('trade_admin') && (int) $procedure->responsible_user_id === (int) $actor->id) {
            return;
        }

        throw new AccessDeniedHttpException('Недостаточно прав для создания КП в этой процедуре.');
    }
}
