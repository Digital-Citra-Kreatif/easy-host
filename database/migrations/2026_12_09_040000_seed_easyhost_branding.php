<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Sunrice\Admin\Settings\BrandingSettings;
use Sunrice\Admin\Settings\SettingsStore;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable(SettingsStore::TABLE)) {
            return;
        }

        if (DB::table(SettingsStore::TABLE)->where('key', BrandingSettings::key())->exists()) {
            return;
        }

        $now = now();
        DB::table(SettingsStore::TABLE)->insert([
            'key' => BrandingSettings::key(),
            'values' => json_encode([
                'name' => 'Easy Host',
                'tagline' => 'Static preview hosting',
                'logo' => null,
                'brandDisplay' => 'auto',
                'favicon' => null,
                'font' => '',
                'color' => '',
                'loginLayout' => 'split',
                'loginEyebrow' => 'Static preview hosting',
                'loginHeadline' => "Build locally.\nShare in seconds.",
                'loginText' => 'Publish client-ready HTML, CSS, and JS previews on your own subdomain straight from your AI agent — private, noindex, and always under your team\'s control.',
                'loginFooter' => 'Private previews for your team and clients.',
                'loginImage' => null,
            ], JSON_THROW_ON_ERROR),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        Cache::forget(SettingsStore::CACHE_KEY);
    }

    public function down(): void
    {
        if (! Schema::hasTable(SettingsStore::TABLE)) {
            return;
        }

        DB::table(SettingsStore::TABLE)->where('key', BrandingSettings::key())->delete();
        Cache::forget(SettingsStore::CACHE_KEY);
    }
};
