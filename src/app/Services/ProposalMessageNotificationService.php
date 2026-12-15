<?php

namespace App\Services;

use App\Models\Procedure;
use App\Models\Proposal;
use App\Models\ProposalMessage;
use App\Models\ProposalMessageRecipient;
use App\Models\User;
use Illuminate\Support\Collection;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class ProposalMessageNotificationService
{
    /** @return Collection<int, int> */
    public function recipientIdsFor(Proposal $proposal, User $sender): Collection
    {
        if ((int) $proposal->user_id !== (int) $sender->id) {
            return collect([(int) $proposal->user_id]);
        }

        $procedure = $proposal->procedure;
        $adminIds = User::query()
            ->where(function ($query) use ($procedure): void {
                $query->role(['super_admin', 'auditor']);
                if ($procedure->responsible_user_id !== null) {
                    $query->orWhere('id', $procedure->responsible_user_id);
                }
            })
            ->where('status', 'active')
            ->pluck('id');

        return $adminIds
            ->map(static fn ($id): int => (int) $id)
            ->reject(static fn (int $id): bool => $id === (int) $sender->id)
            ->unique()
            ->values();
    }

    public function createRecipients(ProposalMessage $message, Proposal $proposal, User $sender): void
    {
        $rows = $this->recipientIdsFor($proposal, $sender)
            ->map(fn (int $id): array => [
                'proposal_message_id' => $message->id,
                'recipient_user_id' => $id,
                'created_at' => now(),
            ])
            ->all();

        if ($rows !== []) {
            ProposalMessageRecipient::query()->insertOrIgnore($rows);
        }
    }

    public function assertCanReadAdmin(Procedure $procedure, User $user): void
    {
        if ($user->hasRole('super_admin') || $user->hasRole('auditor')) {
            return;
        }
        if ($user->hasRole('trade_admin') && (int) $procedure->responsible_user_id === (int) $user->id) {
            return;
        }
        throw new AccessDeniedHttpException('Недостаточно прав для просмотра переписки.');
    }

    public function markRead(Proposal $proposal, User $user): int
    {
        return ProposalMessageRecipient::query()
            ->where('recipient_user_id', $user->id)
            ->whereNull('read_at')
            ->whereHas('message', fn ($query) => $query->where('proposal_id', $proposal->id))
            ->update(['read_at' => now()]);
    }
}
