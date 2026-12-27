<?php

use App\Http\Middleware\EnsureActiveAccount;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');

        $middleware->alias([
            'active.account' => EnsureActiveAccount::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request): bool => $request->is('api/*') || $request->expectsJson()
        );

        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $exception, Request $request) {
            if ($request->is('api/*') && preg_match('/^([A-Z_]+): (.+)$/u', $exception->getMessage(), $parts)) {
                return response()->json(['code' => $parts[1], 'message' => $parts[2]], 409);
            }
        });

        $exceptions->render(function (ValidationException $exception, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            return response()->json([
                'message' => 'البيانات المدخلة غير صالحة.',
                'code' => 'VALIDATION_ERROR',
                'errors' => $exception->errors(),
            ], $exception->status);
        });

        $exceptions->render(function (AuthenticationException $exception, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            return response()->json([
                'message' => 'يرجى تسجيل الدخول للمتابعة.',
                'code' => 'UNAUTHENTICATED',
            ], 401);
        });

        $exceptions->render(function (TooManyRequestsHttpException $exception, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            return response()->json([
                'message' => 'تم إرسال محاولات كثيرة. يرجى الانتظار ثم المحاولة مجددًا.',
                'code' => 'RATE_LIMITED',
            ], 429, $exception->getHeaders());
        });

        $exceptions->render(function (NotFoundHttpException $exception, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            return response()->json([
                'message' => 'المورد المطلوب غير موجود.',
                'code' => 'NOT_FOUND',
            ], 404);
        });
    })->create();
