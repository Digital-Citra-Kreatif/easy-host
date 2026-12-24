<?php

declare(strict_types=1);

namespace App\Ai\Tools;

use App\Models\Deployment;
use App\Models\Site;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Sunrice\Admin\Ai\Tool;
use Sunrice\Admin\Panel;

#[IsReadOnly]
#[Description('List deployments of a site, newest first, with description, visual_style, changelog and file changes per version. Compare these snapshots without downloading any ZIP.')]
final class ListDeployments extends Tool
{
    protected string $name = 'list_deployments';

    public function handle(Request $request): Response
    {
        if (! $this->can('sites.view')) {
            return $this->denied('view sites');
        }

        $user = $this->user();
        if (! $user) {
            return Response::error('No authenticated user.');
        }

        $identifier = trim((string) $request->get('site', ''));
        if ($identifier === '') {
            return Response::error('Provide "site" (id or subdomain).');
        }

        $ids = $user->workspaceIds();
        $site = Site::query()->withUsage()
            ->when($ids !== null, fn ($q) => $q->whereIn('workspace_id', $ids))
            ->where(fn ($q) => ctype_digit($identifier)
                ? $q->whereKey((int) $identifier)->orWhere('subdomain', $identifier)
                : $q->where('subdomain', strtolower($identifier)))
            ->first();

        if (! $site) {
            return Response::error("Site \"{$identifier}\" was not found in your workspaces.");
        }

        $limit = is_int($request->get('limit')) ? max(1, min(50, $request->get('limit'))) : 10;
        $deployments = $site->deployments()->with('creator')->limit($limit)->get();

        return $this->json([
            'site' => [
                'id' => $site->id,
                'name' => $site->name,
                'subdomain' => $site->subdomain,
                'url' => $site->url(),
                ...$site->only('description', 'visual_style'),
                'status' => $site->status(),
                'current_deployment_id' => $site->current_deployment_id,
                ...$site->usageInfo(),
                // Only the references this user may see.
                'references' => $site->references()->whereHas('site', fn ($q) => $q->when($ids !== null, fn ($w) => $w->whereIn('workspace_id', $ids)))
                    ->orderBy('site_id')->pluck('site_id')->all(),
            ],
            'deployments' => $deployments->map(fn (Deployment $d) => [
                'id' => $d->id,
                'live' => $d->id === $site->current_deployment_id && $site->isLive(),
                'current' => $d->id === $site->current_deployment_id,
                'file_count' => $d->file_count,
                'size_bytes' => $d->size_bytes,
                'size' => $d->humanSize(),
                'source' => $d->source,
                'note' => $d->note,
                ...$d->only('description', 'visual_style', 'changelog', 'changes'),
                'created_by' => $d->creator?->name,
                'created_at' => $d->created_at?->toIso8601String(),
            ])->all(),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'site' => $schema->string()->description('Site id or subdomain.')->required(),
            'limit' => $schema->integer()->description('Max deployments to return (1–50, default 10).'),
        ];
    }

    private function user(): ?User
    {
        $user = auth(app(Panel::class)->getGuard())->user();

        return $user instanceof User ? $user : null;
    }
}
