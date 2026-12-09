<?php

namespace App\Http\Middleware;

use App\Admin\SiteResource;
use App\Models\User;
use App\Models\Workspace;
use Closure;
use Illuminate\Foundation\Vite;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Inertia\Inertia;
use Sunrice\Admin\Assets\AdminAssets;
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

        if (($upload = $this->uploadOptions($request)) === null) {
            return $next($request);
        }

        $request->attributes->set('easyhost.zip', $upload);
        Inertia::transformComponentUsing(static fn (string $component): string => $component === 'Resources/Edit' ? 'EasyHost/Sites/Edit' : $component);

        try {
            return $next($request);
        } finally {
            Inertia::transformComponentUsing(null);
        }
    }

    /** @return array<string, mixed>|null */
    private function uploadOptions(Request $request): ?array
    {
        $creating = $request->routeIs('sunrice.admin.sites.create');
        if (! $creating && (! $request->routeIs('sunrice.admin.sites.edit') || $request->query('standard_editor') === '1')) {
            return null;
        }

        $panel = app(Panel::class);
        $user = $request->user($panel->getGuard());
        if (! $user instanceof User || ! $user->can('sites.deploy') || ! $panel->getResources()['sites']->allows($user, $creating ? 'create' : 'update')) {
            return null;
        }

        $maxMb = (int) config('easyhost.max_upload_mb');
        if ($creating) {
            return [
                'url' => route('sunrice.admin.sites.zip.store', absolute: false),
                'maxMb' => $maxMb,
                'workspaces' => SiteResource::scopeWorkspaces(Workspace::query())->orderBy('name')->get(['id', 'name'])
                    ->map(fn (Workspace $workspace): array => ['value' => (string) $workspace->id, 'label' => $workspace->name, 'group' => null])->all(),
            ];
        }

        $build = AdminAssets::BUILD_DIRECTORY;
        $manifest = public_path($build.'/manifest.json');
        $entry = 'resources/js/pages/Resources/Edit.tsx';
        $file = File::exists($manifest) ? (File::json($manifest)[$entry]['file'] ?? null) : null;
        if (! is_string($file) || ! preg_match('#\Aassets/[a-zA-Z0-9_-]+\.js\z#', $file) || ! is_file(public_path($build.'/'.$file))) {
            return null;
        }

        $vite = (new Vite)->useBuildDirectory($build)->useHotFile(public_path($build.'/hot'));

        return [
            'url' => route('sunrice.admin.sites.zip.update', ['site' => $request->route('record')], absolute: false),
            'maxMb' => $maxMb,
            'editorUrl' => $vite->asset($entry),
            'standardEditorUrl' => route('sunrice.admin.sites.edit', ['record' => $request->route('record'), 'standard_editor' => 1], absolute: false),
        ];
    }
}
