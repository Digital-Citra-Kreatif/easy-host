<?php

namespace App\Observers;

use App\Models\Site;
use App\Services\PreviewSync;
use App\Services\SiteStorage;
use Illuminate\Support\Facades\DB;

/**
 * Keeps the files on disk in step with the site's record, however it was
 * changed: once the change commits (PreviewSync), never for one that rolls back.
 */
class SiteObserver
{
    public function __construct(
        private PreviewSync $previews,
        private SiteStorage $storage,
    ) {}

    public function updated(Site $site): void
    {
        if ($site->wasChanged(['subdomain', 'published', 'current_deployment_id'])) {
            $this->previews->queue($site->id);
        }
    }

    public function deleted(Site $site): void
    {
        if (! $site->isForceDeleting()) {
            $this->previews->queue($site->id); // Trashed: takes it offline.

            return;
        }

        $subdomain = $site->subdomain;
        DB::afterCommit(function () use ($subdomain): void {
            // Unless another site has taken the address since.
            if (! Site::withTrashed()->where('subdomain', $subdomain)->exists()) {
                $this->storage->purgeSite($subdomain);
            }
        });
    }

    public function restored(Site $site): void
    {
        $this->previews->queue($site->id);
    }
}
