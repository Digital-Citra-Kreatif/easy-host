<?php

use App\Http\Controllers\McpOAuthController;
use App\Http\Controllers\PreviewController;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Route;

// Local-dev preview serving when Caddy isn't running (disabled in production).
if (config('easyhost.serve_previews')) {
    Route::domain('{subdomain}.'.config('easyhost.preview_domain'))
        ->where(['subdomain' => '[a-z0-9-]+'])
        ->group(function () {
            Route::get('/{path?}', [PreviewController::class, 'show'])
                ->where('path', '.*')
                ->name('easyhost.preview');
        });
}

// MCP OAuth 2.1 + PKCE discovery, Dynamic Client Registration, consent, and token exchange.
if (config('sunrice-admin.ai.enabled', true) !== false) {
    Route::withoutMiddleware([ValidateCsrfToken::class])->group(function () {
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
    });

    Route::get('/oauth/authorize', [McpOAuthController::class, 'showAuthorize'])
        ->name('mcp.oauth.authorize');
    Route::post('/oauth/authorize', [McpOAuthController::class, 'approveAuthorize'])
        ->name('mcp.oauth.authorize.approve');
}

Route::redirect('/', '/admin');
