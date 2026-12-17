<?php

namespace Tests\Feature\Admin;

use App\Enums\ProcedureType;
use App\Enums\ProposalStatus;
use App\Models\Procedure;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Создание КП сотрудником от имени контрагента.
 */
class AdminProposalCreationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_trade_admin_can_create_proposal_on_behalf_of_participant(): void
    {
        /** @var User&Authenticatable $admin */
        $admin = User::factory()->create();
        $admin->assignRole('trade_admin');

        /** @var User $participant */
        $participant = User::factory()->create();
        $participant->assignRole('participant');

        $procedure = Procedure::factory()->accepting()->create([
            'type' => ProcedureType::RequestForProposal,
            'responsible_user_id' => $admin->id,
            'ends_at' => now()->addDay(),
        ]);

        $this->actingAs($admin)
            ->postJson('/api/admin/procedures/'.$procedure->id.'/proposals', [
                'participant_id' => $participant->id,
                'contract_form_agreed' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('data.user_id', $participant->id)
            ->assertJsonPath('data.status', ProposalStatus::Submitted->value);

        $this->assertDatabaseHas('proposals', [
            'procedure_id' => $procedure->id,
            'user_id' => $participant->id,
            'status' => ProposalStatus::Submitted->value,
        ]);
    }

    public function test_trade_admin_can_create_proposal_for_foreign_procedure(): void
    {
        /** @var User&Authenticatable $admin */
        $admin = User::factory()->create();
        $admin->assignRole('trade_admin');

        /** @var User $participant */
        $participant = User::factory()->create();
        $participant->assignRole('participant');

        /** @var User $owner */
        $owner = User::factory()->create();
        $owner->assignRole('trade_admin');

        $procedure = Procedure::factory()->accepting()->create([
            'type' => ProcedureType::RequestForProposal,
            'responsible_user_id' => $owner->id,
            'ends_at' => now()->addDay(),
        ]);

        $this->actingAs($admin)
            ->postJson('/api/admin/procedures/'.$procedure->id.'/proposals', [
                'participant_id' => $participant->id,
                'contract_form_agreed' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('data.user_id', $participant->id);
    }
}
