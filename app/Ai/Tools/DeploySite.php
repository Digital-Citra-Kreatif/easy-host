<?php

declare(strict_types=1);

namespace App\Ai\Tools;

use App\Exceptions\SiteException;
use App\Http\Controllers\DeployController;
use App\Models\Site;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ReferenceUsage;
use App\Services\SiteManager;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Sunrice\Admin\Ai\Tool;
use Sunrice\Admin\Panel;

#[Description('Prepare a deployment for a static HTML/CSS/JS site. Creates the site if it does not exist yet, and returns a single-use upload URL and ready-to-run shell command to zip and upload the local build folder. Build locally with index.html. Every push requires description (purpose, audience, main action) and visual_style (actual palette, type, layout and imagery). Write them yourself from the build. Include a concise note describing what changed. If you used other Easy Host sites as design references, pass their ids in references (optional). Snapshots and changelog are saved only after successful upload.')]
final class DeploySite extends Tool
{
    protected string $name = 'deploy_site';

    public function handle(Request $request): Response
    {
        if (! $this->can('sites.deploy')) {
            return $this->denied('deploy sites');
        }

        $user = $this->user();
        if (! $user) {
            return Response::error('No authenticated user.');
        }

        $context = [];
        foreach (['description', 'visual_style'] as $field) {
            $value = $request->get($field);
            if (! is_string($value) || trim($value) === '' || mb_strlen(trim($value)) > 600) {
                return Response::error("Every push requires {$field} (1–600 characters). Inspect the build and follow easyhost_guide(topic=deploy).");
            }
            $context[$field] = trim($value);
        }

        // Optional, so agents set up before references existed keep working: left out counts nothing.
        $reported = $request->get('references');
        try {
            $references = $reported === null ? [] : app(ReferenceUsage::class)->resolve($user, $reported);
        } catch (SiteException $e) {
            return Response::error($e->getMessage());
        }

        $siteInput = $request->get('site');
        $name = is_string($request->get('name')) ? trim($request->get('name')) : null;
        $subdomain = is_string($request->get('subdomain')) ? strtolower(trim($request->get('subdomain'))) : null;
        $workspaceInput = $request->get('workspace');
        $note = is_string($request->get('note')) ? trim($request->get('note')) : null;

        if (mb_strlen($note ?? '') > 255) {
            return Response::error('Keep the deployment note within 255 characters.');
        }

        $site = null;
        if (is_string($siteInput) || is_int($siteInput)) {
            $site = $this->findSite($user, (string) $siteInput);
            if (! $site) {
                return Response::error("Site \"{$siteInput}\" was not found in your workspaces.");
            }
        } elseif ($subdomain !== null && $subdomain !== '') {
            // If the subdomain already exists in the user's workspaces, redeploy to it.
            $site = $this->findSite($user, $subdomain);
        }

        if (! $site) {
            if (! $this->can('sites.create')) {
                return $this->denied('create new sites');
            }
            if ($name === null || $name === '') {
                return Response::error('Provide "site" (existing id or subdomain) to redeploy, or "name" to create a new site.');
            }

            $workspace = $this->resolveWorkspace($user, $workspaceInput);
            if ($workspace instanceof Response) {
                return $workspace;
            }

            try {
                $site = app(SiteManager::class)->create($workspace, $name, $subdomain, $user);
            } catch (ValidationException $e) {
                return Response::error(implode(' ', $e->validator->errors()->all()));
            } catch (SiteException $e) {
                return Response::error($e->getMessage());
            }
        }

        $token = bin2hex(random_bytes(32));
        $ttl = max(1, (int) config('easyhost.link_ttl_minutes', 15));

        Cache::put(DeployController::cacheKey($token), [
            'site_id' => $site->id,
            'user_id' => $user->id,
            'source' => 'mcp',
            'context' => $context,
            'references' => $references,
            'note' => $note !== '' ? $note : null,
        ], now()->addMinutes($ttl));

        $uploadUrl = route('easyhost.api.deploy', ['token' => $token]);

        return $this->json([
            'site' => [
                'id' => $site->id,
                'name' => $site->name,
                'subdomain' => $site->subdomain,
                'url' => $site->url(),
                'workspace' => $site->workspace->name,
            ],
            'pending_context' => $context,
            'pending_references' => $references,
            ...($reported === null ? ['references_note' => "No references were given, so none are counted. The deployment is not affected. If other Easy Host sites were used as design references, call record_reference_use(references=[<ids>], site={$site->id}) once after the upload."] : []),
            'upload_url' => $uploadUrl,
            'expires_in_minutes' => $ttl,
            'max_upload_mb' => (int) config('easyhost.max_upload_mb'),
            'command' => "cd <BUILD_DIR> && zip -qr /tmp/eh-deploy.zip . -x '.git/*' '*/.git/*' 'node_modules/*' '*/node_modules/*' '.env' '.env.*' '*.DS_Store' && curl -fsS -X POST -H \"Content-Type: application/zip\" --data-binary @/tmp/eh-deploy.zip \"{$uploadUrl}\" && rm -f /tmp/eh-deploy.zip",
            'next_step' => 'Replace <BUILD_DIR> with the local folder containing index.html (e.g. dist, build, or .), run the command, and share the returned preview URL with the user.',
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'description' => $schema->string()->min(1)->max(600)->description('Summarize the current build in its main language: purpose, audience, offering and main visitor action. Not a change log.')->required(),
            'visual_style' => $schema->string()->min(1)->max(600)->description('Describe visible colors, typography, layout, imagery and motion. Be specific; avoid vague adjectives.')->required(),
            'references' => $schema->array()->items($schema->integer())->max(ReferenceUsage::MAX)->description('Ids (from list_sites) of the Easy Host sites whose design or code you actually used for this project. Optional: leave it out or send [] when none. Leave out sites you only looked at and earlier versions of the same project. Counted once per project, after the upload.'),
            'site' => $schema->string()->description('Existing site id or subdomain to redeploy to. Omit when creating a new site.'),
            'name' => $schema->string()->description('Display name for a new site (e.g. "Acme Landing"). Required when creating a new site.'),
            'subdomain' => $schema->string()->description('Desired subdomain (lowercase letters, numbers, dashes). Optional: generated from name if omitted. If it matches an existing site in your workspace, redeploys to it.'),
            'workspace' => $schema->string()->description('Workspace id or slug for a new site. Optional if you only belong to one workspace.'),
            'note' => $schema->string()->max(255)->description('Write one specific sentence about visible changes versus the current version. For the first upload, summarize what was built. The server appends file-change counts automatically.'),
        ];
    }

    private function findSite(User $user, string $identifier): ?Site
    {
        $ids = $user->workspaceIds();

        return Site::query()
            ->when($ids !== null, fn ($q) => $q->whereIn('workspace_id', $ids))
            ->where(fn ($q) => ctype_digit($identifier)
                ? $q->whereKey((int) $identifier)->orWhere('subdomain', $identifier)
                : $q->where('subdomain', strtolower($identifier)))
            ->first();
    }

    private function resolveWorkspace(User $user, mixed $input): Workspace|Response
    {
        $ids = $user->workspaceIds();
        $query = Workspace::query()->when($ids !== null, fn ($q) => $q->whereIn('id', $ids));

        if (is_string($input) || is_int($input)) {
            $value = trim((string) $input);
            $workspace = (clone $query)
                ->where(fn ($q) => ctype_digit($value) ? $q->whereKey((int) $value)->orWhere('slug', $value) : $q->where('slug', $value))
                ->first();

            return $workspace ?? Response::error("Workspace \"{$value}\" was not found in your workspaces.");
        }

        $available = $query->orderBy('name')->get(['id', 'name', 'slug']);
        if ($available->count() === 1) {
            return $available->first();
        }
        if ($available->isEmpty()) {
            return Response::error('You do not belong to any workspace yet. Ask an admin to add you to a workspace.');
        }

        $list = $available->map(fn (Workspace $w) => "{$w->slug} ({$w->name})")->implode(', ');

        return Response::error("Multiple workspaces available — pass \"workspace\" with one of: {$list}");
    }

    private function user(): ?User
    {
        $user = auth(app(Panel::class)->getGuard())->user();

        return $user instanceof User ? $user : null;
    }
}
