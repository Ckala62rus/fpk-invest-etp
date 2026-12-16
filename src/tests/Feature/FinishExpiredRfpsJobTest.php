<?php

namespace Tests\Feature;

use App\Enums\ProcedureStatus;
use App\Jobs\FinishExpiredRfpsJob;
use App\Models\Procedure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FinishExpiredRfpsJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_finishes_expired_rfp_that_is_accepting_proposals(): void
    {
        $procedure = Procedure::factory()->create([
            'status' => ProcedureStatus::Accepting,
            'ends_at' => now()->subMinute(),
        ]);

        (new FinishExpiredRfpsJob)->handle();

        $procedure->refresh();

        $this->assertSame(ProcedureStatus::Completed, $procedure->status);
        $this->assertNotNull($procedure->completed_at);
    }

    public function test_does_not_finish_rfp_before_deadline(): void
    {
        $procedure = Procedure::factory()->create([
            'status' => ProcedureStatus::Accepting,
            'ends_at' => now()->addMinute(),
        ]);

        (new FinishExpiredRfpsJob)->handle();

        $this->assertSame(ProcedureStatus::Accepting, $procedure->fresh()->status);
    }
}
