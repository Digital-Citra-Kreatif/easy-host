<?php

namespace App\Http\Middleware;

use App\Admin\SiteResource;
use App\Models\Site;
use App\Models\User;
use App\Models\Workspace;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Sunrice\Admin\Panel;
use Sunrice\Admin\Resources\RegisteredResource;
use Sunrice\Admin\Resources\Tables\Action;
use Symfony\Component\HttpFoundation\Response;

final class UseEasyHostAdminShell
{
    /** The request attribute holding the site page's options, shared with the page as `easyhostSite`. */
    public const OPTIONS = 'easyhost.site-page';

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

        // The site form's own page (public/easy-host/site-zip.js): main fields, the sidebar, ZIP uploads
        // and the deployments, where choosing an older one rolls back to it.
        $request->attributes->set(self::OPTIONS, $editor);
        Inertia::transformComponentUsing(static fn (string $component): string => $component === 'Resources/Edit' ? 'EasyHost/Sites/Edit' : $component);

        try {
            return $next($request);
        } finally {
            Inertia::transformComponentUsing(null);
        }
    }

    /** Whether this request shows the site page, which draws the Deployments card itself (SiteResource::aside()). */
    public static function drawsSitePage(Request $request): bool
    {
        return $request->attributes->get(self::OPTIONS) !== null;
    }

    /**
     * What the site page needs besides the stock form: the Workspace select's options (the
     * user's workspaces), for deployers where a ZIP goes, and on Edit the site's deployments.
     * Null keeps the stock editor: another page, a user who may not create or update sites,
     * or ?standard_editor=1.
     *
     * This runs before the panel's access check, and an error page carries what the panel
     * shares, so a user who can't use the panel gets nothing (their request ends in a 403).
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
        $resource = $panel->getResources()['sites'];
        if (! $user instanceof User || ! $user->can(Panel::ACCESS) || ! $resource->allows($user, $creating ? 'create' : 'update')) {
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
            'deployments' => $creating ? null : $this->deployments($resource, $user, $request->route('record')),
        ];
    }

    /**
     * The site's newest deployments for the page's Deployments card, and the URL of the list's
     * Roll back action, offered when it is there (visible, and the user may run it): choosing an
     * older deployment posts it there. Null when the site isn't one of the user's (the page 404s).
     *
     * @return array{url: string|null, current: int|null, items: list<array{id: int, label: string, meta: string, at: string, description: ?string, visual_style: ?string, changelog: ?string}>}|null
     */
    private function deployments(RegisteredResource $resource, User $user, mixed $key): ?array
    {
        $site = is_string($key) || is_int($key) ? SiteResource::query()->find($key) : null;
        if (! $site instanceof Site) {
            return null;
        }
        $rollback = collect($resource->table()->getActions())->first(fn (Action $action): bool => $action->key === 'rollback' && ! $action->isBulk);
        $allowed = $rollback instanceof Action && ! $rollback->isUrl() && $rollback->isVisibleFor($site)
            && $resource->allows($user, $rollback->getAbility(), $site) && $rollback->allows($user, $site);

        return [
            'url' => $allowed ? route('sunrice.admin.sites.action', ['record' => $site->getKey(), 'action' => 'rollback'], absolute: false) : null,
            'current' => $site->current_deployment_id,
            'items' => array_map(fn (array $deployment): array => [
                ...$deployment,
                'at' => $deployment['at']->toIso8601String(),
            ], SiteResource::deploymentList($site)),
        ];
    }
}
