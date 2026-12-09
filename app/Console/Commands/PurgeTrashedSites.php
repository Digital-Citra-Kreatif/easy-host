<?php

namespace App\Console\Commands;

use App\Models\Site;
use Illuminate\Console\Command;

class PurgeTrashedSites extends Command
{
    protected $signature = 'easyhost:purge-trashed {--days= : Override configured purge_after_days}';

    protected $description = 'Permanently delete trashed sites and their files older than the retention period';

    public function handle(): int
    {
        $days = (int) ($this->option('days') ?? config('easyhost.purge_after_days', 30));
        $cutoff = now()->subDays(max(1, $days));

        $sites = Site::onlyTrashed()->where('deleted_at', '<=', $cutoff)->get();
        foreach ($sites as $site) {
            $site->forceDelete();
        }

        $this->info("Purged {$sites->count()} trashed site(s) older than {$days} day(s).");

        return self::SUCCESS;
    }
}
