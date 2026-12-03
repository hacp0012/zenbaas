<?php

use App\Http\Controllers\Mcp\McpOAuthController;
use App\Http\Middleware\McpOAuthCors;
use App\Mcp\Servers\ZenbaseAppServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;

// Streamable HTTP MCP endpoints:
// 1. Generic `/mcp` (app selected via OAuth consent screen or resolved by `zb_sec_...`)
// 2. Scoped `/mcp/{app}` (pre-selects & pins the target app in OAuth consent + token checks)
Mcp::web('/mcp', ZenbaseAppServer::class)
    ->middleware(['zenbase.log', 'zenbase.mcp', 'throttle:zenbase-mcp'])
    ->name('mcp.app');

Mcp::web('/mcp/{app}', ZenbaseAppServer::class)
    ->whereUuid('app')
    ->middleware(['zenbase.log', 'zenbase.mcp', 'throttle:zenbase-mcp'])
    ->name('mcp.app.scoped');

// Native OAuth 2.1 Discovery (RFC 9728 & RFC 8414), DCR (RFC 7591), Token & Revocation
Route::middleware([McpOAuthCors::class])->group(function (): void {
    Route::get('/.well-known/oauth-protected-resource', [McpOAuthController::class, 'protectedResourceMetadata'])
        ->name('mcp.oauth.protected-resource');

    Route::get('/.well-known/oauth-protected-resource/{path}', [McpOAuthController::class, 'protectedResourceMetadata'])
        ->where('path', '.*')
        ->name('mcp.oauth.protected-resource.nested');

    Route::get('/.well-known/oauth-authorization-server', [McpOAuthController::class, 'authorizationServerMetadata'])
        ->name('mcp.oauth.authorization-server');

    Route::get('/.well-known/oauth-authorization-server/{path}', [McpOAuthController::class, 'authorizationServerMetadata'])
        ->where('path', '.*')
        ->name('mcp.oauth.authorization-server.nested');

    Route::options('/.well-known/{path}', static fn () => response('', 204))
        ->where('path', '.*');

    Route::options('/oauth/{path}', static fn () => response('', 204))
        ->where('path', 'register|token|revoke');

    Route::post('/oauth/register', [McpOAuthController::class, 'register'])
        ->middleware(['throttle:zenbase-mcp-oauth'])
        ->name('mcp.oauth.register');

    Route::post('/oauth/token', [McpOAuthController::class, 'token'])
        ->middleware(['throttle:zenbase-mcp-oauth'])
        ->name('mcp.oauth.token');

    Route::post('/oauth/revoke', [McpOAuthController::class, 'revoke'])
        ->middleware(['throttle:zenbase-mcp-oauth'])
        ->name('mcp.oauth.revoke');
});
