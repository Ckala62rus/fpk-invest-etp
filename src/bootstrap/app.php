<?php

use App\Exceptions\DomainException;
use App\Http\Middleware\EnsureUserHasRole;
use App\Support\Api\ApiJsonResponse;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            if (app()->environment('local', 'testing')) {
                require __DIR__.'/../routes/test_api_route.php';
            }
        },
    )
    ->withBroadcasting(
        __DIR__.'/../routes/channels.php',
        [
            'prefix' => 'api',
            'middleware' => ['api', 'auth:sanctum'],
        ],
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // За reverse-proxy (deploy gateway) нужен X-Forwarded-Proto, иначе cookies/HTTPS ломаются
        $middleware->trustProxies(at: '*');
        $middleware->statefulApi();
        $middleware->alias([
            'role' => EnsureUserHasRole::class,
        ]);
    })
    ->withSchedule(function (Schedule $schedule): void {
        $schedule->job(new \App\Jobs\SendAuctionRemindersJob)->everyFifteenMinutes();
        $schedule->job(new \App\Jobs\SendAuctionInviteScheduleJob)->hourly();
        $schedule->job(new \App\Jobs\FinishIdleAuctionsJob)->everyMinute();
        $schedule->job(new \App\Jobs\StartScheduledAuctionsJob)->everyMinute();
        $schedule->job(new \App\Jobs\FinishExpiredRfpsJob)->everyMinute();
        $schedule->job(new \App\Jobs\CreateEvaluationSurveysJob)->daily();
        $schedule->job(new \App\Jobs\SendEvaluationRemindersJob)->daily();
        $schedule->job(new \App\Jobs\PurgeOldProposalsJob)->daily();
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontReport(DomainException::class);

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );

        $exceptions->renderable(function (ValidationException $e, Request $request) {
            if ($request->is('api/*')) {
                $first = collect($e->errors())->flatten()->first();

                return ApiJsonResponse::error(
                    is_string($first) && $first !== ''
                        ? $first
                        : 'Проверьте правильность заполнения полей.',
                    422,
                    $e->errors(),
                );
            }
        });

        $exceptions->renderable(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*')) {
                return ApiJsonResponse::error($e->getMessage() ?: 'Требуется авторизация.', 401);
            }
        });

        $exceptions->renderable(function (AccessDeniedHttpException $e, Request $request) {
            if ($request->is('api/*')) {
                return ApiJsonResponse::error($e->getMessage() ?: 'Доступ запрещён.', 403);
            }
        });

        $exceptions->renderable(function (ModelNotFoundException $e, Request $request) {
            if ($request->is('api/*')) {
                return ApiJsonResponse::error('Ресурс не найден.', 404);
            }
        });

        $exceptions->renderable(function (NotFoundHttpException $e, Request $request) {
            if ($request->is('api/*')) {
                $message = trim((string) $e->getMessage());

                return ApiJsonResponse::error(
                    $message !== '' ? $message : 'Resource not found',
                    404,
                );
            }
        });

        $exceptions->renderable(function (DomainException $e, Request $request) {
            if ($request->is('api/*')) {
                return ApiJsonResponse::error(
                    $e->getMessage(),
                    $e->statusCode(),
                    $e->errors(),
                );
            }
        });
    })->create();
