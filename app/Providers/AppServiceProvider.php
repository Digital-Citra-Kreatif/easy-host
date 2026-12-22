<?php

namespace App\Providers;

use App\Models\Site;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Permit only the configured preview hosts as frames, never as script origins.
        $origin = (new Site(['subdomain' => 'preview']))->url();
        $frames = config('sunrice-admin.security.csp.sources.frame-src', []);
        config(['sunrice-admin.security.csp.sources.frame-src' => [
            ...(array) $frames, str_replace('://preview.', '://*.', $origin),
        ]]);
    }
}
