<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use App\Http\Middleware\ApplySeoRobots;
use App\Http\Middleware\HardenHttpResponses;
use App\Http\Middleware\PreventUnfinishedStoreAccess;
use App\Http\Middleware\RememberCartShoppingPage;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // PAYTR notifies the backend without a browser session or CSRF token.
        // Callback uses HMAC verification and is disabled until go-live tests.
        $middleware->validateCsrfTokens(except: ['odeme/paytr/bildirim', 'kargo/bildirim']);
        $middleware->web(append: [PreventUnfinishedStoreAccess::class, ApplySeoRobots::class, HardenHttpResponses::class, RememberCartShoppingPage::class]);
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('admin', 'admin/*') ? route('admin.login') : route('account.login'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['billing_tckn','account_password','edm_username','edm_password','edm_identifier']);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
