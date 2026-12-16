<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Admin\CloseProcedureAction;
use App\Actions\Admin\CreateAuctionFromRfpAction;
use App\Actions\Admin\CreateProcedureAction;
use App\Actions\Admin\DeleteProcedureAction;
use App\Actions\Admin\PublishProcedureAction;
use App\Actions\Admin\RestoreProcedureAction;
use App\Actions\Admin\UpdateProcedureAction;
use App\Contracts\ProcedureRepositoryInterface;
use App\DTOs\ProcedureFilterDTO;
use App\Exceptions\DomainException;
use App\Http\Controllers\ApiController;
use App\Http\Requests\Api\Admin\ListProceduresRequest;
use App\Http\Requests\Api\Admin\StoreProcedureRequest;
use App\Http\Requests\Api\Admin\UpdateProcedureRequest;
use App\Http\Resources\ProcedureResource;
use App\Models\Procedure;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Админский CRUD ТЗП (торгово-закупочных процедур) ЭТП.
 *
 * Фазы 5.1 / 5.7 / 5.8: черновики, публикация, soft delete и restore.
 * Роли: super_admin | trade_admin (запись); auditor — чтение.
 * trade_admin может работать со всеми процедурами.
 * Удаление/восстановление — только super_admin (по матрице permissions).
 */
class ProcedureController extends ApiController
{
    private readonly ProcedureRepositoryInterface $procedures;

    private readonly CloseProcedureAction $closeProcedure;

    private readonly CreateProcedureAction $createProcedure;

    private readonly CreateAuctionFromRfpAction $createAuctionFromRfp;

    private readonly UpdateProcedureAction $updateProcedure;

    private readonly PublishProcedureAction $publishProcedure;

    private readonly DeleteProcedureAction $deleteProcedure;

    private readonly RestoreProcedureAction $restoreProcedure;

    /**
     * @param  ProcedureRepositoryInterface  $procedures  Репозиторий
     * @param  CreateProcedureAction  $createProcedure  Создание черновика
     * @param  CreateAuctionFromRfpAction  $createAuctionFromRfp  Преобразование завершённого КП в аукцион
     * @param  UpdateProcedureAction  $updateProcedure  Обновление основных полей
     * @param  PublishProcedureAction  $publishProcedure  Публикация
     * @param  DeleteProcedureAction  $deleteProcedure  Soft delete
     * @param  RestoreProcedureAction  $restoreProcedure  Восстановление
     * @return void
     */
    public function __construct(
        ProcedureRepositoryInterface $procedures,
        CloseProcedureAction $closeProcedure,
        CreateProcedureAction $createProcedure,
        CreateAuctionFromRfpAction $createAuctionFromRfp,
        UpdateProcedureAction $updateProcedure,
        PublishProcedureAction $publishProcedure,
        DeleteProcedureAction $deleteProcedure,
        RestoreProcedureAction $restoreProcedure,
    ) {
        $this->procedures = $procedures;
        $this->closeProcedure = $closeProcedure;
        $this->createProcedure = $createProcedure;
        $this->createAuctionFromRfp = $createAuctionFromRfp;
        $this->updateProcedure = $updateProcedure;
        $this->publishProcedure = $publishProcedure;
        $this->deleteProcedure = $deleteProcedure;
        $this->restoreProcedure = $restoreProcedure;
    }

    /**
     * Постраничный список ТЗП в админке.
     *
     * @param  ListProceduresRequest  $request  Фильтры
     */
    public function index(ListProceduresRequest $request): JsonResponse
    {
        $paginator = $this->procedures->paginateAdmin(
            ProcedureFilterDTO::fromRequest($request),
        );

        $paginator->through(
            static fn (Procedure $procedure): array => (new ProcedureResource($procedure))->resolve(),
        );

        return $this->paginated($paginator, 'Список процедур.');
    }

    /**
     * Карточка ТЗП для администратора.
     *
     * @param  int  $procedure  ID процедуры
     *
     * @throws NotFoundHttpException|AccessDeniedHttpException
     */
    public function show(int $procedure): JsonResponse
    {
        $model = $this->procedures->findAdminById($procedure);

        if ($model === null) {
            throw new NotFoundHttpException('Процедура не найдена.');
        }

        $this->assertCanAccess($model);

        return $this->success(
            new ProcedureResource($model),
            'Процедура.',
        );
    }

    /**
     * Создаёт черновик ТЗП (КП или аукцион).
     *
     * @param  StoreProcedureRequest  $request  Валидированные данные
     */
    public function store(StoreProcedureRequest $request): JsonResponse
    {
        /** @var User $author */
        $author = $request->user();

        $data = $request->validated();

        if ($author->hasRole('trade_admin') && ! $author->hasRole('super_admin')) {
            $data['responsible_user_id'] = $author->id;
        }

        $procedure = $this->createProcedure->execute($data, $author);

        return $this->created(
            new ProcedureResource($procedure),
            'Черновик процедуры создан.',
        );
    }

