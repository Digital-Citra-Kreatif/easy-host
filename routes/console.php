<?php

use App\Models\McpOAuthCode;
use Illuminate\Support\Facades\Schedule;

Schedule::command('easyhost:purge-trashed')->daily();

// Retries a preview that couldn't switch, and clears folders of deleted deployments.
// The overlap lock expires after 5 minutes, so a run killed mid-sync can't stop the retries for a day.
Schedule::command('easyhost:sync-previews')->everyMinute()->withoutOverlapping(5);

Schedule::call(function (): void {
    McpOAuthCode::query()->where('expires_at', '<', now()->subDay())->delete();
})->daily()->name('easyhost:prune-oauth-codes');
