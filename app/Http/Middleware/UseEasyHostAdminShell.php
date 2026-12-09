<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

final class UseEasyHostAdminShell
{
    public function handle(Request $request, Closure $next): Response
    {
        $script = public_path('easy-host/preview-tabs.js');
        if (is_file($script) && ($hash = hash_file('sha256', $script)) !== false) {
            $version = substr($hash, 0, 12);
            $request->attributes->set('easyhost.preview-tabs-version', $version);
            Inertia::version(Inertia::getVersion().'-'.$version);
            Inertia::setRootView('admin.shell');
        }

        return $next($request);
    }
}
