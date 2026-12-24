<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Deployment;
use App\Models\Site;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Sunrice\Admin\Panel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Read-only REST API for scripts: the data of the MCP tools list_sites, list_deployments
 * and download_site, with the same access tokens and workspace limits. See docs/API.md.
 */
final class SiteApiController extends Controller
{
    /** Taken off next_updated_since, so a save that was still committing is seen by the next sync. */
    private const SYNC_OVERLAP_SECONDS = 60;

    public function index(Request $request): JsonResponse
    {
        $user = $this->viewer();
        $input = $request->validate([
            'search' => ['nullable', 'string', 'max:200'],
            'workspace' => ['nullable', 'string', 'max:255'],
            'updated_since' => ['nullable', 'date'],
            'after' => ['nullable', 'integer', 'min:0'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $limit = (int) ($input['limit'] ?? 50);
        $startedAt = now()->utc()->subSeconds(self::SYNC_OVERLAP_SECONDS);

        $query = $this->accessible($user);
        if (filled($input['workspace'] ?? null)) {
            $query->whereRelation('workspace', 'slug', trim($input['workspace']));
        }
        if (filled($input['search'] ?? null)) {
            $like = '%'.trim($input['search']).'%';
            $query->where(fn (Builder $q) => $q->whereLike('name', $like)->orWhereLike('subdomain', $like)
                ->orWhereLike('description', $like)->orWhereLike('visual_style', $like));
        }
        if (filled($input['updated_since'] ?? null)) {
            // Deleted sites are listed too (status "deleted"), so a copy can drop them.
            $query->withTrashed()->where('updated_at', '>=', Carbon::parse($input['updated_since'])->setTimezone(config('app.timezone')));
        }

        $total = (clone $query)->count();
        // Paged by id, not by offset: a site deleted or added between two pages never hides another.
        $sites = $query->with(['workspace:id,name,slug', 'currentDeployment.creator:id,name'])
            ->where('id', '>', (int) ($input['after'] ?? 0))
            ->orderBy('id')->limit($limit + 1)->get();
        $page = $sites->take($limit);

        return response()->json([
            'data' => $page->map(fn (Site $site): array => $this->site($site))->values(),
            'meta' => [
                'total' => $total,
                'limit' => $limit,
                'next_after' => $sites->count() > $limit ? $page->last()->id : null,
                'next_updated_since' => $startedAt->format('Y-m-d\TH:i:s\Z'),
            ],
        ]);
    }

    public function show(string $site): JsonResponse
    {
        $record = $this->find($this->viewer(), $site);
        $deployments = $record->deployments()->with('creator:id,name')->get();

        return response()->json(['data' => [
            ...$this->site($record),
            'deployments' => $deployments->map(fn (Deployment $d): array => $this->deployment($record, $d))->values(),
        ]]);
    }

    public function download(Request $request, string $site, DownloadController $downloads): BinaryFileResponse
    {
        $user = $this->viewer();
        // Not $user->can(): a read-only token refuses every ability but viewing, and downloading only
        // reads. The token's owner still needs the permission.
        abort_unless($user->isSuperAdmin() || $user->checkPermissionTo('sites.download'), 403, 'This user may not download sites.');
        $request->validate(['deployment' => ['nullable', 'integer', 'min:1']]);

        return $downloads->api($request, $this->find($user, $site));
    }

    /** @return array<string, mixed> */
    private function site(Site $site): array
    {
        $current = $site->trashed() ? null : $site->currentDeployment;

        return [
            ...$site->only('id', 'name', 'subdomain', 'description', 'visual_style'),
            ...$site->usageInfo(),
            'url' => $site->url(),
            'status' => $site->status(),
            'workspace' => $site->workspace?->only('id', 'name', 'slug'),
            'current_deployment_id' => $current?->id,
            'current_deployment' => $current ? $this->deployment($site, $current) : null,
            'created_at' => $site->created_at?->toIso8601ZuluString(),
            'updated_at' => $site->updated_at?->toIso8601ZuluString(),
            'deleted_at' => $site->deleted_at?->toIso8601ZuluString(),
        ];
    }

    /** @return array<string, mixed> */
    private function deployment(Site $site, Deployment $deployment): array
    {
        return [
            'id' => $deployment->id,
            'current' => $deployment->id === $site->current_deployment_id,
            'live' => $deployment->id === $site->current_deployment_id && $site->isLive(),
            ...$deployment->only('file_count', 'size_bytes', 'source', 'note', 'description', 'visual_style', 'changelog', 'changes'),
            'created_by' => $deployment->creator?->name,
            'created_at' => $deployment->created_at?->toIso8601ZuluString(),
            'download_url' => route('easyhost.api.sites.download', ['site' => $site->id, 'deployment' => $deployment->id]),
        ];
    }

    private function viewer(): User
    {
        $user = auth(app(Panel::class)->getGuard())->user();
        abort_unless($user instanceof User && $user->can('sites.view'), 403, 'This user may not view sites.');

        return $user;
    }

    /** @return Builder<Site> the sites in the user's workspaces (super admins: all) */
    private function accessible(User $user): Builder
    {
        $ids = $user->workspaceIds();

        return Site::query()->withUsage()->when($ids !== null, fn (Builder $q) => $q->whereIn('workspace_id', $ids));
    }

    /** By id, or else by subdomain (which may be all digits too). */
    private function find(User $user, string $identifier): Site
    {
        $site = ctype_digit($identifier) ? $this->accessible($user)->find((int) $identifier) : null;
        $site ??= $this->accessible($user)->where('subdomain', strtolower($identifier))->first();
        abort_if($site === null, 404, 'Site not found in your workspaces.');

        return $site;
    }
}
