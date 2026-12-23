<?php

declare(strict_types=1);

namespace App\Ai\Tools;

use App\Exceptions\SiteException;
use App\Models\Site;
use App\Models\User;
use App\Models\Workspace;
use App\Services\SiteManager;
use App\Services\SiteStorage;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Sunrice\Admin\Ai\Tool;
use Sunrice\Admin\Panel;

#[Description('Duplicate the current static build into a NEW independent site, including every local HTML page and bundled asset, description and visual style. Keeps live/offline status. No ZIP upload needed. For a local editable copy use download_site instead.')]
final class DuplicateSite extends Tool
{
    protected string $name = 'duplicate_site';

    public function handle(Request $request): Response
    {
        if (! $this->can('sites.view') || ! $this->can('sites.create') || ! ($user = $this->user())) {
            return $this->denied('view and create sites');
        }
        $id = $request->get('site');
        $name = $request->get('name');
        $subdomain = $request->get('subdomain', '');
        $workspace = $request->get('workspace');
        if ((! is_string($id) && ! is_int($id)) || trim((string) $id) === '' || ! is_string($name) || trim($name) === '' || mb_strlen(trim($name)) > 120
            || ! is_string($subdomain) || ($workspace !== null && (! is_string($workspace) || trim($workspace) === ''))) {
            return Response::error('Provide a source site, new name (1–120 characters), optional subdomain and optional workspace slug.');
        }
        $id = trim((string) $id);
        $ids = $user->workspaceIds();
        try {
            return DB::transaction(function () use ($ids, $id, $name, $user, $subdomain, $workspace) {
                $source = Site::query()->when($ids !== null, fn ($q) => $q->whereIn('workspace_id', $ids))
                    ->when(ctype_digit($id), fn ($q) => $q->whereKey((int) $id), fn ($q) => $q->where('subdomain', strtolower($id)))
                    ->lockForUpdate()->first();
                if (! $source) {
                    return Response::error('Source site not found in your workspaces.');
                }
                if (! $source->currentDeployment || $source->currentDeployment->site_id !== $source->id) {
                    return Response::error('No current build to duplicate.');
                }
                $target = $workspace === null ? $source->workspace : Workspace::query()
                    ->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))->where('slug', trim($workspace))->first();
                if (! $target) {
                    return Response::error('Destination workspace not found.');
                }
                $build = $source->currentDeployment;
                $dir = app(SiteStorage::class)->locateDeployment($source->subdomain, $build->id);
                if (! $dir || ! is_file($dir.'/index.html') || is_link($dir)) {
                    return Response::error('Source build is missing.');
                }
                $count = $bytes = 0;
                foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
                    if ($file->isLink() || ! $file->isFile() || ! $file->isReadable()) {
                        return Response::error('Source contains an invalid file.');
                    }
                    $count++;
                    $bytes += $file->getSize();
                }
                if ($count !== $build->file_count || $bytes !== $build->size_bytes) {
                    return Response::error('Source build is incomplete. Redeploy it before duplicating.');
                }
                $copy = app(SiteManager::class)->clone($source, trim($name), trim($subdomain), $target, $user);

                return $this->json([
                    ...$copy->projectInfo(),
                    'source_site_id' => $source->id,
                    'source_deployment_id' => $source->current_deployment_id,
                    ...$copy->currentDeployment->only('file_count', 'size_bytes'),
                ]);
            });
        } catch (ValidationException $e) {
            return Response::error(implode(' ', $e->validator->errors()->all()));
        } catch (SiteException $e) {
            return Response::error($e->getMessage());
        } catch (UniqueConstraintViolationException) {
            return Response::error('Subdomain unavailable. Choose a different subdomain.');
        }
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'site' => $schema->string()->description('Source ID from list_sites or subdomain. Numeric values are IDs.')->required(),
            'name' => $schema->string()->description('New project name, up to 120 characters.')->required(),
            'subdomain' => $schema->string()->description('New unused subdomain only; omit to generate one.'),
            'workspace' => $schema->string()->description('Destination workspace slug. Defaults to source workspace.'),
        ];
    }

    private function user(): ?User
    {
        $user = auth(app(Panel::class)->getGuard())->user();

        return $user instanceof User ? $user : null;
    }
}
