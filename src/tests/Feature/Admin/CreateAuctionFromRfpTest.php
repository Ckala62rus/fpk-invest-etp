<?php

namespace Tests\Feature\Admin;

use App\Enums\ParticipantStatus;
use App\Enums\ProcedureStatus;
use App\Enums\ProcedureType;
use App\Enums\ProposalStatus;
use App\Models\Procedure;
use App\Models\Proposal;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Feature-тесты преобразования завершённого запроса предложений в черновик аукциона.
 */
class CreateAuctionFromRfpTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_trade_admin_creates_draft_auction_from_completed_rfp(): void
    {
        /** @var User&Authenticatable $admin */
        $admin = User::factory()->create();
        $admin->assignRole('trade_admin');

        $source = Procedure::factory()->completed()->create([
            'type' => ProcedureType::RequestForProposal,
            'customer_contact_name' => 'Иван Иванов',
            'customer_contact_email' => 'contact@example.test',
            'starts_at' => now()->subDays(10),
            'ends_at' => now()->subDay(),
        ]);
        $sourceLot = $source->lots()->create([
            'name' => 'Лот исходного КП',
            'start_price' => 100000,
            'bid_step' => 1000,
        ]);
        $sourceDocument = $source->documents()->create([
            'file_path' => 'procedures/source-document.pdf',
            'file_name' => 'source-document.pdf',
            'uploaded_by' => $source->created_by,
        ]);
        $admittedUser = User::factory()->create();
        $otherUser = User::factory()->create();
        Proposal::factory()->admitted()->create([
            'procedure_id' => $source->id,
            'user_id' => $admittedUser->id,
        ]);
        Proposal::factory()->create([
            'procedure_id' => $source->id,
            'user_id' => $otherUser->id,
            'status' => ProposalStatus::Rejected,
        ]);

        $response = $this->actingAs($admin)
            ->postJson('/api/admin/procedures/'.$source->id.'/create-auction')
            ->assertCreated()
            ->assertJsonPath('data.type', ProcedureType::Auction->value)
            ->assertJsonPath('data.status', ProcedureStatus::Draft->value)
            ->assertJsonPath('data.company_id', $source->company_id)
            ->assertJsonPath('data.classifier_category_id', $source->classifier_category_id)
            ->assertJsonPath('data.source_procedure_id', $source->id)
            ->assertJsonPath('data.source_procedure.number', $source->number)
            ->assertJsonPath('data.customer_contact_name', null)
            ->assertJsonPath('data.customer_contact_email', null)
            ->assertJsonPath('data.starts_at', null)
            ->assertJsonPath('data.ends_at', null)
            ->assertJsonPath('data.auction_setting.bid_mode', 'standard')
            ->assertJsonPath('data.auction_setting.only_admitted_from_rfp', true);

        $auctionId = $response->json('data.id');
        $auction = Procedure::query()->findOrFail($auctionId);

        $this->assertSame('Новый аукцион', $auction->title);
        $this->assertNull($auction->description);
        $this->assertNull($auction->customer_contact_name);
        $this->assertNull($auction->customer_contact_email);
        $this->assertNull($auction->starts_at);
        $this->assertNull($auction->ends_at);
        $this->assertDatabaseHas('procedure_participants', [
            'procedure_id' => $auction->id,
            'user_id' => $admittedUser->id,
            'status' => ParticipantStatus::Admitted->value,
            'admitted_by' => $admin->id,
        ]);
        $this->assertDatabaseMissing('procedure_participants', [
            'procedure_id' => $auction->id,
            'user_id' => $otherUser->id,
        ]);
        $this->assertDatabaseMissing('procedure_lots', [
            'procedure_id' => $auction->id,
            'name' => $sourceLot->name,
        ]);
        $this->assertDatabaseMissing('procedure_documents', [
            'procedure_id' => $auction->id,
            'file_name' => $sourceDocument->file_name,
        ]);
        $this->assertDatabaseHas('activity_log', [
            'event' => 'created_from_rfp',
            'causer_id' => $admin->id,
            'subject_id' => $auction->id,
        ]);

        $source->refresh();
        $this->assertSame(ProcedureStatus::Completed, $source->status);
        $this->assertSame('Иван Иванов', $source->customer_contact_name);
        $this->assertTrue($source->lots()->whereKey($sourceLot->id)->exists());
        $this->assertTrue($source->documents()->whereKey($sourceDocument->id)->exists());

        $this->actingAs($admin)
            ->getJson('/api/admin/procedures/'.$source->id)
            ->assertOk()
            ->assertJsonPath('data.created_auctions.0.id', $auction->id)
            ->assertJsonPath('data.created_auctions.0.number', $auction->number);
    }

    public function test_conversion_is_rejected_for_non_completed_or_non_rfp_source(): void
    {
        /** @var User&Authenticatable $admin */
        $admin = User::factory()->create();
        $admin->assignRole('super_admin');

        $notCompleted = Procedure::factory()->create([
            'type' => ProcedureType::RequestForProposal,
            'status' => ProcedureStatus::Review,
        ]);
        $auction = Procedure::factory()->auction()->completed()->create();

        $this->actingAs($admin)
            ->postJson('/api/admin/procedures/'.$notCompleted->id.'/create-auction')
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Создать аукцион можно только по завершённому запросу предложений.');

        $this->actingAs($admin)
            ->postJson('/api/admin/procedures/'.$auction->id.'/create-auction')
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Создать аукцион можно только по завершённому запросу предложений.');
    }

    public function test_participant_cannot_convert_rfp(): void
    {
        /** @var User&Authenticatable $participant */
        $participant = User::factory()->create();
        $participant->assignRole('participant');
        $source = Procedure::factory()->completed()->create([
            'type' => ProcedureType::RequestForProposal,
        ]);

        $this->actingAs($participant)
            ->postJson('/api/admin/procedures/'.$source->id.'/create-auction')
            ->assertForbidden();
    }
}
