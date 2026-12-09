<?php

namespace App\Services;

use App\Exceptions\SiteException;
use App\Models\Deployment;
use App\Models\Site;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Sunrice\Admin\Activity\ActivityLog;
use Throwable;

/**
 * Every change to a site goes through here (dashboard actions, MCP tools
 * and the deploy API), so all of them behave the same. The disk follows the
 * database through SiteObserver.
 */
class SiteManager
{
    public function __construct(
        private SiteStorage $storage,
        private ZipExtractor $extractor,
    ) {}

    public function create(Workspace $workspace, string $name, ?string $subdomain, ?User $user): Site
    {
        $subdomain = $subdomain !== null && $subdomain !== '' ? strtolower($subdomain) : Subdomains::suggest($name);
        $this->validateSubdomain($subdomain);

        return Site::create([
            'workspace_id' => $workspace->id,
            'name' => $name,
            'subdomain' => $subdomain,
            'published' => true,
            'created_by' => $user?->id,
        ]);
    }

    /** Unpack a zip as the site's new deployment and make it live. */
    public function deploy(Site $site, string $zipPath, ?User $user, string $source = 'mcp', ?string $note = null): Deployment
    {
        $deployment = Deployment::create([
            'site_id' => $site->id,
            'source' => $source,
            'note' => $note,
            'created_by' => $user?->id,
        ]);

        try {
            $stats = $this->extractor->extract($zipPath, $this->storage->deploymentDir($site->subdomain, $deployment->id));
        } catch (Throwable $e) {
            $deployment->delete();
            throw $e;
        }

        $deployment->update($stats);
        $site->update(['current_deployment_id' => $deployment->id, 'published' => true]);
        $this->prune($site);

        app(ActivityLog::class)->record('deployed', 'sites', $site, $site->name, [
            'note' => "Deployment #{$deployment->id}: {$stats['file_count']} files ({$deployment->humanSize()})",
        ]);

        return $deployment;
    }

    public function publish(Site $site): void
    {
        if ($site->current_deployment_id === null) {
            throw new SiteException('This site has nothing deployed yet, so it can\'t be published.');
        }
        $site->update(['published' => true]);
    }

    public function unpublish(Site $site): void
    {
        $site->update(['published' => false]);
    }

    public function rollback(Site $site, Deployment $deployment): void
    {
        if ($deployment->site_id !== $site->id) {
            throw new SiteException('That deployment belongs to another site.');
        }
        if (! is_dir($this->storage->deploymentDir($site->subdomain, $deployment->id))) {
            throw new SiteException('The files of that deployment are no longer kept.');
        }
        $site->update(['current_deployment_id' => $deployment->id]);
    }

    /** A new site with a copy of this site's current deployment. */
    public function clone(Site $site, string $name, ?string $subdomain, ?Workspace $workspace, ?User $user): Site
    {
        return DB::transaction(function () use ($site, $name, $subdomain, $workspace, $user) {
            $copy = $this->create($workspace ?? $site->workspace, $name, $subdomain, $user);

            if ($site->current_deployment_id !== null) {
                $deployment = Deployment::create([
                    'site_id' => $copy->id,
                    'file_count' => $site->currentDeployment->file_count,
                    'size_bytes' => $site->currentDeployment->size_bytes,
                    'source' => 'clone',
                    'note' => "Cloned from {$site->subdomain} (deployment #{$site->current_deployment_id})",
                    'created_by' => $user?->id,
                ]);
                $this->storage->copyDeployment($site->subdomain, $site->current_deployment_id, $copy->subdomain, $deployment->id);
                $copy->update(['current_deployment_id' => $deployment->id, 'published' => $site->published]);
            }

            return $copy;
        });
    }

    /** Builds a zip of a deployment (the current one by default) and returns its temp path. */
    public function zip(Site $site, ?Deployment $deployment = null): string
    {
        $deployment ??= $site->currentDeployment;
        if ($deployment === null) {
            throw new SiteException('This site has nothing deployed yet.');
        }
        $dir = $this->storage->deploymentDir($site->subdomain, $deployment->id);
        if (! is_dir($dir)) {
            throw new SiteException('The files of that deployment are no longer kept.');
        }

        $path = tempnam(sys_get_temp_dir(), 'easyhost-').'.zip';
        $zip = new \ZipArchive;
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        foreach (File::allFiles($dir, true) as $file) {
            $zip->addFile($file->getPathname(), str_replace('\\', '/', $file->getRelativePathname()));
        }
        $zip->close();

        return $path;
    }

    public function downloadName(Site $site, ?Deployment $deployment = null): string
    {
        $deployment ??= $site->currentDeployment;

        return $site->subdomain.'-'.($deployment?->created_at?->format('Ymd-His') ?? 'site').'.zip';
    }

    /** Remove old deployments beyond the configured number (never the current one). */
    public function prune(Site $site): void
    {
        $keep = max(1, (int) config('easyhost.keep_deployments'));
        $site->deployments()
            ->where('id', '!=', $site->current_deployment_id)
            ->skip($keep - 1)->take(PHP_INT_MAX)->get()
            ->each(function (Deployment $old) use ($site) {
                $this->storage->deleteDeployment($site->subdomain, $old->id);
                $old->delete();
            });
    }

    private function validateSubdomain(string $subdomain, ?Site $ignore = null): void
    {
        $validator = Validator::make(['subdomain' => $subdomain], ['subdomain' => Subdomains::rules($ignore)], [
            'subdomain.regex' => 'The subdomain may only contain lowercase letters, numbers and dashes (not at the start or end).',
            'subdomain.not_in' => 'That subdomain is reserved.',
            'subdomain.unique' => 'That subdomain is already taken.',
        ]);
        if ($validator->fails()) {
            throw ValidationException::withMessages($validator->errors()->toArray());
        }
    }
}
