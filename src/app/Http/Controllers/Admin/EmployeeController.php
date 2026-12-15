<?php

namespace App\Http\Controllers\Admin;

use App\Enums\UserStatus;
use App\Http\Controllers\ApiController;
use App\Http\Requests\Api\Admin\StoreEmployeeRequest;
use App\Http\Requests\Api\Admin\UpdateEmployeeCredentialsRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class EmployeeController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $query = User::query()
            ->where('account_type', 'employee')
            ->with('roles')
            ->orderBy('login');

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($builder) use ($search): void {
                $builder->where('login', 'ilike', "%{$search}%")
                    ->orWhere('email', 'ilike', "%{$search}%");
            });
        }

        $items = $query->paginate(min(max((int) $request->query('per_page', 20), 1), 100));
        $items->through(static fn (User $employee): array => (new UserResource($employee))->resolve());

        return $this->paginated($items, 'Список сотрудников.');
    }

    public function store(StoreEmployeeRequest $request): JsonResponse
    {
        $employee = User::query()->create([
            'login' => strtolower((string) $request->validated('login')),
            'account_type' => 'employee',
            'email' => strtolower((string) $request->validated('email')),
            'password' => $request->validated('password'),
            'status' => UserStatus::Active,
            'email_verified_at' => now(),
            'approved_at' => now(),
            'approved_by' => $request->user()?->id,
        ]);
        $employee->syncRoles($request->validated('roles'));
        $employee->load('roles');

        activity('user')
            ->causedBy($request->user())
            ->performedOn($employee)
            ->event('employee_created')
            ->withProperties(['roles' => $employee->getRoleNames()->values()->all()])
            ->log('Создан сотрудник ЭТП');

        return $this->created(new UserResource($employee), 'Сотрудник создан.');
    }

    /**
     * Исправляет логин или email внутреннего сотрудника.
     *
     * @throws NotFoundHttpException
     */
    public function update(UpdateEmployeeCredentialsRequest $request, User $employee): JsonResponse
    {
        if ($employee->account_type !== 'employee') {
            throw new NotFoundHttpException('Сотрудник не найден.');
        }

        $before = $employee->only(['login', 'email']);
        $employee->update($request->validated());
        $employee->load('roles');

        activity('user')
            ->causedBy($request->user())
            ->performedOn($employee)
            ->event('employee_credentials_updated')
            ->withProperties([
                'before' => $before,
                'after' => $employee->only(['login', 'email']),
            ])
            ->log('Обновлены учётные данные сотрудника ЭТП');

        return $this->success(new UserResource($employee), 'Данные сотрудника обновлены.');
    }
}
