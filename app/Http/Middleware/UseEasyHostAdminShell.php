<?php

namespace App\Http\Middleware;

use App\Admin\SiteResource;
use App\Models\User;
use App\Models\Workspace;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Sunrice\Admin\Panel;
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

        if (($editor = $this->editorOptions($request)) === null) {
            return $next($request);
        }

        // The site form's own page (public/easy-host/site-zip.js): main fields, the sidebar, and ZIP uploads.
        $request->attributes->set('easyhost.zip', $editor);
        Inertia::transformComponentUsing(static fn (string $component): string => $component === 'Resources/Edit' ? 'EasyHost/Sites/Edit' : $component);

        try {
            return $next($request);
        } finally {
            Inertia::transformComponentUsing(null);
        }
    }

    /**
     * What the site page needs besides the stock form: the Workspace select's options (the
     * user's workspaces) and, for deployers, where a ZIP goes. Null keeps the stock editor:
     * another page, a user who may not create or update sites, or ?standard_editor=1.
     *
     * @return array<string, mixed>|null
     */
    private function editorOptions(Request $request): ?array
    {
        if ($request->query('standard_editor') === '1') {
            return null;
        }
        $creating = $request->routeIs('sunrice.admin.sites.create');
        if (! $creating && ! $request->routeIs('sunrice.admin.sites.edit')) {
            return null;
        }

        $panel = app(Panel::class);
        $user = $request->user($panel->getGuard());
        if (! $user instanceof User || ! $panel->getResources()['sites']->allows($user, $creating ? 'create' : 'update')) {
            return null;
        }

        $url = null;
        if ($user->can('sites.deploy')) {
            $url = $creating
                ? route('sunrice.admin.sites.zip.store', absolute: false)
                : route('sunrice.admin.sites.zip.update', ['site' => $request->route('record')], absolute: false);
        }

        return [
            'url' => $url,
            'maxMb' => (int) config('easyhost.max_upload_mb'),
            'workspaces' => SiteResource::scopeWorkspaces(Workspace::query())->orderBy('name')->get(['id', 'name'])
                ->map(fn (Workspace $workspace): array => ['value' => (string) $workspace->id, 'label' => $workspace->name, 'group' => null])->all(),
        ];
    }
}
