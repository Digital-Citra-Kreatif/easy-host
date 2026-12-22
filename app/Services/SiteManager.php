<?php

namespace App\Services;

use App\Exceptions\SiteException;
use App\Models\Deployment;
use App\Models\Site;
use App\Models\User;
use App\Models\Workspace;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Sunrice\Admin\Activity\ActivityLog;
use Throwable;

/**
 * Every change to a site goes through here (dashboard actions, MCP tools
 * and the deploy API), so all of them behave the same. The disk follows the
 * committed database through SiteObserver and PreviewSync.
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

    /** Unpack a zip as the site's new current deployment. MCP publishes it; dashboard uploads keep the site's setting. */
    public function deploy(Site $site, string $zipPath, ?User $user, string $source = 'mcp', ?string $note = null, bool $publish = true, ?array $context = null): Deployment
    {
        $build = $this->stage($zipPath);
        try {
            return $this->install($site, $build, $user, $source, $note, $publish, context: $context);
        } finally {
            $this->discard($build);
        }
    }

    /** Unpack and check a zip before anything is saved. Discard it unless it is installed. */
    public function stage(string $zipPath): StagedBuild
    {
        $dir = $this->storage->stagingDir();
        try {
            return new StagedBuild($dir, $this->extractor->extract($zipPath, $dir));
        } catch (Throwable $e) {
            $this->storage->discardStaging($dir);
            throw $e;
        }
    }

    public function discard(StagedBuild $build): void
    {
        $this->storage->discardStaging($build->path);
    }

    /**
     * Save a staged upload as the site's current deployment. The files move into
     * place under the site's row lock, before the save commits; the preview
     * switches only once it has (SiteObserver → PreviewSync), so a rolled-back
     * upload is never served. $check gets the locked, fresh site first.
     *
     * @param  (Closure(Site): void)|null  $check
     */
    public function install(Site $site, StagedBuild $build, ?User $user, string $source = 'mcp', ?string $note = null, bool $publish = true, ?Closure $check = null, ?array $context = null): Deployment
    {
        $deployment = DB::transaction(function () use ($site, $build, $user, $source, $note, $publish, $check, $context): Deployment {
            $record = Site::query()->lockForUpdate()->findOrFail($site->id);
            if ($check !== null) {
                $check($record);
            }
            $base = $record->currentDeployment;
            $snapshot = DeploymentSnapshot::capture(
                $build->path, $context ?? $record->only('description', 'visual_style'), $base,
                $base ? $this->storage->locateDeployment($record->subdomain, $base->id) : null, $note,
            );
            $deployment = $record->deployments()->create([
                ...$snapshot,
                'source' => $source,
                'note' => $note,
                'created_by' => $user?->id,
                ...$build->stats,
            ]);
            $this->storage->install($build->path, $record->subdomain, $deployment->id);
            $record->update([
                'current_deployment_id' => $deployment->id,
                ...($publish ? ['published' => true] : []),
                ...($context === null ? [] : ['description' => $context['description'], 'visual_style' => $context['visual_style']]),
            ]);
            $this->prune($record);

            app(ActivityLog::class)->record('deployed', 'sites', $record, $record->name, [
                'note' => "Deployment #{$deployment->id}: {$deployment->humanFileCount()} ({$deployment->humanSize()})",
            ]);

            return $deployment;
        });
        $site->refresh();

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
        DB::transaction(function () use ($site, $deployment): void {
            $record = Site::query()->lockForUpdate()->findOrFail($site->id);
            $stored = $this->storage->locateDeployment($record->subdomain, $deployment->id) !== null;
            $target = $record->deployments()->find($deployment->id);
            if (! $stored || ! $target) {
                throw new SiteException('The files of that deployment are no longer kept.');
            }
            $record->update([
                'current_deployment_id' => $target->id,
                ...($target->changes !== null ? $target->only('description', 'visual_style') : []),
            ]);
        });
        $site->refresh();
    }

    /** A new site with a copy of this site's current deployment. */
    public function clone(Site $site, string $name, ?string $subdomain, ?Workspace $workspace, ?User $user): Site
    {
        return DB::transaction(function () use ($site, $name, $subdomain, $workspace, $user) {
            $copy = $this->create($workspace ?? $site->workspace, $name, $subdomain, $user);
            $copy->update($site->only('description', 'visual_style'));

            if ($site->current_deployment_id !== null) {
                $deployment = Deployment::create([
                    'site_id' => $copy->id,
                    ...$copy->only('description', 'visual_style'),
                    'changes' => ['kind' => 'clone', 'base_id' => null],
                    'changelog' => 'Initial build cloned from an existing site.',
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
        $dir = $this->storage->locateDeployment($site->subdomain, $deployment->id);
        if ($dir === null) {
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

    /** Old deployments beyond the configured number (never the current one). PreviewSync removes their folders after the commit. */
    private function prune(Site $site): void
    {
        $keep = max(1, (int) config('easyhost.keep_deployments'));
        $expired = $site->deployments()
            ->where('id', '!=', $site->current_deployment_id)
            ->skip($keep - 1)->take(PHP_INT_MAX)->pluck('id');
        if ($expired->isNotEmpty()) {
            Deployment::query()->whereKey($expired)->delete();
        }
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
