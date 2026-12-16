<?php

namespace App\Actions\Admin;

use App\Enums\ParticipantStatus;
use App\Enums\ProcedureStatus;
use App\Enums\ProcedureType;
use App\Enums\ProposalStatus;
use App\Exceptions\DomainException;
use App\Models\Procedure;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Создаёт черновик аукциона по завершённому запросу предложений.
 *
 * Переносятся только заказчик, категория и участники с допущенными КП.
 */
class CreateAuctionFromRfpAction
{
    /**
     * @param CreateProcedureAction $createProcedure Создание черновика со стандартными настройками аукциона
     * @return void
     */
    public function __construct(
        private readonly CreateProcedureAction $createProcedure,
    ) {
    }

    /**
     * Создаёт связанный черновик аукциона и фиксирует аудит преобразования.
     *
     * @param Procedure $source Завершённый запрос предложений
     * @param User $author Администратор, запустивший преобразование
     * @return Procedure Созданный черновик аукциона
     *
     * @throws DomainException Если исходная процедура не является завершённым КП
     */
    public function execute(Procedure $source, User $author): Procedure
    {
        $this->assertEligibleSource($source);

        return DB::transaction(function () use ($source, $author): Procedure {
            $auction = $this->createProcedure->execute([
                'type' => ProcedureType::Auction->value,
                'title' => 'Новый аукцион',
                'company_id' => $source->company_id,
                'classifier_category_id' => $source->classifier_category_id,
                'source_procedure_id' => $source->id,
            ], $author);

            $auction->auctionSetting()->update([
                'only_admitted_from_rfp' => true,
            ]);

            $participantIds = $source->proposals()
                ->where('status', ProposalStatus::Admitted)
                ->distinct()
                ->pluck('user_id');

            foreach ($participantIds as $participantId) {
                $auction->participants()->create([
                    'user_id' => $participantId,
                    'status' => ParticipantStatus::Admitted,
                    'admitted_at' => now(),
                    'admitted_by' => $author->id,
                ]);
            }

            activity('procedure')
                ->causedBy($author)
                ->performedOn($auction)
                ->event('created_from_rfp')
                ->withProperties([
                    'source_procedure_id' => $source->id,
                    'source_procedure_number' => $source->number,
                    'target_procedure_id' => $auction->id,
                    'target_procedure_number' => $auction->number,
                    'transferred_participant_count' => $participantIds->count(),
                ])
                ->log('Создан черновик аукциона по завершённому КП');

            return $auction->fresh([
                'company',
                'category',
                'responsibleUser',
                'creator',
                'auctionSetting',
                'sourceProcedure:id,number,title',
            ]) ?? $auction;
        });
    }

    /**
     * Проверяет тип и статус исходной процедуры.
     *
     * @param Procedure $source Исходная процедура
     * @return void
     *
     * @throws DomainException Если процедура не подходит для преобразования
     */
    private function assertEligibleSource(Procedure $source): void
    {
        if (
            $source->type !== ProcedureType::RequestForProposal
            || $source->status !== ProcedureStatus::Completed
            || $source->isManuallyClosed()
        ) {
            throw new DomainException(
                message: 'Создать аукцион можно только по завершённому запросу предложений.',
                statusCode: 422,
            );
        }
    }
}
