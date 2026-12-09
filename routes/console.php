<?php

use App\Models\McpOAuthCode;
use Illuminate\Support\Facades\Schedule;

Schedule::command('easyhost:purge-trashed')->daily();

Schedule::call(function (): void {
    McpOAuthCode::query()->where('expires_at', '<', now()->subDay())->delete();
})->daily()->name('easyhost:prune-oauth-codes');
