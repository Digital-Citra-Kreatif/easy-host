<?php

namespace App\Services;

use App\Exceptions\SiteException;
use App\Models\Site;
use Illuminate\Support\Facades\File;

/**
 * Where a site's files live on disk, and the filesystem operations on them.
 *
 *   {root}/{subdomain}/current -> deployments/{id}    (only while the site is live)
 *   {root}/{subdomain}/deployments/{id}/index.html …
 *   {root}/.staging/{random}/…                         (an upload being unpacked)
 *
 * PreviewSync decides when the link and folders change: the disk follows
 * committed records.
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

    /** The deployment "current" points at, or null when there is no link. */
    public function linkedDeployment(string $subdomain): ?int
    {
        $link = $this->currentLink($subdomain);
        $target = is_link($link) ? readlink($link) : false;

        return is_string($target) && preg_match('#\Adeployments/([0-9]+)\z#', $target, $match) === 1 ? (int) $match[1] : null;
    }

    /** Point "current" at the live deployment, or remove it when the site isn't live. */
    public function sync(Site $site): void
    {
        $this->point($site->subdomain, $site->isLive() ? (int) $site->current_deployment_id : null);
    }

    /** Point "current" at a deployment (swapped atomically), or remove it (null). */
    public function point(string $subdomain, ?int $deploymentId): void
    {
        $link = $this->currentLink($subdomain);
        if ($deploymentId === null) {
            if (is_link($link) && ! unlink($link)) {
                throw new SiteException('The preview could not be taken offline.');
            }

            return;
        }
        if (! is_dir($this->deploymentDir($subdomain, $deploymentId))) {
            throw new SiteException("Deployment #{$deploymentId} has no stored files.");
        }
        $target = 'deployments/'.$deploymentId;
        if (is_link($link) && readlink($link) === $target) {
            return;
        }

        // Relative target, swapped atomically (symlink to a temp name, then rename over).
        $tmp = $link.'.tmp-'.bin2hex(random_bytes(4));
        try {
            if (! symlink($target, $tmp) || ! rename($tmp, $link)) {
                throw new SiteException('The preview link could not be updated.');
            }
        } finally {
            if (is_link($tmp)) {
                @unlink($tmp);
            }
        }
    }

    /** A new, empty folder to unpack an upload in, on the same disk as the sites. */
    public function stagingDir(): string
    {
        File::ensureDirectoryExists($this->stagingRoot());
        $dir = $this->stagingRoot().'/'.bin2hex(random_bytes(16));
        if (! mkdir($dir, 0755)) {
            throw new SiteException('The upload could not be unpacked.');
        }

        return $dir;
    }

    public function discardStaging(string $dir): void
    {
        if (dirname($dir) === $this->stagingRoot()) {
            File::deleteDirectory($dir);
        }
    }

    /** Uploads left unpacked by a request that died (unpacking never takes a day). */
    public function discardStaleStaging(int $olderThanSeconds = 86400): void
    {
        foreach ($this->entries($this->stagingRoot(), hidden: true) as $entry) {
            $dir = $this->stagingRoot().'/'.$entry;
            if (is_dir($dir) && ! is_link($dir) && filemtime($dir) < time() - $olderThanSeconds) {
                File::deleteDirectory($dir);
            }
        }
    }

    /**
     * Move an unpacked upload into place as deployment $deploymentId. This runs
     * while the deployment's row is new and not yet committed, so nothing already
     * at that path belongs to a saved deployment (it is what a rolled-back upload
     * left): it is replaced.
     */
    public function install(string $stagedDir, string $subdomain, int $deploymentId): void
    {
        $target = $this->deploymentDir($subdomain, $deploymentId);
        File::ensureDirectoryExists(dirname($target));
        if (is_link($target) || is_file($target)) {
            unlink($target);
        } elseif (is_dir($target)) {
            File::deleteDirectory($target);
        }
        if (! rename($stagedDir, $target)) {
            throw new SiteException('The uploaded files could not be stored.');
        }
    }

    /** Where deployment $deploymentId's folder is, under any site's folder, or null. */
    public function findDeployment(int $deploymentId): ?string
    {
        $found = null;
        foreach ($this->entries($this->root()) as $subdomain) {
            $dir = $this->deploymentDir($subdomain, $deploymentId);
            if (is_dir($dir) && ! is_link($dir)) {
                if ($found !== null) {
                    return null; // Two copies: left for a person to sort out.
                }
                $found = $dir;
            }
        }

        return $found;
    }

    /** A deployment's folder: under the subdomain, or still under an old one (a rename not synced yet). */
    public function locateDeployment(string $subdomain, int $deploymentId): ?string
    {
        $dir = $this->deploymentDir($subdomain, $deploymentId);

        return is_dir($dir) && ! is_link($dir) ? $dir : $this->findDeployment($deploymentId);
    }

    /** Move a deployment's folder from an old subdomain (the site was renamed) to $subdomain. */
    public function moveDeployment(string $from, string $subdomain, int $deploymentId): void
    {
        $to = $this->deploymentDir($subdomain, $deploymentId);
        File::ensureDirectoryExists(dirname($to));
        if (file_exists($to) || is_link($to) || ! rename($from, $to)) {
            throw new SiteException("Deployment #{$deploymentId} could not be moved to {$subdomain}.");
        }

        // The old address stops serving: its dangling link and empty folders go.
        $old = dirname($from, 2);
        $link = $old.'/current';
        if (is_link($link) && ! file_exists($link)) {
            @unlink($link);
        }
        foreach ([$old.'/deployments', $old] as $dir) {
            if (is_dir($dir) && ! is_link($dir) && $this->entries($dir, hidden: true) === []) {
                @rmdir($dir);
            }
        }
    }

    /** @return list<int> the deployments with a folder under the subdomain */
    public function storedDeployments(string $subdomain): array
    {
        $dir = $this->deploymentsDir($subdomain);
        $ids = [];
        foreach ($this->entries($dir) as $entry) {
            if (preg_match('/\A[1-9][0-9]*\z/', $entry) === 1 && is_dir($dir.'/'.$entry) && ! is_link($dir.'/'.$entry)) {
                $ids[] = (int) $entry;
            }
        }

        return $ids;
    }

    public function copyDeployment(string $fromSubdomain, int $fromId, string $toSubdomain, int $toId): void
    {
        $from = $this->locateDeployment($fromSubdomain, $fromId);
        $to = $this->deploymentDir($toSubdomain, $toId);
        File::ensureDirectoryExists(dirname($to));
        if (is_dir($to)) {
            File::deleteDirectory($to); // Not a saved deployment's: $toId is the caller's uncommitted row.
        }
        if ($from === null || ! File::copyDirectory($from, $to)) {
            throw new SiteException('The files of that deployment could not be copied.');
        }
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

    private function stagingRoot(): string
    {
        return $this->root().'/.staging';
    }

    /** @return list<string> a folder's entries, without "." and ".." (and hidden ones unless asked) */
    private function entries(string $dir, bool $hidden = false): array
    {
        $entries = is_dir($dir) ? (scandir($dir) ?: []) : [];

        return array_values(array_filter(
            $entries,
            fn (string $entry): bool => $entry !== '.' && $entry !== '..' && ($hidden || ! str_starts_with($entry, '.')),
        ));
    }
}
