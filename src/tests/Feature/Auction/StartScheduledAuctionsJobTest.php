<?php

namespace Tests\Feature\Auction;

use App\Enums\AuctionMode;
use App\Enums\BidMode;
use App\Enums\ProcedureStatus;
use App\Enums\WinnerMode;
use App\Events\AuctionStateChanged;
use App\Jobs\StartScheduledAuctionsJob;
use App\Models\Procedure;
use App\Models\ProcedureLot;
use App\Services\AuctionSessionService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * Feature-тесты автоматического запуска аукционов по расписанию.
 */
class StartScheduledAuctionsJobTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return Procedure
     */
    private function makePendingAuction(array $overrides = []): Procedure
    {
        $procedure = Procedure::factory()->auction()->create(array_merge([
            'status' => ProcedureStatus::AuctionPending,
            'starts_at' => now()->subMinute(),
            'ends_at' => now()->addHour(),
        ], $overrides));

        $procedure->auctionSetting()->create([
            'bid_mode' => BidMode::Standard,
            'auction_mode' => AuctionMode::Decrease,
            'extension_minutes' => 5,
            'idle_timeout_minutes' => 30,
            'forbid_equal_bids' => true,
            'winner_mode' => WinnerMode::PerLot,
            'only_admitted_from_rfp' => false,
            'is_paused' => true,
        ]);

        ProcedureLot::factory()->create(['procedure_id' => $procedure->id]);

        return $procedure;
    }

    /**
     * @return void
     */
    public function test_starts_due_scheduled_auction(): void
    {
        $procedure = $this->makePendingAuction();

        $this->runJob();

        $this->assertSame(ProcedureStatus::InProgress, $procedure->fresh()->status);
        $this->assertFalse($procedure->fresh(['auctionSetting'])->auctionSetting->is_paused);
    }

    /**
     * @return void
     */
    public function test_leaves_future_and_unscheduled_auctions_pending(): void
    {
        $future = $this->makePendingAuction(['starts_at' => now()->addMinute()]);
        $unscheduled = $this->makePendingAuction(['starts_at' => null]);

        $this->runJob();

        $this->assertSame(ProcedureStatus::AuctionPending, $future->fresh()->status);
        $this->assertSame(ProcedureStatus::AuctionPending, $unscheduled->fresh()->status);
    }

    /**
     * @return void
     */
    public function test_is_idempotent(): void
    {
        Event::fake([AuctionStateChanged::class]);
        $procedure = $this->makePendingAuction();

        $this->runJob();
        $this->runJob();

        $this->assertSame(ProcedureStatus::InProgress, $procedure->fresh()->status);
        Event::assertDispatchedTimes(AuctionStateChanged::class, 1);
    }

    /**
     * @return void
     */
    public function test_does_not_start_expired_scheduled_auction(): void
    {
        Event::fake([AuctionStateChanged::class]);
        $procedure = $this->makePendingAuction([
            'ends_at' => now()->subSecond(),
        ]);

        $this->runJob();

        $this->assertSame(ProcedureStatus::AuctionPending, $procedure->fresh()->status);
        Event::assertNotDispatched(AuctionStateChanged::class);
    }

    /**
     * @return void
     */
    private function runJob(): void
    {
        (new StartScheduledAuctionsJob)->handle(app(AuctionSessionService::class));
    }
}
