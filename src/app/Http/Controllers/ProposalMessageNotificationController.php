<?php

namespace App\Http\Controllers;

use App\Models\Procedure;
use App\Models\Proposal;
use App\Models\ProposalMessageRecipient;
use App\Models\User;
use App\Services\ProposalMessageNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class ProposalMessageNotificationController extends ApiController
{
    public function index(Request $request, ProposalMessageNotificationService $service): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $limit = min(max((int) $request->query('limit', 20), 1), 50);
        $recipients = ProposalMessageRecipient::query()
            ->where('recipient_user_id', $user->id)
            ->whereNull('read_at')
            ->with(['message.sender.profile', 'message.proposal.procedure'])
            ->latest('id')
            ->get()
            ->filter(fn (ProposalMessageRecipient $recipient): bool => $this->canRead($recipient->message->proposal, $user, $service))
            ->values();

        $items = $recipients->take($limit)->map(static function (ProposalMessageRecipient $recipient): array {
            $message = $recipient->message;
            $proposal = $message->proposal;
            $sender = $message->sender;

            return [
                'id' => $recipient->id,
                'proposal_id' => $proposal->id,
                'procedure_id' => $proposal->procedure_id,
                'sender_name' => $sender->profile?->name ?: $sender->email,
                'message_preview' => Str::limit($message->message, 180),
                'created_at' => $message->created_at?->toIso8601String(),
            ];
        })->all();

        return $this->success([
            'unread_count' => $recipients->count(),
            'items' => $items,
        ], 'Непрочитанные сообщения по КП.');
    }

    public function dismiss(ProposalMessageRecipient $notification, Request $request, ProposalMessageNotificationService $service): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $notification->loadMissing('message.proposal.procedure');
        if ((int) $notification->recipient_user_id !== (int) $user->id || ! $this->canRead($notification->message->proposal, $user, $service)) {
            throw new NotFoundHttpException('Уведомление не найдено.');
        }

        $updated = ProposalMessageRecipient::query()
            ->whereKey($notification->id)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return $this->success(['marked_count' => $updated], 'Уведомление удалено.');
    }

    public function dismissAll(Request $request, ProposalMessageNotificationService $service): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $recipients = ProposalMessageRecipient::query()
            ->where('recipient_user_id', $user->id)
            ->whereNull('read_at')
            ->with('message.proposal.procedure')
            ->get()
            ->filter(fn (ProposalMessageRecipient $recipient): bool => $this->canRead($recipient->message->proposal, $user, $service));

        $ids = $recipients->pluck('id');
        $updated = $ids->isEmpty()
            ? 0
            : ProposalMessageRecipient::query()->whereIn('id', $ids)->whereNull('read_at')->update(['read_at' => now()]);

        return $this->success(['marked_count' => $updated], 'Все уведомления удалены.');
    }

    public function markParticipantRead(Proposal $proposal, Request $request, ProposalMessageNotificationService $service): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if ((int) $proposal->user_id !== (int) $user->id) {
            throw new AccessDeniedHttpException('Доступна только переписка по своей заявке.');
        }

        return $this->success(['marked_count' => $service->markRead($proposal, $user)], 'Сообщения отмечены прочитанными.');
    }

    public function markAdminRead(Procedure $procedure, int $proposal, Request $request, ProposalMessageNotificationService $service): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $service->assertCanReadAdmin($procedure, $user);
        $model = Proposal::query()->whereKey($proposal)->where('procedure_id', $procedure->id)->first();
        if ($model === null) {
            throw new NotFoundHttpException('Заявка не найдена в этой процедуре.');
        }

        return $this->success(['marked_count' => $service->markRead($model, $user)], 'Сообщения отмечены прочитанными.');
    }

    private function canRead(Proposal $proposal, User $user, ProposalMessageNotificationService $service): bool
    {
        if ((int) $proposal->user_id === (int) $user->id) {
            return true;
        }
        try {
            $service->assertCanReadAdmin($proposal->procedure, $user);
            return true;
        } catch (AccessDeniedHttpException) {
            return false;
        }
    }
}
