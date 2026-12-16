<?php

namespace App\Actions\Admin;

use App\Enums\ProcedureStatus;
use App\Exceptions\DomainException;
use App\Models\Procedure;
use App\Models\User;
use App\Services\AuctionSessionService;
use Illuminate\Support\Facades\DB;

/**
 * Необратимо закрывает процедуру вручную.
 */
class CloseProcedureAction
{
    public function __construct(
        private readonly AuctionSessionService $auctionSessions,
    ) {
    }

    /**
     * @throws DomainException
     */
    public function execute(Procedure $procedure, User $closer): Procedure
    {
        if ($procedure->isManuallyClosed()) {
            throw new DomainException(
                message: 'Процедура уже закрыта вручную.',
                statusCode: 422,
            );
        }

        if ($procedure->type->value === 'auction') {
            if ($procedure->status === ProcedureStatus::Completed
                || ($procedure->ends_at !== null && $procedure->ends_at->lte(now()))) {
                throw new DomainException(
                    message: 'Нельзя закрыть аукцион: срок проведения истёк или аукцион уже завершён.',
                    statusCode: 422,
                );
            }

            if ($procedure->status === ProcedureStatus::InProgress) {
                return $this->auctionSessions->finish($procedure, $closer);
            }
        }

        return DB::transaction(function () use ($procedure, $closer): Procedure {
            $locked = Procedure::query()->lockForUpdate()->findOrFail($procedure->id);

            if ($locked->isManuallyClosed()) {
                throw new DomainException(
                    message: 'Процедура уже закрыта вручную.',
                    statusCode: 422,
                );
            }

            $locked->update([
                'status' => ProcedureStatus::Completed,
                'completed_at' => now(),
                'manual_closed_at' => now(),
                'manual_closed_by' => $closer->id,
            ]);

            activity('procedure')
                ->causedBy($closer)
                ->performedOn($locked)
                ->event('procedure_manually_closed')
                ->log('Процедура закрыта вручную');

            return $locked->fresh([
                'company',
                'category',
                'responsibleUser',
                'creator',
                'auctionSetting',
            ]) ?? $locked;
        });
    }
}
