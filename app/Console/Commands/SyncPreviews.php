<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Services\PreviewSync;
use App\Services\SiteStorage;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

class SyncPreviews extends Command
{
    protected $signature = 'easyhost:sync-previews';

    protected $description = 'Bring every site\'s files on disk in line with its saved state (retries previews that could not switch)';

    public function handle(PreviewSync $previews, SiteStorage $storage): int
    {
        $failed = 0;
        Site::withTrashed()->select('id')->chunkById(200, function (Collection $sites) use ($previews, &$failed): void {
            foreach ($sites as $site) {
                $failed += $previews->reconcile($site->id) ? 0 : 1;
            }
        });
        $storage->discardStaleStaging();

        if ($failed > 0) {
            $this->error("{$failed} site(s) could not be synced; see the log.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
