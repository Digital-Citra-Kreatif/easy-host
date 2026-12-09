<?php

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

Route::redirect('/', '/admin');
