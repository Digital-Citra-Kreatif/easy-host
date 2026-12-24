<?php

namespace App\Services;

use App\Exceptions\SiteException;
use App\Models\Site;
use App\Models\SiteReference;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Counts how many projects used a site as a design reference: once per reference and project,
 * however often that project is revised or deployed again.
 */
final class ReferenceUsage
{
    public const MAX = 20;

    /**
     * The sites an agent names as references, by id or subdomain, within the user's workspaces.
     *
     * @return list<int>
     *
     * @throws SiteException
     */
    public function resolve(User $user, mixed $input): array
    {
        if (! is_array($input) || ! array_is_list($input) || count($input) > self::MAX) {
            throw new SiteException('Provide "references": a list of up to '.self::MAX.' site ids from list_sites, or [] when no existing site was used.');
        }
        $ids = $user->workspaceIds();
        $found = $unknown = [];
        foreach ($input as $value) {
            $name = is_int($value) || is_string($value) ? trim((string) $value) : '';
            $sites = fn () => Site::query()->when($ids !== null, fn ($q) => $q->whereIn('workspace_id', $ids));
            $id = ctype_digit($name) ? $sites()->whereKey((int) $name)->value('id') : null;
            $id ??= $name === '' ? null : $sites()->where('subdomain', strtolower($name))->value('id');
            if ($id === null) {
                $unknown[] = $name === '' ? '(empty)' : Str::limit($name, 80);
            } else {
                $found[] = (int) $id;
            }
        }
        if ($unknown !== []) {
            throw new SiteException('References not found in your workspaces: '.implode(', ', $unknown).'. Use site ids from list_sites, or leave them out.');
        }

        return array_values(array_unique($found));
    }

    /**
     * Counts these references for a project: a site hosted here, or the name of one hosted elsewhere
     * (per user). A project is never a reference of itself.
     *
     * @param  list<int>  $siteIds
     * @return list<int> the references counted now; the others already were
     */
    public function record(array $siteIds, Site|string $project, ?User $user): array
    {
        [$key, $projectId, $name] = $project instanceof Site
            ? ['site:'.$project->id, $project->id, $project->name]
            : ['user:'.($user?->id ?? 0).':'.sha1(Str::lower(Str::squish($project))), null, Str::squish($project)];

        return DB::transaction(function () use ($siteIds, $key, $projectId, $name, $user): array {
            // Locked in id order: a site purged meanwhile is skipped, and no other project counts it at the same time.
            $sites = Site::query()->whereKey($siteIds)->when($projectId !== null, fn ($q) => $q->whereKeyNot($projectId))
                ->orderBy('id')->lockForUpdate()->get(['id', 'current_deployment_id']);
            $counted = [];
            foreach ($sites as $site) {
                $usages = SiteReference::query()->where('site_id', $site->id);
                if ((clone $usages)->where('project_key', $key)->exists()) {
                    continue;
                }
                SiteReference::create([
                    'site_id' => $site->id,
                    'deployment_id' => $site->current_deployment_id,
                    'project_key' => $key,
                    'project_site_id' => $projectId,
                    'project_name' => Str::limit($name, 117),
                    'created_by' => $user?->id,
                    'used_at' => now(),
                ]);
                // Not through the model: being used is not an edit, so updated_at stays.
                Site::query()->toBase()->where('id', $site->id)->update(['usage_count' => $usages->count()]);
                $counted[] = $site->id;
            }

            return $counted;
        }, 3); // Two projects naming each other can deadlock: the project's own row is locked by its foreign key.
    }
}
