<?php

namespace App\Jobs;

use App\Enums\ProcedureStatus;
use App\Enums\ProcedureType;
use App\Models\Procedure;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Завершает запросы предложений после истечения срока подачи КП.
 *
 * Планировщик: каждую минуту.
 */
class FinishExpiredRfpsJob implements ShouldQueue
{
    use Queueable;

    /**
     * @return void
     */
    public function handle(): void
    {
        Procedure::query()
            ->where('type', ProcedureType::RequestForProposal)
            ->where('status', ProcedureStatus::Accepting)
            ->whereNull('manual_closed_at')
            ->whereNotNull('ends_at')
            ->where('ends_at', '<=', now())
            ->update([
                'status' => ProcedureStatus::Completed,
                'completed_at' => now(),
                'updated_at' => now(),
            ]);
    }
}
