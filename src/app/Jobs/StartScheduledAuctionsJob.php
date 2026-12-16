<?php

namespace App\Jobs;

use App\Enums\ProcedureStatus;
use App\Enums\ProcedureType;
use App\Models\Procedure;
use App\Services\AuctionSessionService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Запускает аукционы, для которых наступило запланированное время начала.
 *
 * Планировщик: каждую минуту.
 */
class StartScheduledAuctionsJob implements ShouldQueue
{
    use Queueable;

    /**
     * @param AuctionSessionService $sessions Жизненный цикл торгов
     * @return void
     */
    public function handle(AuctionSessionService $sessions): void
    {
        Procedure::query()
            ->where('type', ProcedureType::Auction)
            ->where('status', ProcedureStatus::AuctionPending)
            ->whereNotNull('starts_at')
            ->where('starts_at', '<=', now())
            ->eachById(function (Procedure $procedure) use ($sessions): void {
                $sessions->startScheduled($procedure);
            });
    }
}
