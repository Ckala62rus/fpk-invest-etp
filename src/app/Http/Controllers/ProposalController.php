<?php

namespace App\Http\Controllers;

use App\Actions\Proposal\CreateOrResumeProposalDraftAction;
use App\Actions\Proposal\SubmitProposalAction;
use App\DTOs\SubmitProposalDTO;
use App\Exceptions\DomainException;
use App\Http\Requests\Api\SubmitProposalRequest;
use App\Http\Resources\ProposalResource;
use App\Models\Procedure;
use App\Models\Proposal;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Подача коммерческих предложений (КП) участником ЭТП.
 *
 * Фаза 6.1: POST /api/procedures/{procedure}/proposals.
 */
class ProposalController extends ApiController
{
    /**
     * Список своих коммерческих предложений участника.
     *
     * @return JsonResponse
     */
    public function index(): JsonResponse
    {
        /** @var User $user */
        $user = auth()->user();

        $proposals = Proposal::query()
            ->where('user_id', $user->id)
            ->with(['procedure', 'admissionDecision'])
            ->orderByDesc('id')
            ->get();

        return $this->success(
            ProposalResource::collection($proposals)->resolve(),
            'Ваши коммерческие предложения.',
        );
    }

    /**
     * Создаёт или возвращает единственный черновик КП участника по процедуре.
     */
    public function store(
        Procedure $procedure,
        CreateOrResumeProposalDraftAction $action,
    ): JsonResponse {
        /** @var User $participant */
        $participant = auth()->user();

        $proposal = $action->execute($procedure, $participant);

        return $this->success(
            new ProposalResource($proposal->load('fieldValues.customField')),
            $proposal->wasRecentlyCreated
                ? 'Черновик коммерческого предложения создан.'
                : 'Черновик коммерческого предложения восстановлен.',
        );
    }

    /**
     * Окончательно подаёт свой черновик коммерческого предложения.
     *
     * @throws AccessDeniedHttpException|DomainException
     */
    public function submit(
        SubmitProposalRequest $request,
        Proposal $proposal,
        SubmitProposalAction $action,
    ): JsonResponse {
        /** @var User $participant */
        $participant = $request->user();

        if ((int) $proposal->user_id !== (int) $participant->id) {
            throw new AccessDeniedHttpException('Подать можно только свою заявку.');
        }

        $proposal = $action->execute(
            SubmitProposalDTO::fromRequest($proposal->procedure, $participant, $request),
            $proposal,
        );

        return $this->success(
            new ProposalResource($proposal),
            'Коммерческое предложение подано.',
        );
    }

    /**
     * Просмотр своей заявки участником (полное содержимое).
     *
     * @param Proposal $proposal Заявка
     * @return JsonResponse
     *
     * @throws AccessDeniedHttpException
     */
    public function show(Proposal $proposal): JsonResponse
    {
        /** @var User|null $user */
        $user = auth()->user();

        if ($user === null || (int) $proposal->user_id !== (int) $user->id) {
            throw new AccessDeniedHttpException('Доступна только своя заявка.');
        }

        $proposal->load([
            'fieldValues.customField',
            'documents',
            'admissionDecision',
            'procedure.documents' => static function ($query): void {
                $query->orderByDesc('id');
            },
        ]);

        return $this->success(
            new ProposalResource($proposal),
            'Ваша заявка.',
        );
    }
}
