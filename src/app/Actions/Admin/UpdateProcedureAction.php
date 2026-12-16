<?php

namespace App\Actions\Admin;

use App\Enums\ApprovalStatus;
use App\Enums\AuctionMode;
use App\Enums\BidMode;
use App\Enums\ProcedureStatus;
use App\Enums\ProcedureType;
use App\Enums\WinnerMode;
use App\Exceptions\DomainException;
use App\Models\AuctionSetting;
use App\Models\Procedure;
use App\Models\ProcedureChangeLog;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Обновляет основные поля ТЗП и пишет запись в procedure_change_logs.
 *
 * Основные поля доступны до ручного закрытия; тип меняется только у черновика.
 */
class UpdateProcedureAction
{
    /**
     * Обновляет основные поля процедуры.
     *
     * @param  Procedure  $procedure  Целевая процедура
     * @param  array<string, mixed>  $data  Валидированные поля (частичное обновление)
     * @param  User|null  $editor  Автор изменения (для change log)
     * @return Procedure Обновлённая процедура со связями
     *
     * @throws DomainException Если процедура закрыта вручную или нарушены правила изменения типа/срока
     */
    public function execute(Procedure $procedure, array $data, ?User $editor = null): Procedure
    {
        if ($procedure->isManuallyClosed()) {
            throw new DomainException(
                message: 'Процедура закрыта вручную и недоступна для редактирования.',
                statusCode: 422,
            );
        }

        if (array_key_exists('type', $data) && $procedure->status !== ProcedureStatus::Draft) {
            throw new DomainException(
                message: 'Тип процедуры можно менять только у черновика.',
                statusCode: 422,
            );
        }

        if (
            $procedure->type === ProcedureType::Auction
            && $procedure->status === ProcedureStatus::Completed
            && array_key_exists('ends_at', $data)
            && $data['ends_at'] !== null
            && Carbon::parse($data['ends_at'])->isFuture()
        ) {
            throw new DomainException(
                message: 'Нельзя продлить завершённый аукцион: изменение даты окончания на будущую недоступно.',
                statusCode: 422,
            );
        }

        if (
            $procedure->type === ProcedureType::RequestForProposal
            && $procedure->status === ProcedureStatus::Completed
            && $procedure->manual_closed_at === null
            && array_key_exists('ends_at', $data)
            && $data['ends_at'] !== null
            && Carbon::parse($data['ends_at'])->isFuture()
        ) {
            $data['status'] = ProcedureStatus::Accepting;
            $data['completed_at'] = null;
        }

        return DB::transaction(function () use ($procedure, $data, $editor): Procedure {
            if ($procedure->type === ProcedureType::Auction) {
                unset($data['customer_contact_phone']);
            }

            $before = $procedure->only(array_keys($data));

            $procedure->update($data);
            $procedure->refresh();

            $after = $procedure->only(array_keys($data));
            $diff = $this->buildDiff($before, $after);

            if ($diff !== [] && $editor !== null) {
                ProcedureChangeLog::query()->create([
                    'procedure_id' => $procedure->id,
                    'changed_by' => $editor->id,
                    'change_summary' => 'Обновление процедуры',
                    'diff' => $diff,
                    'approval_status' => ApprovalStatus::Approved,
                    'approved_by' => $editor->id,
                    'approved_at' => now(),
                ]);
            }

            // При смене типа на аукцион — создать настройки, если их ещё нет
            if (
                $procedure->type === ProcedureType::Auction
                && ! $procedure->auctionSetting()->exists()
            ) {
                AuctionSetting::query()->firstOrCreate(
                    ['procedure_id' => $procedure->id],
                    [
                        'bid_mode' => BidMode::Standard,
                        'auction_mode' => AuctionMode::Decrease,
                        'extension_minutes' => 5,
                        'extension_trigger_minutes' => null,
                        'idle_timeout_minutes' => 30,
                        'forbid_equal_bids' => true,
                        'winner_mode' => WinnerMode::PerLot,
                        'only_admitted_from_rfp' => false,
                    ],
                );
            }

            return $procedure->load([
                'company',
                'category',
                'responsibleUser',
                'creator',
                'auctionSetting',
            ]);
        });
    }

    /**
     * Строит diff только по реально изменившимся полям.
     *
     * @param  array<string, mixed>  $before  Значения до update
     * @param  array<string, mixed>  $after  Значения после update
     * @return array<string, array{old: mixed, new: mixed}>
     */
    private function buildDiff(array $before, array $after): array
    {
        $diff = [];

        foreach ($after as $key => $newValue) {
            $oldValue = $before[$key] ?? null;

            $oldComparable = $oldValue instanceof \BackedEnum ? $oldValue->value : $oldValue;
            $newComparable = $newValue instanceof \BackedEnum ? $newValue->value : $newValue;

            if ($oldComparable instanceof \DateTimeInterface) {
                $oldComparable = $oldComparable->format('c');
            }
            if ($newComparable instanceof \DateTimeInterface) {
                $newComparable = $newComparable->format('c');
            }

            if ($oldComparable != $newComparable) {
                $diff[$key] = [
                    'old' => $oldComparable,
                    'new' => $newComparable,
                ];
            }
        }

        return $diff;
    }
}
