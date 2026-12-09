<?php

namespace App\Services;

use App\Models\Site;
use Illuminate\Support\Facades\File;

/**
 * Where a site's files live on disk, and the filesystem operations on them.
 *
 *   {root}/{subdomain}/current -> deployments/{id}    (only while the site is live)
 *   {root}/{subdomain}/deployments/{id}/index.html …
 */
class SiteStorage
{
    public function root(): string
    {
        return rtrim((string) config('easyhost.sites_path'), '/');
    }

    public function siteDir(string $subdomain): string
    {
        return $this->root().'/'.$subdomain;
    }

    public function deploymentsDir(string $subdomain): string
    {
        return $this->siteDir($subdomain).'/deployments';
    }

    public function deploymentDir(string $subdomain, int $deploymentId): string
    {
        return $this->deploymentsDir($subdomain).'/'.$deploymentId;
    }

    public function currentLink(string $subdomain): string
    {
        return $this->siteDir($subdomain).'/current';
    }

    /** The directory currently served for a subdomain, or null when offline. */
    public function servedDir(string $subdomain): ?string
    {
        $link = $this->currentLink($subdomain);

        return is_link($link) && is_dir($link) ? $link : null;
    }

    /** Point "current" at the live deployment, or remove it when the site isn't live. */
    public function sync(Site $site): void
    {
        $link = $this->currentLink($site->subdomain);

        if (! $site->isLive()) {
            if (is_link($link)) {
                @unlink($link);
            }

            return;
        }

        File::ensureDirectoryExists($this->siteDir($site->subdomain));

        // Relative target, swapped atomically (symlink to a temp name, then rename over).
        $target = 'deployments/'.$site->current_deployment_id;
        $tmp = $link.'.tmp-'.bin2hex(random_bytes(4));
        symlink($target, $tmp);
        rename($tmp, $link);
    }

    public function moveSite(string $from, string $to): void
    {
        $fromDir = $this->siteDir($from);
        if (is_dir($fromDir)) {
            File::ensureDirectoryExists($this->root());
            rename($fromDir, $this->siteDir($to));
        }
    }

    public function copyDeployment(string $fromSubdomain, int $fromId, string $toSubdomain, int $toId): void
    {
        $to = $this->deploymentDir($toSubdomain, $toId);
        File::ensureDirectoryExists(dirname($to));
        File::copyDirectory($this->deploymentDir($fromSubdomain, $fromId), $to);
    }

    public function deleteDeployment(string $subdomain, int $deploymentId): void
    {
        File::deleteDirectory($this->deploymentDir($subdomain, $deploymentId));
    }

    public function purgeSite(string $subdomain): void
    {
        $link = $this->currentLink($subdomain);
        if (is_link($link)) {
            @unlink($link);
        }
        File::deleteDirectory($this->siteDir($subdomain));
    }
}