    /**
     * Создаёт черновик аукциона на основании завершённого запроса предложений.
     *
     * @param  Procedure  $procedure  Исходный запрос предложений
     *
     * @throws AccessDeniedHttpException|DomainException
     */
    public function createAuctionFromRfp(Procedure $procedure): JsonResponse
    {
        $this->assertCanAccess($procedure);

        /** @var User $author */
        $author = request()->user();
        $auction = $this->createAuctionFromRfp->execute($procedure, $author);

        return $this->created(
            new ProcedureResource($auction),
            'Черновик аукциона создан по завершённому КП.',
        );
    }

    /**
     * Обновляет основные поля ТЗП (с записью в change log).
     *
     * @param  UpdateProcedureRequest  $request  Валидированные поля
     * @param  Procedure  $procedure  Целевая процедура
     *
     * @throws AccessDeniedHttpException|DomainException
     */
    public function update(UpdateProcedureRequest $request, Procedure $procedure): JsonResponse
    {
        $this->assertCanAccess($procedure);

        /** @var User $editor */
        $editor = $request->user();

        $updated = $this->updateProcedure->execute($procedure, $request->validated(), $editor);

        return $this->success(
            new ProcedureResource($updated),
            'Процедура обновлена.',
        );
    }

    /**
     * Необратимо закрывает процедуру вручную.
     *
     * @param  Procedure  $procedure  Целевая процедура
     *
     * @throws AccessDeniedHttpException|DomainException
     */
    public function close(Procedure $procedure): JsonResponse
    {
        $this->assertCanManage($procedure);

        /** @var User $closer */
        $closer = request()->user();
        $closed = $this->closeProcedure->execute($procedure, $closer);

        return $this->success(
            new ProcedureResource($closed),
            'Процедура закрыта вручную.',
        );
    }

    /**
     * Публикует черновик ТЗП и запускает рассылку.
     *
     * @param  Procedure  $procedure  Черновик
     *
     * @throws AccessDeniedHttpException|DomainException
     */
    public function publish(Procedure $procedure): JsonResponse
    {
        $this->assertCanAccess($procedure);

        /** @var User $publisher */
        $publisher = request()->user();

        $published = $this->publishProcedure->execute($procedure, $publisher);

        return $this->success(
            new ProcedureResource($published),
            'Процедура опубликована.',
        );
    }

    /**
     * Мягко удаляет процедуру (папка «удалённые»).
     *
     * @param  Procedure  $procedure  Целевая ТЗП
     *
     * @throws AccessDeniedHttpException|DomainException
     */
    public function destroy(Procedure $procedure): JsonResponse
    {
        $this->assertCanDelete($procedure);

        /** @var User $deleter */
        $deleter = request()->user();

        $this->deleteProcedure->execute($procedure, $deleter);

        return $this->success(
            null,
            'Процедура перемещена в удалённые.',
        );
    }

    /**
     * Восстанавливает процедуру из удалённых.
     *
     * @param  int  $procedure  ID (в т.ч. soft-deleted)
     *
     * @throws NotFoundHttpException|AccessDeniedHttpException|DomainException
     */
    public function restore(int $procedure): JsonResponse
    {
        $model = Procedure::withTrashed()->find($procedure);

        if ($model === null) {
            throw new NotFoundHttpException('Процедура не найдена.');
        }

        $this->assertCanDelete($model);

        /** @var User $restorer */
        $restorer = request()->user();

        $restored = $this->restoreProcedure->execute($model, $restorer);

        return $this->success(
            new ProcedureResource($restored),
            'Процедура восстановлена.',
        );
    }

    /**
     * Проверяет доступ к ТЗП для административных ролей.
     *
     * @param  Procedure  $procedure  Целевая процедура
     *
     * @throws AccessDeniedHttpException
     */
    private function assertCanAccess(Procedure $procedure): void
    {
        /** @var User|null $user */
        $user = request()->user();

        if ($user === null) {
            throw new AccessDeniedHttpException('Требуется аутентификация.');
        }

        if ($user->hasAnyRole(['super_admin', 'trade_admin', 'auditor'])) {
            return;
        }

        throw new AccessDeniedHttpException('Недостаточно прав для доступа к этой процедуре.');
    }

    /**
     * Проверяет право вручную закрывать процедуру.
     *
     * @param  Procedure  $procedure  Целевая процедура
     *
     * @throws AccessDeniedHttpException
     */
    private function assertCanManage(Procedure $procedure): void
    {
        /** @var User|null $user */
        $user = request()->user();

        if ($user === null || ! $user->hasAnyRole(['super_admin', 'trade_admin'])) {
            throw new AccessDeniedHttpException('Закрывать процедуры могут только super_admin и trade_admin.');
        }
    }

    /**
     * Удаление/восстановление — только super_admin (матрица RBAC).
     *
     * @param  Procedure  $procedure  Целевая процедура
     *
     * @throws AccessDeniedHttpException
     */
    private function assertCanDelete(Procedure $procedure): void
    {
        /** @var User|null $user */
        $user = request()->user();

        if ($user === null || ! $user->hasRole('super_admin')) {
            throw new AccessDeniedHttpException('Удалять и восстанавливать процедуры может только super_admin.');
        }
    }
}
