<?php

namespace Tests\Feature;

use App\Enums\CustomFieldScope;
use App\Enums\CustomFieldType;
use App\Enums\ProcedureStatus;
use App\Enums\ProcedureType;
use App\Enums\ProposalStatus;
use App\Jobs\FinishExpiredRfpsJob;
use App\Jobs\SendProposalSubmittedMailJob;
use App\Models\Procedure;
use App\Models\ProcedureCustomField;
use App\Models\Proposal;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SubmitProposalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_participant_can_create_and_resume_a_single_draft(): void
    {
        /** @var User&Authenticatable $participant */
        $participant = User::factory()->create();
        $participant->assignRole('participant');
        $procedure = Procedure::factory()->accepting()->create([
            'type' => ProcedureType::RequestForProposal,
            'ends_at' => now()->addDay(),
        ]);
        $field = ProcedureCustomField::query()->create([
            'procedure_id' => $procedure->id,
            'scope' => CustomFieldScope::Participant,
            'label' => 'Цена',
            'field_type' => CustomFieldType::Decimal,
            'is_required' => true,
            'sort_order' => 1,
        ]);
        $created = $this->actingAs($participant)
            ->postJson('/api/procedures/'.$procedure->id.'/proposals')
            ->assertOk()
            ->assertJsonPath('data.status', ProposalStatus::Draft->value);

        $draft = Proposal::query()->findOrFail($created->json('data.id'));
        $draft->fieldValues()->create([
            'procedure_custom_field_id' => $field->id,
            'value' => '125000.50',
        ]);

        $this->actingAs($participant)
            ->postJson('/api/procedures/'.$procedure->id.'/proposals')
            ->assertOk()
            ->assertJsonPath('data.id', $draft->id)
            ->assertJsonPath('data.field_values.0.value', '125000.50');

        $this->assertDatabaseCount('proposals', 1);
    }

    public function test_final_submit_transitions_draft_and_records_submission_side_effects(): void
    {
        Queue::fake();
        /** @var User&Authenticatable $participant */
        $participant = User::factory()->create();
        $participant->assignRole('participant');
        $procedure = Procedure::factory()->accepting()->create([
            'type' => ProcedureType::RequestForProposal,
            'ends_at' => now()->addDay(),
        ]);
        $field = ProcedureCustomField::query()->create([
            'procedure_id' => $procedure->id,
            'scope' => CustomFieldScope::Participant,
            'label' => 'Цена',
            'field_type' => CustomFieldType::Decimal,
            'is_required' => true,
            'sort_order' => 1,
        ]);
        $draft = Proposal::factory()->create([
            'procedure_id' => $procedure->id,
            'user_id' => $participant->id,
        ]);
        $draft->fieldValues()->create([
            'procedure_custom_field_id' => $field->id,
            'value' => '100',
        ]);

        $this->actingAs($participant)
            ->postJson('/api/proposals/'.$draft->id.'/submit', [
                'contract_form_agreed' => true,
                'field_values' => [[
                    'procedure_custom_field_id' => $field->id,
                    'value' => '125000.50',
                ]],
            ])
            ->assertOk()
            ->assertJsonPath('data.status', ProposalStatus::Submitted->value)
            ->assertJsonPath('data.field_values.0.value', '125000.50');

        $this->assertDatabaseHas('proposals', [
            'id' => $draft->id,
            'status' => ProposalStatus::Submitted->value,
        ]);
        $this->assertNotNull($draft->fresh()->submitted_at);
        $this->assertNotNull($draft->fresh()->contract_form_agreed_at);
        $this->assertDatabaseHas('activity_log', ['event' => 'submitted', 'subject_id' => $draft->id]);
        Queue::assertPushed(SendProposalSubmittedMailJob::class, fn ($job) => $job->proposalId === $draft->id);
    }

    public function test_late_final_submit_remains_submitted_for_manual_decision(): void
    {
        /** @var User&Authenticatable $participant */
        $participant = User::factory()->create();
        $participant->assignRole('participant');
        $procedure = Procedure::factory()->accepting()->create([
            'type' => ProcedureType::RequestForProposal,
            'ends_at' => now()->subMinute(),
        ]);
        $draft = Proposal::factory()->create([
            'procedure_id' => $procedure->id,
            'user_id' => $participant->id,
        ]);

        $this->actingAs($participant)
            ->postJson('/api/proposals/'.$draft->id.'/submit', ['contract_form_agreed' => true])
            ->assertOk()
            ->assertJsonPath('data.status', ProposalStatus::Submitted->value);
    }

    public function test_participant_can_create_and_submit_after_automatic_completion(): void
    {
        /** @var User&Authenticatable $participant */
        $participant = User::factory()->create();
        $participant->assignRole('participant');
        $procedure = Procedure::factory()->accepting()->create([
            'type' => ProcedureType::RequestForProposal,
            'ends_at' => now()->subMinute(),
        ]);

        (new FinishExpiredRfpsJob())->handle();
        $procedure->refresh();
        $this->assertSame(ProcedureStatus::Completed, $procedure->status);
        $this->assertNull($procedure->manual_closed_at);

        $response = $this->actingAs($participant)
            ->postJson('/api/procedures/'.$procedure->id.'/proposals')
            ->assertOk()
            ->assertJsonPath('data.status', ProposalStatus::Draft->value);

        $this->actingAs($participant)
            ->postJson('/api/proposals/'.$response->json('data.id').'/submit', [
                'contract_form_agreed' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.status', ProposalStatus::Submitted->value);
    }

    public function test_manual_closure_blocks_draft_creation_and_submission(): void
    {
        /** @var User&Authenticatable $participant */
        $participant = User::factory()->create();
        $participant->assignRole('participant');
        $procedure = Procedure::factory()->accepting()->create([
            'type' => ProcedureType::RequestForProposal,
            'manual_closed_at' => now(),
            'status' => ProcedureStatus::Completed,
        ]);

        $this->actingAs($participant)
            ->postJson('/api/procedures/'.$procedure->id.'/proposals')
            ->assertStatus(422)
            ->assertJsonPath('message', 'Приём коммерческих предложений закрыт вручную.');

        $draft = Proposal::factory()->create([
            'procedure_id' => $procedure->id,
            'user_id' => $participant->id,
        ]);

        $this->actingAs($participant)
            ->postJson('/api/proposals/'.$draft->id.'/submit', ['contract_form_agreed' => true])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Приём коммерческих предложений закрыт вручную.');

        $this->assertSame(ProposalStatus::Draft, $draft->fresh()->status);
    }

    public function test_cannot_create_draft_when_an_active_proposal_exists(): void
    {
        /** @var User&Authenticatable $participant */
        $participant = User::factory()->create();
        $participant->assignRole('participant');
        $procedure = Procedure::factory()->accepting()->create();
        Proposal::factory()->submitted()->create([
            'procedure_id' => $procedure->id,
            'user_id' => $participant->id,
        ]);

        $this->actingAs($participant)
            ->postJson('/api/procedures/'.$procedure->id.'/proposals')
            ->assertStatus(422)
            ->assertJsonPath('message', 'Вы уже подали коммерческое предложение по этой процедуре.');
    }

    public function test_participant_cannot_submit_another_participants_draft(): void
    {
        /** @var User&Authenticatable $owner */
        $owner = User::factory()->create();
        $owner->assignRole('participant');
        /** @var User&Authenticatable $other */
        $other = User::factory()->create();
        $other->assignRole('participant');
        $draft = Proposal::factory()->create(['user_id' => $owner->id]);

        $this->actingAs($other)
            ->postJson('/api/proposals/'.$draft->id.'/submit', ['contract_form_agreed' => true])
            ->assertForbidden();
    }
}
