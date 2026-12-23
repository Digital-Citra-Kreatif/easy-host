<?php

use App\Http\Controllers\DeployController;
use App\Http\Controllers\DownloadController;
use App\Http\Controllers\SiteApiController;
use Illuminate\Support\Facades\Route;
use Sunrice\Admin\Http\Middleware\AuthenticateAiToken;

Route::post('deploy/{token}', [DeployController::class, 'upload'])
    ->name('easyhost.api.deploy')
    ->where('token', '[a-f0-9]{64}')
    ->middleware('throttle:30,1');

Route::get('sites/{site}/download', [DownloadController::class, 'signed'])
    ->name('easyhost.sites.signed-download')
    ->whereNumber('site')
    ->middleware('signed');

// Read-only REST API: the panel's access tokens (AI access page) and per-token limits, as on /mcp.
if (config('sunrice-admin.ai.enabled', true) !== false) {
    Route::prefix('v1')
        ->middleware(['throttle:sunrice-ai-preauth', AuthenticateAiToken::class, 'throttle:sunrice-ai'])
        ->name('easyhost.api.')
        ->group(function (): void {
            Route::get('sites', [SiteApiController::class, 'index'])->name('sites.index');
            Route::get('sites/{site}', [SiteApiController::class, 'show'])->name('sites.show');
            Route::get('sites/{site}/download', [SiteApiController::class, 'download'])->name('sites.download');
        });
}
