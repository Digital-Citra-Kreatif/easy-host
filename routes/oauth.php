<?php

use App\Http\Controllers\McpOAuthController;
use Illuminate\Support\Facades\Route;

// Stateless MCP OAuth 2.1 discovery, Dynamic Client Registration, and token exchange.
// Loaded outside the `web` middleware group (no session, cookies, or CSRF).
if (config('sunrice-admin.ai.enabled', true) !== false) {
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

    Route::post('/oauth/register', [McpOAuthController::class, 'register'])
        ->middleware('throttle:30,1')
        ->name('mcp.oauth.register');

    Route::post('/oauth/token', [McpOAuthController::class, 'token'])
        ->middleware('throttle:30,1')
        ->name('mcp.oauth.token');
}
