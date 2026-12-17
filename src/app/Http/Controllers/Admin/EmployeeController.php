<?php

namespace App\Http\Controllers\Admin;

use App\Enums\EntityType;
use App\Enums\UserStatus;
use App\Http\Controllers\ApiController;
use App\Http\Requests\Api\Admin\StoreEmployeeRequest;
use App\Http\Requests\Api\Admin\UpdateEmployeeCredentialsRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Models\UserProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class EmployeeController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $query = User::query()
            ->where('account_type', 'employee')
            ->with(['roles', 'profile'])
            ->orderBy('login');

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($builder) use ($search): void {
                $builder->where('login', 'ilike', "%{$search}%")
                    ->orWhere('email', 'ilike', "%{$search}%")
                    ->orWhereHas('profile', fn ($profile) => $profile->where('name', 'ilike', "%{$search}%"));
            });
        }

        $items = $query->paginate(min(max((int) $request->query('per_page', 20), 1), 100));
        $items->through(static fn (User $employee): array => (new UserResource($employee))->resolve());

        return $this->paginated($items, 'Список сотрудников.');
    }

    public function store(StoreEmployeeRequest $request): JsonResponse
    {
        /** @var User $employee */
        $employee = DB::transaction(function () use ($request): User {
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

            UserProfile::query()->updateOrCreate(
                ['user_id' => $employee->id],
                [
                    'entity_type' => EntityType::Individual,
                    'name' => $request->validated('name'),
                ],
            );

            $employee->load(['roles', 'profile']);

            activity('user')
                ->causedBy($request->user())
                ->performedOn($employee)
                ->event('employee_created')
                ->withProperties([
                    'name' => $employee->profile?->name,
                    'roles' => $employee->getRoleNames()->values()->all(),
                ])
                ->log('Создан сотрудник ЭТП');

            return $employee;
        });

        return $this->created(new UserResource($employee), 'Сотрудник создан.');
    }

    /**
     * Обновляет учётные данные и ФИО внутреннего сотрудника.
     *
     * @throws NotFoundHttpException
     */
    public function update(UpdateEmployeeCredentialsRequest $request, User $employee): JsonResponse
    {
        if ($employee->account_type !== 'employee') {
            throw new NotFoundHttpException('Сотрудник не найден.');
        }

        $employee = DB::transaction(function () use ($request, $employee): User {
            $before = [
                ...$employee->only(['login', 'email']),
                'name' => $employee->profile?->name,
            ];

            $employee->update($request->safe()->only(['login', 'email']));

            UserProfile::query()->updateOrCreate(
                ['user_id' => $employee->id],
                [
                    'entity_type' => EntityType::Individual,
                    'name' => $request->validated('name'),
                ],
            );

            $employee->load(['roles', 'profile']);

            activity('user')
                ->causedBy($request->user())
                ->performedOn($employee)
                ->event('employee_updated')
                ->withProperties([
                    'before' => $before,
                    'after' => [
                        ...$employee->only(['login', 'email']),
                        'name' => $employee->profile?->name,
                    ],
                ])
                ->log('Обновлены данные сотрудника ЭТП');

            return $employee;
        });

        return $this->success(new UserResource($employee), 'Данные сотрудника обновлены.');
    }
}
