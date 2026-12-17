<?php

namespace Tests\Feature\Admin;

use App\Enums\EntityType;
use App\Models\User;
use App\Models\UserProfile;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Feature-тесты управления внутренними сотрудниками ЭТП.
 */
class EmployeeManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_super_admin_can_create_employee_with_full_name(): void
    {
        /** @var User&Authenticatable $admin */
        $admin = User::factory()->create(['account_type' => 'employee']);
        $admin->assignRole('super_admin');

        $this->actingAs($admin)
            ->postJson('/api/admin/employees', [
                'name' => 'Иванов Иван Иванович',
                'login' => 'ivanov.ii',
                'email' => 'ivanov@example.test',
                'password' => 'password123',
                'password_confirmation' => 'password123',
                'roles' => ['auditor'],
            ])
            ->assertCreated()
            ->assertJsonPath('data.profile.entity_type', 'individual')
            ->assertJsonPath('data.profile.name', 'Иванов Иван Иванович');

        $employee = User::query()->where('login', 'ivanov.ii')->firstOrFail();
        $this->assertDatabaseHas('user_profiles', [
            'user_id' => $employee->id,
            'entity_type' => EntityType::Individual->value,
            'name' => 'Иванов Иван Иванович',
        ]);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'user',
            'event' => 'employee_created',
            'subject_id' => $employee->id,
            'causer_id' => $admin->id,
        ]);
    }

    public function test_employee_creation_requires_full_name(): void
    {
        /** @var User&Authenticatable $admin */
        $admin = User::factory()->create(['account_type' => 'employee']);
        $admin->assignRole('super_admin');

        $this->actingAs($admin)
            ->postJson('/api/admin/employees', [
                'login' => 'ivanov.ii',
                'email' => 'ivanov@example.test',
                'password' => 'password123',
                'password_confirmation' => 'password123',
                'roles' => ['auditor'],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name']);
    }

    public function test_super_admin_can_update_employee_login_email_and_full_name(): void
    {
        /** @var User&Authenticatable $admin */
        $admin = User::factory()->create(['account_type' => 'employee']);
        $admin->assignRole('super_admin');

        $employee = User::factory()->create([
            'account_type' => 'employee',
            'login' => 'old.login',
            'email' => 'old@example.test',
        ]);
        $employee->assignRole('trade_admin');
        UserProfile::query()->create([
            'user_id' => $employee->id,
            'entity_type' => EntityType::Individual,
            'name' => 'Старое ФИО',
        ]);

        $this->actingAs($admin)
            ->putJson("/api/admin/employees/{$employee->id}", [
                'name' => 'Новое ФИО',
                'login' => 'New.Login',
                'email' => 'NEW@EXAMPLE.TEST',
            ])
            ->assertOk()
            ->assertJsonPath('message', 'Данные сотрудника обновлены.')
            ->assertJsonPath('data.login', 'new.login')
            ->assertJsonPath('data.email', 'new@example.test')
            ->assertJsonPath('data.profile.entity_type', 'individual')
            ->assertJsonPath('data.profile.name', 'Новое ФИО');

        $this->assertDatabaseHas('users', [
            'id' => $employee->id,
            'login' => 'new.login',
            'email' => 'new@example.test',
            'account_type' => 'employee',
        ]);
        $this->assertDatabaseHas('user_profiles', [
            'user_id' => $employee->id,
            'entity_type' => EntityType::Individual->value,
            'name' => 'Новое ФИО',
        ]);
        $this->assertTrue($employee->fresh()->hasRole('trade_admin'));
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'user',
            'event' => 'employee_updated',
            'subject_id' => $employee->id,
            'causer_id' => $admin->id,
        ]);
    }

    public function test_only_super_admin_can_update_employee_credentials(): void
    {
        /** @var User&Authenticatable $admin */
        $admin = User::factory()->create(['account_type' => 'employee']);
        $admin->assignRole('trade_admin');
        $employee = User::factory()->create(['account_type' => 'employee', 'login' => 'employee.login']);

        $this->actingAs($admin)
            ->putJson("/api/admin/employees/{$employee->id}", [
                'name' => 'Иванов Иван Иванович',
                'login' => 'updated.login',
                'email' => 'updated@example.test',
            ])
            ->assertForbidden();
    }

    public function test_counterparty_cannot_be_updated_via_employee_endpoint(): void
    {
        /** @var User&Authenticatable $admin */
        $admin = User::factory()->create(['account_type' => 'employee']);
        $admin->assignRole('super_admin');
        $counterparty = User::factory()->create([
            'account_type' => 'counterparty',
            'login' => 'counterparty.login',
        ]);

        $this->actingAs($admin)
            ->putJson("/api/admin/employees/{$counterparty->id}", [
                'name' => 'Иванов Иван Иванович',
                'login' => 'updated.login',
                'email' => 'updated@example.test',
            ])
            ->assertNotFound();

        $this->assertDatabaseHas('users', [
            'id' => $counterparty->id,
            'login' => 'counterparty.login',
            'account_type' => 'counterparty',
        ]);
    }

    public function test_employee_list_eager_loads_profile_and_searches_by_full_name(): void
    {
        /** @var User&Authenticatable $admin */
        $admin = User::factory()->create(['account_type' => 'employee']);
        $admin->assignRole('super_admin');
        $employee = User::factory()->create([
            'account_type' => 'employee',
            'login' => 'petrov.pp',
        ]);
        UserProfile::query()->create([
            'user_id' => $employee->id,
            'entity_type' => EntityType::Individual,
            'name' => 'Петров Пётр Петрович',
        ]);

        $this->actingAs($admin)
            ->getJson('/api/admin/employees?search=Пётр')
            ->assertOk()
            ->assertJsonPath('data.0.id', $employee->id)
            ->assertJsonPath('data.0.profile.entity_type', 'individual')
            ->assertJsonPath('data.0.profile.name', 'Петров Пётр Петрович');
    }

    public function test_update_repairs_legacy_employee_profile(): void
    {
        /** @var User&Authenticatable $admin */
        $admin = User::factory()->create(['account_type' => 'employee']);
        $admin->assignRole('super_admin');
        $employee = User::factory()->create([
            'account_type' => 'employee',
            'login' => 'legacy.employee',
            'email' => 'legacy@example.test',
        ]);

        $this->actingAs($admin)
            ->putJson("/api/admin/employees/{$employee->id}", [
                'name' => 'Сидоров Сидор Сидорович',
                'login' => 'legacy.employee',
                'email' => 'legacy@example.test',
            ])
            ->assertOk()
            ->assertJsonPath('data.profile.name', 'Сидоров Сидор Сидорович');

        $this->assertDatabaseHas('user_profiles', [
            'user_id' => $employee->id,
            'entity_type' => EntityType::Individual->value,
            'name' => 'Сидоров Сидор Сидорович',
        ]);
    }

    public function test_employee_login_must_be_unique(): void
    {
        /** @var User&Authenticatable $admin */
        $admin = User::factory()->create(['account_type' => 'employee']);
        $admin->assignRole('super_admin');
        User::factory()->create(['account_type' => 'employee', 'login' => 'occupied.login']);
        $employee = User::factory()->create(['account_type' => 'employee', 'login' => 'available.login']);

        $this->actingAs($admin)
            ->putJson("/api/admin/employees/{$employee->id}", [
                'name' => 'Иванов Иван Иванович',
                'login' => 'occupied.login',
                'email' => 'updated@example.test',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['login']);
    }
}
