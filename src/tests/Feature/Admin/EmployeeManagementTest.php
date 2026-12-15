<?php

namespace Tests\Feature\Admin;

use App\Models\User;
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

    public function test_super_admin_can_update_employee_login_and_email(): void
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

        $this->actingAs($admin)
            ->putJson("/api/admin/employees/{$employee->id}", [
                'login' => 'New.Login',
                'email' => 'NEW@EXAMPLE.TEST',
            ])
            ->assertOk()
            ->assertJsonPath('message', 'Данные сотрудника обновлены.')
            ->assertJsonPath('data.login', 'new.login')
            ->assertJsonPath('data.email', 'new@example.test');

        $this->assertDatabaseHas('users', [
            'id' => $employee->id,
            'login' => 'new.login',
            'email' => 'new@example.test',
            'account_type' => 'employee',
        ]);
        $this->assertTrue($employee->fresh()->hasRole('trade_admin'));
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'user',
            'event' => 'employee_credentials_updated',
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

    public function test_employee_login_must_be_unique(): void
    {
        /** @var User&Authenticatable $admin */
        $admin = User::factory()->create(['account_type' => 'employee']);
        $admin->assignRole('super_admin');
        User::factory()->create(['account_type' => 'employee', 'login' => 'occupied.login']);
        $employee = User::factory()->create(['account_type' => 'employee', 'login' => 'available.login']);

        $this->actingAs($admin)
            ->putJson("/api/admin/employees/{$employee->id}", [
                'login' => 'occupied.login',
                'email' => 'updated@example.test',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['login']);
    }
}
