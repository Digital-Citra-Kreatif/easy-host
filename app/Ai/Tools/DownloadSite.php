<?php

declare(strict_types=1);

namespace App\Ai\Tools;

use App\Models\Deployment;
use App\Models\Site;
use App\Models\User;
use App\Services\SiteManager;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\URL;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Sunrice\Admin\Ai\Tool;
use Sunrice\Admin\Panel;

#[IsReadOnly]
#[Description('Get a temporary signed download URL for a site\'s files bundled as a ZIP archive (current deployment, or a specific deployment id).')]
final class DownloadSite extends Tool
{
    protected string $name = 'download_site';

    public function handle(Request $request): Response
    {
        if (! $this->can('sites.download')) {
            return $this->denied('download sites');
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
        $site = Site::query()
            ->when($ids !== null, fn ($q) => $q->whereIn('workspace_id', $ids))
            ->where(fn ($q) => ctype_digit($identifier)
                ? $q->whereKey((int) $identifier)->orWhere('subdomain', $identifier)
                : $q->where('subdomain', strtolower($identifier)))
            ->first();

        if (! $site) {
            return Response::error("Site \"{$identifier}\" was not found in your workspaces.");
        }

        $deploymentId = $request->get('deployment');
        $deployment = null;
        if (is_int($deploymentId) || (is_string($deploymentId) && ctype_digit($deploymentId))) {
            $deployment = Deployment::query()->where('site_id', $site->id)->find((int) $deploymentId);
            if (! $deployment) {
                return Response::error("Deployment #{$deploymentId} was not found for {$site->subdomain}.");
            }
        } elseif ($site->current_deployment_id === null) {
            return Response::error("Site \"{$site->subdomain}\" has nothing deployed yet.");
        }

        $deployment ??= $site->currentDeployment;
        if (! $deployment) {
            return Response::error('Deployment no longer available.');
        }

        $ttl = max(1, (int) config('easyhost.link_ttl_minutes', 15));
        $params = ['site' => $site->id, 'deployment' => $deployment->id];

        $url = URL::temporarySignedRoute('easyhost.sites.signed-download', now()->addMinutes($ttl), $params);
        $filename = app(SiteManager::class)->downloadName($site, $deployment);

        return $this->json([
            'site' => $site->subdomain,
            ...($this->can('sites.view') ? $deployment->only('description', 'visual_style', 'changelog', 'changes') : []),
            'deployment_id' => $deployment->id,
            'filename' => $filename,
            'download_url' => $url,
            'expires_in_minutes' => $ttl,
            'command' => "curl -fsSL -o \"{$filename}\" \"{$url}\"",
            // Downloading is not counted as use, so the agent is asked to report it. Not to a token that can't.
            ...($this->can('sites.view') && $this->can('sites.record-references') ? [
                'if_used_as_reference' => "If you use this design or its code for another project, report it once: include {$site->id} in deploy_site(references) when that project is deployed here, otherwise call record_reference_use(references=[{$site->id}], project=\"<stable project name>\"). Skip this if you only looked at it or are editing this same site.",
            ] : []),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'site' => $schema->string()->description('Site id or subdomain.')->required(),
            'deployment' => $schema->integer()->description('Optional deployment id. Defaults to the current deployment.'),
        ];
    }

    private function user(): ?User
    {
        $user = auth(app(Panel::class)->getGuard())->user();

        return $user instanceof User ? $user : null;
    }
}
