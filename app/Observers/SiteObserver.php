<?php

namespace App\Observers;

use App\Models\Site;
use App\Services\SiteStorage;

/** Keeps the files on disk in step with the site's record, however it was changed. */
class SiteObserver
{
    public function __construct(private SiteStorage $storage) {}

    public function updated(Site $site): void
    {
        if ($site->wasChanged('subdomain')) {
            $old = (string) $site->getOriginal('subdomain');
            $this->storage->moveSite($old, $site->subdomain);
        }

        if ($site->wasChanged(['subdomain', 'published', 'current_deployment_id'])) {
            $this->storage->sync($site);
        }
    }

    public function deleted(Site $site): void
    {
        if ($site->isForceDeleting()) {
            $this->storage->purgeSite($site->subdomain);

            return;
        }
        $this->storage->sync($site); // trashed: takes it offline
    }

    public function restored(Site $site): void
    {
        $this->storage->sync($site);
    }
}
