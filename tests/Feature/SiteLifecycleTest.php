<?php

namespace Tests\Feature;

use App\Exceptions\SiteException;
use App\Models\Site;
use App\Models\User;
use App\Models\Workspace;
use App\Services\SiteManager;
use App\Services\SiteStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use ZipArchive;

class SiteLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private string $sitesRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sitesRoot = sys_get_temp_dir().'/easyhost-test-'.bin2hex(random_bytes(4));
        config()->set('easyhost.sites_path', $this->sitesRoot);
        config()->set('easyhost.preview_domain', 'demo-ku.com');
        config()->set('easyhost.preview_scheme', 'https');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->sitesRoot);
        parent::tearDown();
    }

    private function makeZip(array $files): string
    {
        $path = tempnam(sys_get_temp_dir(), 'eh-zip-').'.zip';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        return $path;
    }

    public function test_full_site_lifecycle_deploy_unpublish_rollback_clone_rename_zip_and_delete(): void
    {
        $user = User::factory()->create();
        $workspace = Workspace::create(['name' => 'Design Team', 'slug' => 'design']);
        $manager = app(SiteManager::class);
        $storage = app(SiteStorage::class);

        $site = $manager->create($workspace, 'Acme Landing', 'acme', $user);
        $this->assertSame('https://acme.demo-ku.com', $site->url());
        $this->assertNull($storage->servedDir('acme'));

        // Deploy v1 (wrapped in dist/ folder — should be unwrapped automatically)
        $zip1 = $this->makeZip([
            'dist/index.html' => '<h1>Version 1</h1>',
            'dist/style.css' => 'body { color: red; }',
            '__MACOSX/._index.html' => 'junk',
        ]);
        $d1 = $manager->deploy($site, $zip1, $user, 'mcp', 'v1');
        @unlink($zip1);

        $site->refresh();
        $this->assertSame(2, $d1->file_count);
        $this->assertTrue($site->isLive());
        $this->assertNotNull($storage->servedDir('acme'));
        $this->assertSame('<h1>Version 1</h1>', file_get_contents($storage->servedDir('acme').'/index.html'));

        // Deploy v2
        $zip2 = $this->makeZip(['index.html' => '<h1>Version 2</h1>']);
        $d2 = $manager->deploy($site, $zip2, $user, 'mcp', 'v2');
        @unlink($zip2);

        $site->refresh();
        $this->assertSame($d2->id, $site->current_deployment_id);
        $this->assertSame('<h1>Version 2</h1>', file_get_contents($storage->servedDir('acme').'/index.html'));

        // Unpublish -> current symlink removed
        $manager->unpublish($site);
        $site->refresh();
        $this->assertFalse($site->isLive());
        $this->assertNull($storage->servedDir('acme'));

        // Publish -> current symlink restored
        $manager->publish($site);
        $site->refresh();
        $this->assertTrue($site->isLive());
        $this->assertSame('<h1>Version 2</h1>', file_get_contents($storage->servedDir('acme').'/index.html'));

        // Rollback to v1
        $manager->rollback($site, $d1);
        $site->refresh();
        $this->assertSame($d1->id, $site->current_deployment_id);
        $this->assertSame('<h1>Version 1</h1>', file_get_contents($storage->servedDir('acme').'/index.html'));

        // Clone to a new site
        $copy = $manager->clone($site, 'Acme Copy', 'acme-v2', $workspace, $user);
        $this->assertSame('<h1>Version 1</h1>', file_get_contents($storage->servedDir('acme-v2').'/index.html'));

        // Bundle as ZIP
        $bundled = $manager->zip($site);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($bundled) === true);
        $this->assertSame('<h1>Version 1</h1>', $zip->getFromName('index.html'));
        $this->assertSame('body { color: red; }', $zip->getFromName('style.css'));
        $zip->close();
        @unlink($bundled);

        // Rename subdomain -> directory moves and symlink stays valid
        $site->update(['subdomain' => 'acme-renamed']);
        $this->assertNull($storage->servedDir('acme'));
        $this->assertSame('<h1>Version 1</h1>', file_get_contents($storage->servedDir('acme-renamed').'/index.html'));

        // Soft delete takes it offline; restore brings it back; forceDelete purges disk
        $site->delete();
        $this->assertNull($storage->servedDir('acme-renamed'));
        $site->restore();
        $this->assertNotNull($storage->servedDir('acme-renamed'));
        $site->forceDelete();
        $this->assertDirectoryDoesNotExist($storage->siteDir('acme-renamed'));
    }

    public function test_reserved_subdomains_are_rejected(): void
    {
        $workspace = Workspace::create(['name' => 'Design', 'slug' => 'design']);
        $this->expectException(ValidationException::class);
        app(SiteManager::class)->create($workspace, 'Host', 'host', null);
    }

    public function test_zip_extractor_blocks_zip_slip_php_files_and_missing_index(): void
    {
        $workspace = Workspace::create(['name' => 'Design', 'slug' => 'design']);
        $manager = app(SiteManager::class);
        $site = $manager->create($workspace, 'Sec Test', 'sectest', null);

        // 1. Zip slip
        $slipZip = $this->makeZip(['../evil.txt' => 'pwn', 'index.html' => 'ok']);
        try {
            $manager->deploy($site, $slipZip, null);
            $this->fail('Expected SiteException for zip slip');
        } catch (SiteException $e) {
            $this->assertStringContainsString('outside the site', $e->getMessage());
        } finally {
            @unlink($slipZip);
        }

        // 2. PHP file blocked
        $phpZip = $this->makeZip(['index.html' => 'ok', 'shell.php' => '<?php phpinfo();']);
        try {
            $manager->deploy($site, $phpZip, null);
            $this->fail('Expected SiteException for .php file');
        } catch (SiteException $e) {
            $this->assertStringContainsString('Only static files', $e->getMessage());
        } finally {
            @unlink($phpZip);
        }

        // 3. Missing index.html
        $noIndexZip = $this->makeZip(['about.html' => 'hi']);
        try {
            $manager->deploy($site, $noIndexZip, null);
            $this->fail('Expected SiteException for missing index.html');
        } catch (SiteException $e) {
            $this->assertStringContainsString('index.html', $e->getMessage());
        } finally {
            @unlink($noIndexZip);
        }

        $this->assertSame(0, $site->deployments()->count());
    }

    public function test_pruning_keeps_configured_number_of_deployments(): void
    {
        config()->set('easyhost.keep_deployments', 2);
        $workspace = Workspace::create(['name' => 'Design', 'slug' => 'design']);
        $manager = app(SiteManager::class);
        $site = $manager->create($workspace, 'Prune', 'prune-site', null);

        foreach ([1, 2, 3] as $n) {
            $z = $this->makeZip(['index.html' => "v{$n}"]);
            $manager->deploy($site, $z, null);
            @unlink($z);
        }

        $this->assertSame(2, $site->deployments()->count());
    }

    public function test_purge_trashed_command_deletes_old_trashed_sites_only(): void
    {
        $workspace = Workspace::create(['name' => 'Design', 'slug' => 'design']);
        $manager = app(SiteManager::class);

        $old = $manager->create($workspace, 'Old', 'old-site', null);
        $old->delete();
        Site::withTrashed()->whereKey($old->id)->update(['deleted_at' => now()->subDays(40)]);

        $recent = $manager->create($workspace, 'Recent', 'recent-site', null);
        $recent->delete();

        $this->artisan('easyhost:purge-trashed')->assertSuccessful();

        $this->assertNull(Site::withTrashed()->find($old->id));
        $this->assertNotNull(Site::withTrashed()->find($recent->id));
    }
}
