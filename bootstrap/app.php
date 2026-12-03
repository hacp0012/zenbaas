<?php

use App\Http\Middleware\AuthenticateMcpApp;
use App\Http\Middleware\AuthenticatePushSender;
use App\Http\Middleware\ConfigurePasskeysForRequest;
use App\Http\Middleware\DynamicCors;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Http\Middleware\EnsureUserNotSuspended;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RecordAppActivityLog;
use App\Http\Middleware\VerifyApiKey;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Inertia\Inertia;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');

        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        $middleware->web(append: [
            ConfigurePasskeysForRequest::class,
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);

        $middleware->alias([
            'admin' => EnsureUserIsAdmin::class,
            'not_suspended' => EnsureUserNotSuspended::class,
            'zenbase.log' => RecordAppActivityLog::class,
            'zenbase.cors' => DynamicCors::class,
            'zenbase.apikey' => VerifyApiKey::class,
            'zenbase.pushsender' => AuthenticatePushSender::class,
            'zenbase.mcp' => AuthenticateMcpApp::class,
        ]);

        // Ensure tenant app resolution runs before ThrottleRequests so per-app rate limits apply
        $middleware->prependToPriorityList(ThrottleRequests::class, VerifyApiKey::class);
        $middleware->prependToPriorityList(ThrottleRequests::class, AuthenticatePushSender::class);
        $middleware->prependToPriorityList(ThrottleRequests::class, AuthenticateMcpApp::class);
        $middleware->prependToPriorityList(VerifyApiKey::class, DynamicCors::class);
        $middleware->prependToPriorityList(AuthenticatePushSender::class, DynamicCors::class);
        $middleware->prependToPriorityList(DynamicCors::class, RecordAppActivityLog::class);
        $middleware->prependToPriorityList(AuthenticateMcpApp::class, RecordAppActivityLog::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->is('mcp') || $request->is('mcp/*') || $request->expectsJson(),
        );

        $exceptions->render(function (PostTooLargeException $exception, Request $request) {
            if (! ($request->is('api/*') || $request->is('mcp') || $request->is('mcp/*') || $request->expectsJson())) {
                return null;
            }

            $postMaxSize = (string) ini_get('post_max_size');
            $uploadMaxFilesize = (string) ini_get('upload_max_filesize');
            $appMaxUploadMb = max(1, min(2048, (int) config('zenbase.storage.max_upload_mb', 100)));

            return response()->json([
                'data' => null,
                'error' => "Requête trop volumineuse : le serveur PHP limite actuellement la taille POST à {$postMaxSize} (upload_max_filesize={$uploadMaxFilesize}, limite applicative={$appMaxUploadMb} Mo).",
                'meta' => [
                    'php_post_max_size' => $postMaxSize,
                    'php_upload_max_filesize' => $uploadMaxFilesize,
                    'app_max_upload_mb' => $appMaxUploadMb,
                ],
            ], 413);
        });

        $exceptions->render(function (NotFoundHttpException $exception, Request $request) {
            if ($request->is('api/*') || $request->is('mcp') || $request->is('mcp/*') || $request->expectsJson()) {
                return null;
            }

            return Inertia::render('errors/not-found', [
                'status' => 404,
                'path' => $request->path(),
            ])->toResponse($request)->setStatusCode(404);
        });
    })->create();
