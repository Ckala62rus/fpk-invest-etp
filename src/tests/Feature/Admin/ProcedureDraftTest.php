<?php

namespace Tests\Feature\Admin;

use App\Enums\ProcedureStatus;
use App\Enums\ProcedureType;
use App\Models\ClassifierCategory;
use App\Models\Company;
use App\Models\Procedure;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Feature-тесты создания и редактирования черновиков ТЗП (фаза 5.1).
 */
class ProcedureDraftTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Подготавливает роли RBAC.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    /**
     * Гость не может создавать процедуры.
     */
    public function test_guest_cannot_create_procedure(): void
    {
        $this->postJson('/api/admin/procedures', [])->assertUnauthorized();
    }

    /**
     * Участник получает 403.
     */
    public function test_participant_cannot_create_procedure(): void
    {
        /** @var User&Authenticatable $user */
        $user = User::factory()->create();
        $user->assignRole('participant');

        $this->actingAs($user)
            ->postJson('/api/admin/procedures', $this->validPayload())
            ->assertForbidden();
    }

    /**
     * trade_admin создаёт черновик КП (запроса предложений).
     */
    public function test_trade_admin_can_create_rfp_draft(): void
    {
        /** @var User&Authenticatable $admin */
        $admin = User::factory()->create();
        $admin->assignRole('trade_admin');

        $payload = $this->validPayload([
            'type' => ProcedureType::RequestForProposal->value,
            'title' => 'Запрос предложений на СМР',
            'customer_contact_phone' => '+7 (999) 123-45-67',
        ]);

        $this->actingAs($admin)
            ->postJson('/api/admin/procedures', $payload)
            ->assertCreated()
            ->assertJsonPath('data.status', ProcedureStatus::Draft->value)
            ->assertJsonPath('data.type', ProcedureType::RequestForProposal->value)
            ->assertJsonPath('data.title', 'Запрос предложений на СМР')
            ->assertJsonPath('data.customer_contact_phone', '+7 (999) 123-45-67')
            ->assertJsonPath('data.responsible_user_id', $admin->id)
            ->assertJsonPath('data.created_by', $admin->id)
            ->assertJsonPath('data.auction_setting', null);

        $this->assertDatabaseHas('procedures', [
            'title' => 'Запрос предложений на СМР',
            'status' => ProcedureStatus::Draft->value,
            'created_by' => $admin->id,
        ]);
    }

    /**
     * trade_admin создаёт черновик аукциона с настройками по умолчанию.
     */
    public function test_trade_admin_can_create_auction_draft_with_settings(): void
    {
        /** @var User&Authenticatable $admin */
        $admin = User::factory()->create();
        $admin->assignRole('trade_admin');

        $response = $this->actingAs($admin)
            ->postJson('/api/admin/procedures', $this->validPayload([
                'type' => ProcedureType::Auction->value,
                'title' => 'Аукцион на поставку',
            ]))
            ->assertCreated()
            ->assertJsonPath('data.type', ProcedureType::Auction->value)
            ->assertJsonPath('data.auction_setting.bid_mode', 'standard')
            ->assertJsonPath('data.auction_setting.auction_mode', 'decrease');

        $procedureId = $response->json('data.id');

        $this->assertDatabaseHas('auction_settings', [
            'procedure_id' => $procedureId,
        ]);

        $this->assertMatchesRegularExpression(
            '/^TZP-\d{8}-\d{4}$/',
            (string) $response->json('data.number'),
        );
    }

    /**
     * Валидация обязательных полей.
     */
    public function test_create_requires_core_fields(): void
    {
        /** @var User&Authenticatable $admin */
        $admin = User::factory()->create();
        $admin->assignRole('trade_admin');

        $this->actingAs($admin)
            ->postJson('/api/admin/procedures', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['type', 'title', 'company_id', 'classifier_category_id']);
    }

    /**
     * Телефон заказчика должен соответствовать российской маске.
     */
    public function test_customer_contact_phone_must_match_russian_mask(): void
    {
        /** @var User&Authenticatable $admin */
        $admin = User::factory()->create();
        $admin->assignRole('trade_admin');

        $this->actingAs($admin)
            ->postJson('/api/admin/procedures', $this->validPayload([
                'customer_contact_phone' => '+7 (999) 123-45-678',
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['customer_contact_phone']);
    }

    /**
     * trade_admin видит все процедуры в списке.
     */
    public function test_trade_admin_lists_all_procedures(): void
    {
        /** @var User&Authenticatable $admin */
        $admin = User::factory()->create();
        $admin->assignRole('trade_admin');

        /** @var User&Authenticatable $other */
        $other = User::factory()->create();
        $other->assignRole('trade_admin');

        $own = Procedure::factory()->create(['responsible_user_id' => $admin->id]);
        $foreign = Procedure::factory()->create(['responsible_user_id' => $other->id]);

        $this->actingAs($admin)
            ->getJson('/api/admin/procedures')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonFragment(['id' => $own->id])
            ->assertJsonFragment(['id' => $foreign->id]);
    }

    /**
     * trade_admin может открыть и изменить чужую процедуру.
     */
    public function test_trade_admin_can_view_and_update_foreign_procedure(): void
    {
        /** @var User&Authenticatable $admin */
        $admin = User::factory()->create();
        $admin->assignRole('trade_admin');

        $foreign = Procedure::factory()->create([
            'status' => ProcedureStatus::Draft,
        ]);

        $this->actingAs($admin)
            ->getJson('/api/admin/procedures/'.$foreign->id)
            ->assertOk()
            ->assertJsonPath('data.id', $foreign->id);

        $this->actingAs($admin)
            ->putJson('/api/admin/procedures/'.$foreign->id, [
                'title' => 'Новое название чужой процедуры',
            ])
            ->assertOk()
            ->assertJsonPath('data.title', 'Новое название чужой процедуры');
    }

    /**
     * Основные поля можно менять на любом статусе до ручного закрытия, но тип — только у черновика.
     */
    public function test_can_update_core_fields_before_manual_close_but_not_type_after_draft(): void
    {
        /** @var User&Authenticatable $admin */
        $admin = User::factory()->create();
        $admin->assignRole('super_admin');

        $published = Procedure::factory()->published()->create([
            'responsible_user_id' => $admin->id,
        ]);

        $this->actingAs($admin)
            ->putJson('/api/admin/procedures/'.$published->id, [
                'title' => 'Обновлённая опубликованная процедура',
            ])
            ->assertOk()
            ->assertJsonPath('data.title', 'Обновлённая опубликованная процедура');

        $this->actingAs($admin)
            ->putJson('/api/admin/procedures/'.$published->id, [
                'type' => ProcedureType::Auction->value,
            ])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Тип процедуры можно менять только у черновика.');
    }

    /**
     * super_admin и trade_admin могут необратимо закрыть процедуру; после этого правка запрещена.
     */
    public function test_manual_close_persists_actor_and_blocks_core_edits(): void
    {
        /** @var User&Authenticatable $admin */
        $admin = User::factory()->create();
        $admin->assignRole('trade_admin');
        $procedure = Procedure::factory()->accepting()->create();

        $this->actingAs($admin)
            ->postJson('/api/admin/procedures/'.$procedure->id.'/close')
            ->assertOk()
            ->assertJsonPath('data.status', ProcedureStatus::Completed->value)
            ->assertJsonPath('data.manual_closed_by', $admin->id)
            ->assertJsonPath('data.capabilities.can_edit_core', false)
            ->assertJsonPath('data.capabilities.can_manually_close', false);

        $this->assertDatabaseHas('procedures', [
            'id' => $procedure->id,
            'manual_closed_by' => $admin->id,
        ]);
        $this->assertNotNull($procedure->fresh()->manual_closed_at);

        $this->actingAs($admin)
            ->putJson('/api/admin/procedures/'.$procedure->id, ['title' => 'Недопустимое изменение'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Процедура закрыта вручную и недоступна для редактирования.');

        $this->actingAs($admin)
            ->postJson('/api/admin/procedures/'.$procedure->id.'/close')
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Процедура уже закрыта вручную.');
    }

    /**
     * Автоматически завершённый КП можно снова открыть будущей датой окончания.
     */
    public function test_completed_rfp_reopens_when_end_date_is_moved_to_future(): void
    {
        /** @var User&Authenticatable $admin */
        $admin = User::factory()->create();
        $admin->assignRole('trade_admin');
        $procedure = Procedure::factory()->completed()->create([
            'type' => ProcedureType::RequestForProposal,
            'manual_closed_at' => null,
            'manual_closed_by' => null,
        ]);

        $this->actingAs($admin)
            ->putJson('/api/admin/procedures/'.$procedure->id, ['ends_at' => now()->addDay()->toIso8601String()])
            ->assertOk()
            ->assertJsonPath('data.status', ProcedureStatus::Accepting->value)
            ->assertJsonPath('data.completed_at', null);
    }

    /**
     * Завершённый аукцион нельзя продлить будущей датой окончания.
     */
    public function test_completed_auction_rejects_future_end_date_extension(): void
    {
        /** @var User&Authenticatable $admin */
        $admin = User::factory()->create();
        $admin->assignRole('trade_admin');
        $procedure = Procedure::factory()->auction()->completed()->create();

        $this->actingAs($admin)
            ->putJson('/api/admin/procedures/'.$procedure->id, ['ends_at' => now()->addDay()->toIso8601String()])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Нельзя продлить завершённый аукцион: изменение даты окончания на будущую недоступно.');
    }

    /**
     * Просроченный или завершённый аукцион нельзя закрыть вручную.
     */
    public function test_expired_auction_cannot_be_manually_closed(): void
    {
        /** @var User&Authenticatable $admin */
        $admin = User::factory()->create();
        $admin->assignRole('trade_admin');
        $procedure = Procedure::factory()->auction()->create([
            'status' => ProcedureStatus::InProgress,
            'ends_at' => now()->subMinute(),
        ]);

        $this->actingAs($admin)
            ->getJson('/api/admin/procedures/'.$procedure->id)
            ->assertOk()
            ->assertJsonPath('data.capabilities.can_manually_close', false);

        $this->actingAs($admin)
            ->postJson('/api/admin/procedures/'.$procedure->id.'/close')
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Нельзя закрыть аукцион: срок проведения истёк или аукцион уже завершён.');
    }

    /**
     * auditor может читать список, но не создавать.
     */
    public function test_auditor_can_list_but_not_create(): void
    {
        /** @var User&Authenticatable $auditor */
        $auditor = User::factory()->create();
        $auditor->assignRole('auditor');

        Procedure::factory()->create();

        $this->actingAs($auditor)
            ->getJson('/api/admin/procedures')
            ->assertOk();

        $this->actingAs($auditor)
            ->postJson('/api/admin/procedures', $this->validPayload())
            ->assertForbidden();
    }

    /**
     * Собирает валидный payload создания черновика.
     *
     * @param  array<string, mixed>  $overrides  Переопределения полей
     * @return array<string, mixed>
     */
    private function validPayload(array $overrides = []): array
    {
        $company = Company::factory()->create();
        $category = ClassifierCategory::factory()->create([
            'company_group_id' => $company->company_group_id,
        ]);

        return array_merge([
            'type' => ProcedureType::RequestForProposal->value,
            'title' => 'Тестовая процедура',
            'company_id' => $company->id,
            'classifier_category_id' => $category->id,
            'description' => 'Описание',
        ], $overrides);
    }
}
