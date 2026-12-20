<?php

use App\Http\Controllers\McpController;
use App\Http\Middleware\AuthenticateMcp;
use App\Http\Middleware\AuthenticateToken;
use App\Http\Middleware\EnsureTokenAbility;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // MCP の保護されたリソースのメタデータ (RFC 9728)。セッションを使わないので、web のグループに入れない
        then: function () {
            Illuminate\Support\Facades\Route::get('/.well-known/oauth-protected-resource/api/mcp', [McpController::class, 'protectedResource']);
            Illuminate\Support\Facades\Route::get('/.well-known/oauth-protected-resource', [McpController::class, 'protectedResource']);
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');
        $middleware->alias([
            'auth.token' => AuthenticateToken::class,
            'auth.mcp' => AuthenticateMcp::class,
            'ability' => EnsureTokenAbility::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
