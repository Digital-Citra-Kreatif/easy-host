<?php

namespace App\Services;

use App\Exceptions\SiteException;
use App\Models\Deployment;
use App\Models\Site;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Brings a site's files in line with its saved record: its deployment folders
 * under its current subdomain, "current" pointing at the live deployment (or
 * removed), and no folders left of deployments that no longer exist.
 *
 * The disk only ever follows committed data. queue() waits for the surrounding
 * transaction to commit, so a save that rolls back changes nothing on disk.
 * reconcile() holds the site's row lock while it changes files, so saves of
 * the site wait for it, and it always works from the latest saved state.
 * `easyhost:sync-previews` runs it for every site each minute, which retries
 * anything that failed, or never ran because a request died after its commit.
 */
class PreviewSync
{
    public function __construct(private SiteStorage $storage) {}

    /** Reconcile the site once the current transaction commits (right away outside one). */
    public function queue(int $siteId): void
    {
        DB::afterCommit(fn () => $this->reconcile($siteId));
    }

    /** Call outside a transaction: inside one, it would act on uncommitted data. */
    public function reconcile(int $siteId): bool
    {
        try {
            DB::transaction(function () use ($siteId): void {
                $site = Site::withTrashed()->lockForUpdate()->find($siteId);
                if ($site === null) {
                    return;
                }
                $this->gather($site);
                $this->storage->sync($site);
                $this->collectGarbage($site->subdomain);
            });

            return true;
        } catch (SiteException $e) {
            Log::warning("Easy Host could not sync the files of site #{$siteId}: {$e->getMessage()}");
        } catch (Throwable $e) {
            report($e);
        }

        return false;
    }

    /** Whether the preview shows what the site's saved state says it should. */
    public function isCurrent(Site $site): bool
    {
        $live = $site->isLive() ? (int) $site->current_deployment_id : null;

        return $this->storage->linkedDeployment($site->subdomain) === $live
            && ($live === null || $this->storage->servedDir($site->subdomain) !== null);
    }

    /** Folders still under an old subdomain (the site was renamed) move to the current one. */
    private function gather(Site $site): void
    {
        foreach (Deployment::query()->where('site_id', $site->id)->pluck('id') as $id) {
            $id = (int) $id;
            if (is_dir($this->storage->deploymentDir($site->subdomain, $id))) {
                continue;
            }
            $from = $this->storage->findDeployment($id);
            if ($from !== null) {
                $this->storage->moveDeployment($from, $site->subdomain, $id);
            }
        }
    }

    /**
     * Folders of deployments that no longer exist: pruned, or left by an upload
     * that rolled back. Any site's saved deployment is kept, wherever it is.
     */
    private function collectGarbage(string $subdomain): void
    {
        $stored = $this->storage->storedDeployments($subdomain);
        if ($stored === []) {
            return;
        }
        $saved = Deployment::query()->whereKey($stored)->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $linked = $this->storage->linkedDeployment($subdomain);
        foreach (array_diff($stored, $saved) as $id) {
            if ($id !== $linked) {
                $this->storage->deleteDeployment($subdomain, $id);
            }
        }
    }
}
