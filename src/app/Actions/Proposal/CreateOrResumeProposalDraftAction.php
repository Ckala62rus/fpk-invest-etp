<?php

namespace App\Actions\Proposal;

use App\Enums\ParticipantStatus;
use App\Enums\ProcedureType;
use App\Enums\ProcedureVisibility;
use App\Enums\ProposalStatus;
use App\Enums\UserStatus;
use App\Exceptions\DomainException;
use App\Models\Procedure;
use App\Models\Proposal;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class CreateOrResumeProposalDraftAction
{
    /**
     * @throws DomainException
     */
    public function execute(Procedure $procedure, User $participant, array $data = []): Proposal
    {
        $this->assertCanStart($procedure, $participant);

        return DB::transaction(function () use ($procedure, $participant, $data): Proposal {
            $lockedProcedure = Procedure::query()->lockForUpdate()->findOrFail($procedure->id);
            $this->assertCanStart($lockedProcedure, $participant);

            $activeProposal = Proposal::query()
                ->where('procedure_id', $procedure->id)
                ->where('user_id', $participant->id)
                ->where('status', '!=', ProposalStatus::Rejected)
                ->where('status', '!=', ProposalStatus::Draft)
                ->exists();

            if ($activeProposal) {
                throw new DomainException(
                    message: 'Вы уже подали коммерческое предложение по этой процедуре.',
                    statusCode: 422,
                );
            }

            $proposal = Proposal::query()->firstOrCreate(
                [
                    'procedure_id' => $procedure->id,
                    'user_id' => $participant->id,
                    'status' => ProposalStatus::Draft,
                ],
                [
                    'version' => 1,
                    'parent_proposal_id' => null,
                ],
            );

            foreach ($data['field_values'] ?? [] as $row) {
                DB::table('proposal_field_values')->upsert(
                    [[
                        'proposal_id' => $proposal->id,
                        'procedure_custom_field_id' => (int) $row['procedure_custom_field_id'],
                        'value' => $row['value'] ?? null,
                    ]],
                    ['proposal_id', 'procedure_custom_field_id'],
                    ['value'],
                );
            }

            if (($data['contract_form_agreed'] ?? false) && $proposal->contract_form_agreed_at === null) {
                $proposal->update(['contract_form_agreed_at' => now()]);
            }

            return $proposal->fresh(['fieldValues.customField']) ?? $proposal;
        });
    }

    /**
     * @throws DomainException
     */
    private function assertCanStart(Procedure $procedure, User $participant): void
    {
        if ($participant->status !== UserStatus::Active || ! $participant->hasRole('participant')) {
            throw new DomainException('Создать черновик может только активный участник.', 403);
        }

        if ($procedure->type !== ProcedureType::RequestForProposal) {
            throw new DomainException('Коммерческое предложение подаётся только на запрос предложений.', 422);
        }

        if ($procedure->isManuallyClosed()) {
            throw new DomainException('Приём коммерческих предложений закрыт вручную.', 422);
        }

        if (! $procedure->canAcceptProposals()) {
            throw new DomainException('Приём коммерческих предложений сейчас закрыт.', 422);
        }

        if ($procedure->visibility !== ProcedureVisibility::Closed) {
            return;
        }

        $isInvited = $procedure->participants()
            ->where('user_id', $participant->id)
            ->whereIn('status', [ParticipantStatus::Invited->value, ParticipantStatus::Admitted->value])
            ->exists();

        if (! $isInvited) {
            throw new DomainException('В закрытую процедуру могут подавать заявки только приглашённые участники.', 403);
        }
    }
}
