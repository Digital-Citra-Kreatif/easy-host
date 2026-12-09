<?php

declare(strict_types=1);

namespace App\Providers;

use App\Admin\SiteResource;
use App\Admin\WorkspaceResource;
use App\Ai\Tools\DeploySite;
use App\Ai\Tools\DownloadSite;
use App\Ai\Tools\ListDeployments;
use App\Http\Controllers\DownloadController;
use App\Models\Deployment;
use App\Models\Site;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Support\Facades\Route;
use Sunrice\Admin\Dashboard\Widget;
use Sunrice\Admin\Panel;
use Sunrice\Admin\PanelProvider;
use Sunrice\Admin\Permissions\Permission;

final class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->path('admin')
            ->brand((string) config('app.name', 'Easy Host'))
            ->mediaLibrary(false)
            ->resources(SiteResource::class, WorkspaceResource::class)
            ->permissions(
                Permission::make('sites.deploy', 'Deploy static builds to sites', 'Sites')->short('Deploy'),
                Permission::make('sites.download', 'Download site builds as ZIP', 'Sites')->short('Download'),
            )
            ->defaultRole('member', [
                'sunrice.access',
                'sunrice.ai.connect',
                'sites.*',
                'workspaces.view',
            ])
            ->routes(function () {
                Route::get('sites/{site}/download', [DownloadController::class, 'panel'])
                    ->name('sites.download')
                    ->whereNumber('site');
            })
            ->widgets(
                Widget::stat('easyhost.sites-total')
                    ->title('Total sites')
                    ->icon('globe')
                    ->sort(10)
                    ->link('sites', 'All sites')
                    ->permission('sites.view')
                    ->data(function (Authorizable $user): array {
                        $ids = $user instanceof User ? $user->workspaceIds() : [];
                        $count = Site::query()
                            ->when($ids !== null, fn ($q) => $q->whereIn('workspace_id', $ids))
                            ->count();

                        return [
                            'value' => $count,
                            'description' => 'Hosted on *.'.config('easyhost.preview_domain'),
                        ];
                    }),
                Widget::stat('easyhost.sites-live')
                    ->title('Live previews')
                    ->icon('radio')
                    ->sort(20)
                    ->link('sites?published=1', 'View live')
                    ->permission('sites.view')
                    ->data(function (Authorizable $user): array {
                        $ids = $user instanceof User ? $user->workspaceIds() : [];
                        $count = Site::query()
                            ->when($ids !== null, fn ($q) => $q->whereIn('workspace_id', $ids))
                            ->where('published', true)
                            ->whereNotNull('current_deployment_id')
                            ->count();

                        return [
                            'value' => $count,
                            'description' => 'Accessible online with noindex',
                        ];
                    }),
                Widget::stat('easyhost.workspaces-total')
                    ->title('Workspaces')
                    ->icon('users-round')
                    ->sort(30)
                    ->link('workspaces', 'View workspaces')
                    ->permission('workspaces.view')
                    ->data(function (Authorizable $user): array {
                        $ids = $user instanceof User ? $user->workspaceIds() : [];
                        $count = Workspace::query()
                            ->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))
                            ->count();

                        return [
                            'value' => $count,
                            'description' => 'Teams & client groups you can access',
                        ];
                    }),
                Widget::cards('easyhost.getting-started')
                    ->title('Deploy with Easy Host')
                    ->description('Build HTML, CSS, and JS locally, then publish client previews through MCP or manage them here.')
                    ->icon('sparkles')
                    ->span(3)
                    ->sort(40)
                    ->everyone()
                    ->data(fn (Authorizable $user): array => [
                        'cards' => [
                            [
                                'title' => '1. Connect your AI agent',
                                'text' => 'Add /mcp in Claude, Cursor, or Antigravity to sign in with OAuth — or create a manual API token.',
                                'url' => $user->can('sunrice.ai.connect') ? 'ai' : null,
                                'icon' => 'key-round',
                            ],
                            [
                                'title' => '2. Host from local',
                                'text' => 'Ask your agent: "host this project using easyhost" to get a private noindex preview URL.',
                                'url' => $user->can('sites.view') ? 'sites' : null,
                                'icon' => 'rocket',
                            ],
                            [
                                'title' => '3. Manage & export',
                                'text' => 'Publish or unpublish, clone, roll back deployments, or download any build as a ZIP.',
                                'url' => $user->can('workspaces.view') ? 'workspaces' : null,
                                'icon' => 'folder-archive',
                            ],
                        ],
                    ]),
                Widget::list('easyhost.deployments-recent')
                    ->title('Recent deployments')
                    ->description('Latest builds pushed via MCP or cloned in the panel.')
                    ->icon('rocket')
                    ->span(2)
                    ->sort(50)
                    ->link('sites', 'All sites')
                    ->empty('No deployments yet. Ask your AI agent to host a local folder.')
                    ->permission('sites.view')
                    ->data(function (Authorizable $user): array {
                        $ids = $user instanceof User ? $user->workspaceIds() : [];
                        $deployments = Deployment::query()
                            ->with(['site.workspace', 'creator'])
                            ->whereHas('site', fn ($q) => $q->when($ids !== null, fn ($w) => $w->whereIn('workspace_id', $ids)))
                            ->latest('id')
                            ->limit(8)
                            ->get();

                        return [
                            'rows' => $deployments->map(fn (Deployment $d) => [
                                'title' => $d->site?->name ?? 'Deleted site',
                                'meta' => implode(' · ', array_filter([
                                    $d->site?->subdomain,
                                    "#{$d->id}",
                                    "{$d->file_count} files",
                                    $d->humanSize(),
                                    $d->creator?->name,
                                ])),
                                'url' => $d->site && ! $d->site->trashed() ? "sites/{$d->site->id}/edit" : null,
                                'badge' => $d->site?->isLive() && $d->site->current_deployment_id === $d->id ? 'Live' : ucfirst($d->source),
                                'tone' => $d->site?->isLive() && $d->site->current_deployment_id === $d->id ? 'success' : 'neutral',
                                'at' => $d->created_at?->toIso8601String(),
                            ])->all(),
                        ];
                    }),
            )
            ->tools(
                DeploySite::class,
                DownloadSite::class,
                ListDeployments::class,
            )
            ->aiInstructions(<<<'MD'
### Hosting static sites with Easy Host

- **Deploy a local project**:
  1. If the project has a build step (Vite, Astro, Next static export, etc.), run the build locally first so you have a static output folder containing `index.html` (e.g. `dist/` or `build/`). For plain HTML/CSS/JS, use the folder containing `index.html`.
  2. Call `deploy_site` with `name` (and optional `subdomain`, `workspace`, `note`) for a new site, or `site` (id or subdomain) to update an existing site.
  3. Run the shell command returned by `deploy_site` (replacing `<BUILD_DIR>` with the folder containing `index.html`).
  4. Report the preview URL back to the user. All previews are automatically `noindex` with `robots.txt` blocking search engines.
- **Manage sites**: use `list_records` / `get_record` / `save_record` / `delete_record` on `sites`, and `run_action` on `sites` for `publish`, `unpublish`, `clone`, and `rollback`.
- **Inspect deployments**: use `list_deployments`.
- **Download a site as ZIP**: use `download_site` to get a temporary signed download URL and `curl` command.
MD);
    }
}
