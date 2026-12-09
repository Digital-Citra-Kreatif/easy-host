<?php

use App\Http\Controllers\McpOAuthController;
use App\Http\Controllers\PreviewController;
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

// Browser-facing MCP OAuth consent screen (requires session + CSRF via `web` middleware).
if (config('sunrice-admin.ai.enabled', true) !== false) {
    Route::get('/oauth/authorize', [McpOAuthController::class, 'showAuthorize'])
        ->name('mcp.oauth.authorize');
    Route::post('/oauth/authorize', [McpOAuthController::class, 'approveAuthorize'])
        ->name('mcp.oauth.authorize.approve');
}

Route::redirect('/', '/admin');
