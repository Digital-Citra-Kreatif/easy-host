<?php

namespace Tests\Feature;

use App\Exceptions\SiteException;
use App\Models\Site;
use App\Models\User;
use App\Models\Workspace;
use App\Services\PreviewSync;
use App\Services\SiteManager;
use App\Services\SiteStorage;
use App\Services\ZipExtractor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Sunrice\Admin\Actions\Permissions\SeedRoles;
use Sunrice\Admin\Actions\Permissions\SyncPermissions;
use Tests\TestCase;
use ZipArchive;

class PanelZipUploadTest extends TestCase
{
    use RefreshDatabase;

    private string $fixtureDir;

    private User $member;

    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtureDir = sys_get_temp_dir().'/easyhost-panel-zip-'.bin2hex(random_bytes(8));
        File::makeDirectory($this->fixtureDir);
        config()->set('easyhost.sites_path', $this->fixtureDir.'/sites');
        app(SyncPermissions::class)->handle();
        app(SeedRoles::class)->handle();
        $this->member = User::factory()->create()->assignRole('member');
        $this->workspace = Workspace::create(['name' => 'Design', 'slug' => 'design']);
        $this->workspace->users()->attach($this->member, ['role' => 'member']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->fixtureDir);
        parent::tearDown();
    }

    public function test_create_with_a_zip_records_and_publishes_the_first_deployment(): void
    {
        $response = $this->actingAs($this->member)->post('/admin/sites/zip', [
            ...$this->siteInput(), 'description' => 'Bakery menu', 'visual_style' => 'Peach and cream',
            'zip' => $this->archive(['dist/index.html' => '<h1>First build</h1>']),
        ]);

        $response->assertRedirect();
        $site = Site::where('subdomain', 'browser-demo')->firstOrFail();
        $response->assertRedirect(route('sunrice.admin.sites.edit', $site));
        $this->assertSame($this->member->id, $site->created_by);
        $this->assertSame('Bakery menu', $site->description);
        $this->assertSame('Peach and cream', $site->visual_style);
        $this->assertTrue($site->isLive());
        $this->assertSame('dashboard', $site->currentDeployment->source);
        $this->assertSame($this->member->id, $site->currentDeployment->created_by);
        $this->assertSame('<h1>First build</h1>', file_get_contents(app(SiteStorage::class)->currentLink($site->subdomain).'/index.html'));
    }

    public function test_invalid_create_zip_produces_an_error_without_leaving_a_site(): void
    {
        $this->actingAs($this->member)->from('/admin/sites/create')->post('/admin/sites/zip', [
            ...$this->siteInput(), 'zip' => $this->archive(['about.html' => 'No index']),
        ])->assertRedirect('/admin/sites/create')->assertSessionHasErrors(['zip']);

        $this->assertDatabaseMissing('sites', ['subdomain' => 'browser-demo']);
        $this->assertDatabaseCount('deployments', 0);
    }

    public function test_creation_respects_an_unpublished_selection_and_the_zip_is_optional(): void
    {
        $this->actingAs($this->member)->post('/admin/sites/zip', [
            ...$this->siteInput(), 'published' => false, 'zip' => $this->archive(['index.html' => 'Draft build']),
        ])->assertRedirect();

        $site = Site::where('subdomain', 'browser-demo')->firstOrFail();
        $this->assertFalse($site->published);
        $this->assertNotNull($site->current_deployment_id);
        $this->assertNull(app(SiteStorage::class)->servedDir($site->subdomain));

        $this->post('/admin/sites', [...$this->siteInput(), 'subdomain' => 'no-archive'])->assertRedirect();
        $this->assertDatabaseHas('sites', ['subdomain' => 'no-archive', 'current_deployment_id' => null]);
    }

    public function test_edit_upload_switches_a_live_site_and_keeps_the_previous_version(): void
    {
        [$site, $oldId] = $this->existingSite();
        $this->actingAs($this->member)->post('/admin/sites/'.$site->id.'/zip', [
            'zip' => $this->archive(['index.html' => 'Version two']),
        ])->assertRedirect(route('sunrice.admin.sites.edit', $site));

        $site->refresh();
        $storage = app(SiteStorage::class);
        $this->assertNotSame($oldId, $site->current_deployment_id);
        $this->assertSame('Version two', file_get_contents($storage->currentLink($site->subdomain).'/index.html'));
        $this->assertSame('Version one', file_get_contents($storage->deploymentDir($site->subdomain, $oldId).'/index.html'));
    }

    public function test_replacing_a_build_does_not_publish_an_offline_site(): void
    {
        [$site, $oldId] = $this->existingSite();
        app(SiteManager::class)->unpublish($site);
        $this->actingAs($this->member)->post('/admin/sites/'.$site->id.'/zip', [
            'zip' => $this->archive(['index.html' => 'Offline version two']),
        ])->assertRedirect(route('sunrice.admin.sites.edit', $site));

        $site->refresh();
        $this->assertFalse($site->published);
        $this->assertNotSame($oldId, $site->current_deployment_id);
        $this->assertNull(app(SiteStorage::class)->servedDir($site->subdomain));
    }

    public function test_a_rolled_back_upload_is_never_served_and_its_files_are_cleared(): void
    {
        [$site, $oldId] = $this->existingSite();
        $storage = app(SiteStorage::class);
        config()->set('easyhost.keep_deployments', 1);

        DB::beginTransaction();
        try {
            $zip = $this->archive(['index.html' => 'Not committed']);
            $next = app(SiteManager::class)->deploy($site, $zip->getPathname(), $this->member);
            $this->assertSame('Version one', file_get_contents($storage->currentLink($site->subdomain).'/index.html'));
            $this->assertDirectoryExists($storage->deploymentDir($site->subdomain, $oldId));
        } finally {
            DB::rollBack();
        }

        $this->assertSame($oldId, $site->fresh()->current_deployment_id);
        $this->assertDatabaseCount('deployments', 1);
        $this->assertSame('Version one', file_get_contents($storage->currentLink($site->subdomain).'/index.html'));

        // What the rolled-back upload left goes with the next sync; the saved build stays.
        $this->assertTrue(app(PreviewSync::class)->reconcile($site->id));
        $this->assertDirectoryDoesNotExist($storage->deploymentDir($site->subdomain, $next->id));
        $this->assertSame('Version one', file_get_contents($storage->currentLink($site->subdomain).'/index.html'));
    }

    public function test_a_reused_deployment_number_replaces_what_a_rolled_back_upload_left(): void
    {
        [$site] = $this->existingSite();
        $storage = app(SiteStorage::class);
        DB::beginTransaction();
        try {
            $rolledBack = app(SiteManager::class)->deploy($site, $this->archive([
                'index.html' => 'Rolled back', 'stale.html' => 'Must not survive',
            ])->getPathname(), $this->member);
        } finally {
            DB::rollBack();
        }

        $again = app(SiteManager::class)->deploy($site, $this->archive(['index.html' => 'Committed'])->getPathname(), $this->member);

        $this->assertSame('Committed', file_get_contents($storage->currentLink($site->subdomain).'/index.html'));
        if ($again->id === $rolledBack->id) {
            // SQLite hands a rolled-back row's number out again: the new upload replaced the leftover.
            $this->assertFileDoesNotExist($storage->deploymentDir($site->subdomain, $again->id).'/stale.html');
        } else {
            // MySQL/MariaDB don't: the leftover went with the sync after the commit.
            $this->assertDirectoryDoesNotExist($storage->deploymentDir($site->subdomain, $rolledBack->id));
        }
    }

    public function test_installing_replaces_anything_left_at_the_new_deployments_folder(): void
    {
        $storage = app(SiteStorage::class);
        $leftover = $storage->deploymentDir('leftover-site', 42);
        File::ensureDirectoryExists($leftover);
        file_put_contents($leftover.'/stale.html', 'Must not survive');
        $build = app(SiteManager::class)->stage($this->archive(['index.html' => 'Fresh'])->getPathname());

        $storage->install($build->path, 'leftover-site', 42);

        $this->assertFileDoesNotExist($leftover.'/stale.html');
        $this->assertSame('Fresh', file_get_contents($leftover.'/index.html'));
        $this->assertDirectoryDoesNotExist($build->path);
    }

    public function test_an_editor_that_loaded_before_the_upload_renames_the_current_build(): void
    {
        [$site] = $this->existingSite();
        $editor = $site->fresh();
        $this->actingAs($this->member)->post('/admin/sites/'.$site->id.'/zip', [
            'zip' => $this->archive(['index.html' => 'Version two']),
        ])->assertRedirect(route('sunrice.admin.sites.edit', $site));

        DB::transaction(fn () => $editor->update(['subdomain' => 'renamed-site']));

        $storage = app(SiteStorage::class);
        $this->assertNull($storage->servedDir('existing'));
        $this->assertSame('Version two', file_get_contents($storage->currentLink('renamed-site').'/index.html'));
    }

    public function test_a_rolled_back_rename_and_unpublish_changes_nothing_on_disk(): void
    {
        [$site] = $this->existingSite();
        $storage = app(SiteStorage::class);

        DB::beginTransaction();
        try {
            $site->update(['subdomain' => 'uncommitted-rename', 'published' => false]);
            $this->assertNull($storage->servedDir('uncommitted-rename'));
        } finally {
            DB::rollBack();
        }

        $this->assertSame('existing', $site->fresh()->subdomain);
        $this->assertNull($storage->servedDir('uncommitted-rename'));
        $this->assertSame('Version one', file_get_contents($storage->currentLink('existing').'/index.html'));
    }

    public function test_a_rename_whose_sync_never_ran_is_gathered_by_the_next_upload(): void
    {
        [$site, $oldId] = $this->existingSite();
        // The rename commits, but the request dies before its sync runs.
        Site::withoutEvents(fn () => $site->update(['subdomain' => 'renamed-site']));
        $storage = app(SiteStorage::class);
        $this->assertSame('Version one', file_get_contents($storage->currentLink('existing').'/index.html'));

        $this->actingAs($this->member)->post('/admin/sites/'.$site->id.'/zip', [
            'zip' => $this->archive(['index.html' => 'Version two']),
        ])->assertRedirect(route('sunrice.admin.sites.edit', $site))->assertSessionHas('success');

        $this->assertDirectoryDoesNotExist($storage->siteDir('existing'));
        $this->assertSame('Version two', file_get_contents($storage->currentLink('renamed-site').'/index.html'));
        $this->assertSame('Version one', file_get_contents($storage->deploymentDir('renamed-site', $oldId).'/index.html'));
    }

    public function test_clone_and_download_find_files_a_pending_rename_has_not_moved_yet(): void
    {
        [$site] = $this->existingSite();
        Site::withoutEvents(fn () => $site->update(['subdomain' => 'renamed-site'])); // its sync never ran
        $manager = app(SiteManager::class);

        $zip = $manager->zip($site->fresh());
        $archive = new ZipArchive;
        $this->assertTrue($archive->open($zip) === true);
        $this->assertSame('Version one', $archive->getFromName('index.html'));
        $archive->close();
        @unlink($zip);

        $manager->clone($site->fresh(), 'Copy', 'copy-site', $this->workspace, $this->member);
        $this->assertSame('Version one', file_get_contents(app(SiteStorage::class)->currentLink('copy-site').'/index.html'));
    }

    public function test_a_clone_whose_files_are_gone_fails_and_saves_nothing(): void
    {
        [$site, $oldId] = $this->existingSite();
        File::deleteDirectory(app(SiteStorage::class)->deploymentDir('existing', $oldId));

        try {
            app(SiteManager::class)->clone($site->fresh(), 'Copy', 'copy-site', $this->workspace, $this->member);
            $this->fail('Expected the clone to fail.');
        } catch (SiteException $e) {
            $this->assertStringContainsString('could not be copied', $e->getMessage());
        }
        $this->assertDatabaseMissing('sites', ['subdomain' => 'copy-site']);
    }

    public function test_a_sync_keeps_another_sites_deployment_left_under_its_address(): void
    {
        [$site, $oldId] = $this->existingSite();
        Site::withoutEvents(fn () => $site->update(['subdomain' => 'moved-away']));
        $manager = app(SiteManager::class);
        $newcomer = $manager->create($this->workspace, 'Newcomer', 'existing', $this->member);
        $manager->deploy($newcomer, $this->archive(['index.html' => 'Newcomer'])->getPathname(), $this->member);

        $storage = app(SiteStorage::class);
        $this->assertSame('Newcomer', file_get_contents($storage->currentLink('existing').'/index.html'));
        $this->assertDirectoryExists($storage->deploymentDir('existing', $oldId));

        $this->assertTrue(app(PreviewSync::class)->reconcile($site->id));
        $this->assertSame('Version one', file_get_contents($storage->currentLink('moved-away').'/index.html'));
        $this->assertSame('Newcomer', file_get_contents($storage->currentLink('existing').'/index.html'));
    }

    public function test_a_sync_that_cannot_run_after_the_commit_is_retried_by_the_schedule(): void
    {
        [$site] = $this->existingSite();
        $transactionsToSkip = 1; // The upload's own transaction runs; the sync after its commit can't start.
        DB::connection()->beforeStartingTransaction(function () use (&$transactionsToSkip): void {
            if ($transactionsToSkip-- === 0) {
                throw new \RuntimeException('Simulated lock wait timeout');
            }
        });

        $new = app(SiteManager::class)->deploy($site, $this->archive(['index.html' => 'Version two'])->getPathname(), $this->member);

        $storage = app(SiteStorage::class);
        $previews = app(PreviewSync::class);
        $this->assertSame($new->id, $site->fresh()->current_deployment_id);
        $this->assertSame('Version one', file_get_contents($storage->currentLink('existing').'/index.html'));
        $this->assertFalse($previews->isCurrent($site->fresh()));

        $this->artisan('easyhost:sync-previews')->assertSuccessful();
        $this->assertSame('Version two', file_get_contents($storage->currentLink('existing').'/index.html'));
        $this->assertTrue($previews->isCurrent($site->fresh()));
    }

    public function test_an_upload_whose_preview_cannot_switch_yet_says_so_and_switches_on_retry(): void
    {
        [$site, $oldId] = $this->existingSite();
        config()->set('easyhost.keep_deployments', 1);
        $storage = new class extends SiteStorage
        {
            public bool $failing = true;

            public function point(string $subdomain, ?int $deploymentId): void
            {
                if ($this->failing) {
                    throw new SiteException('Simulated storage failure');
                }

                parent::point($subdomain, $deploymentId);
            }
        };
        $this->app->instance(SiteStorage::class, $storage);

        $this->actingAs($this->member)->post('/admin/sites/'.$site->id.'/zip', [
            'zip' => $this->archive(['index.html' => 'Version two']),
        ])->assertRedirect(route('sunrice.admin.sites.edit', $site))
            ->assertSessionHas('error', fn (string $message): bool => str_contains($message, "was saved, but the preview hasn't switched"));

        // Saved; the old build stays online, and on disk though pruned, until the switch works.
        $this->assertNotSame($oldId, $site->fresh()->current_deployment_id);
        $this->assertSame('Version one', file_get_contents($storage->currentLink($site->subdomain).'/index.html'));
        $this->assertDirectoryExists($storage->deploymentDir($site->subdomain, $oldId));

        $storage->failing = false;
        $this->assertTrue(app(PreviewSync::class)->reconcile($site->id));
        $this->assertSame('Version two', file_get_contents($storage->currentLink($site->subdomain).'/index.html'));
        $this->assertDirectoryDoesNotExist($storage->deploymentDir($site->subdomain, $oldId));
    }

    public function test_the_schedule_clears_uploads_abandoned_while_unpacking(): void
    {
        $storage = app(SiteStorage::class);
        $abandoned = $storage->stagingDir();
        $inProgress = $storage->stagingDir();
        touch($abandoned, time() - 2 * 86400);

        $this->artisan('easyhost:sync-previews')->assertSuccessful();

        $this->assertDirectoryDoesNotExist($abandoned);
        $this->assertDirectoryExists($inProgress);
    }

    public function test_the_served_folder_is_never_collected(): void
    {
        [$site, $oldId] = $this->existingSite();
        // A current deployment whose row went missing (no foreign key holds it) keeps serving.
        DB::table('deployments')->where('id', $oldId)->delete();

        $this->assertTrue(app(PreviewSync::class)->reconcile($site->id));

        $this->assertSame('Version one', file_get_contents(app(SiteStorage::class)->currentLink($site->subdomain).'/index.html'));
    }

    public function test_an_upload_is_refused_if_the_site_left_the_workspace_while_unpacking(): void
    {
        [$site, $oldId] = $this->existingSite();
        $elsewhere = Workspace::create(['name' => 'Elsewhere', 'slug' => 'elsewhere']);
        $this->app->instance(ZipExtractor::class, new class($site->id, $elsewhere->id) extends ZipExtractor
        {
            public function __construct(private int $siteId, private int $workspaceId) {}

            public function extract(string $zipPath, string $targetDir): array
            {
                $stats = parent::extract($zipPath, $targetDir);
                Site::query()->whereKey($this->siteId)->update(['workspace_id' => $this->workspaceId]);

                return $stats;
            }
        });

        $this->actingAs($this->member)->post('/admin/sites/'.$site->id.'/zip', [
            'zip' => $this->archive(['index.html' => 'Not allowed any more']),
        ])->assertForbidden();

        $this->assertSame($oldId, $site->fresh()->current_deployment_id);
        $this->assertSame(1, $site->deployments()->count());
        $this->assertNoUnpackedUploadsLeft();
    }

    public function test_pruning_removes_only_expired_versions_after_the_switch(): void
    {
        [$site, $oldId] = $this->existingSite();
        config()->set('easyhost.keep_deployments', 1);
        $this->actingAs($this->member)->post('/admin/sites/'.$site->id.'/zip', [
            'zip' => $this->archive(['index.html' => 'Version two']),
        ])->assertRedirect(route('sunrice.admin.sites.edit', $site))->assertSessionHasNoErrors();

        $storage = app(SiteStorage::class);
        $this->assertDatabaseMissing('deployments', ['id' => $oldId]);
        $this->assertDirectoryDoesNotExist($storage->deploymentDir($site->subdomain, $oldId));
        $this->assertSame('Version two', file_get_contents($storage->currentLink($site->subdomain).'/index.html'));
    }

    public function test_invalid_replacement_keeps_the_live_deployment(): void
    {
        [$site, $oldId] = $this->existingSite();
        $edit = route('sunrice.admin.sites.edit', $site);
        $this->actingAs($this->member)->from($edit)->post('/admin/sites/'.$site->id.'/zip', [
            'zip' => $this->archive(['about.html' => 'Missing index']),
        ])->assertRedirect($edit)->assertSessionHasErrors(['zip']);

        $this->assertSame($oldId, $site->fresh()->current_deployment_id);
        $this->assertSame(1, $site->deployments()->count());
        $this->assertSame('Version one', file_get_contents(app(SiteStorage::class)->currentLink($site->subdomain).'/index.html'));
        $this->assertNoUnpackedUploadsLeft();
    }

    public function test_zip_upload_requires_deploy_permission_and_workspace_access(): void
    {
        [$site, $oldId] = $this->existingSite();
        $editor = User::factory()->create()->givePermissionTo(['sunrice.access', 'sites.create', 'sites.update']);
        $this->workspace->users()->attach($editor, ['role' => 'member']);
        $zip = $this->archive(['index.html' => 'Not deployed']);
        $this->actingAs($editor)->post('/admin/sites/zip', [...$this->siteInput(), 'zip' => $zip])->assertForbidden();
        $this->post('/admin/sites/'.$site->id.'/zip', ['zip' => $zip])->assertForbidden();
        $outsider = User::factory()->create()->assignRole('member');
        $this->actingAs($outsider)->post('/admin/sites/'.$site->id.'/zip', ['zip' => $zip])->assertNotFound();
        $this->assertSame($oldId, $site->fresh()->current_deployment_id);
    }

    public function test_create_and_edit_forms_expose_uploads_to_deployers(): void
    {
        [$site] = $this->existingSite();
        Workspace::create(['name' => 'Restricted', 'slug' => 'restricted']);
        $create = $this->actingAs($this->member)->get('/admin/sites/create')->assertOk()->viewData('page');
        $edit = $this->get(route('sunrice.admin.sites.edit', $site))->assertOk()->viewData('page');

        $this->assertSame('EasyHost/Sites/Edit', $create['component']);
        $this->assertSame('EasyHost/Sites/Edit', $edit['component']);
        $this->assertSame('/admin/sites/zip', $create['props']['easyhostSite']['url']);
        $this->assertSame('/admin/sites/'.$site->id.'/zip', $edit['props']['easyhostSite']['url']);

        // The sidebar's Workspace select offers only the user's workspaces, on both pages.
        $mine = [['value' => (string) $this->workspace->id, 'label' => 'Design', 'group' => null]];
        $this->assertSame($mine, $create['props']['easyhostSite']['workspaces']);
        $this->assertSame($mine, $edit['props']['easyhostSite']['workspaces']);
    }

    public function test_the_site_editor_page_gets_the_form_it_lays_out(): void
    {
        [$site] = $this->existingSite();
        $edit = $this->actingAs($this->member)->get(route('sunrice.admin.sites.edit', $site))->assertOk()->viewData('page');

        // public/easy-host/site-zip.js renders these itself: Name and Subdomain in the main column,
        // Workspace (as a select of the shared workspaces) and Published in the sidebar, then the Preview
        // card and its own Deployments card (SitePageRollbackTest).
        $this->assertSame(['name', 'subdomain', 'description', 'visual_style', 'workspace', 'published', 'recommended'], array_column($edit['props']['sections'][0]['fields'], 'name'));
        $this->assertSame($this->workspace->id, $edit['props']['values']['workspace']);
        $this->assertSame(['Preview', 'Reference use'], array_column($edit['props']['aside'], 'title'));
        $this->assertCount(1, $edit['props']['easyhostSite']['deployments']['items']);
        $this->assertTrue($edit['props']['can']['delete']);
        // Its Delete is the plain confirm; a "delete" row action with questions would need the stock dialog.
        $this->assertNull($edit['props']['deleteAction']);
    }

    public function test_site_editors_without_deploy_permission_get_the_same_editor_without_uploads(): void
    {
        [$site] = $this->existingSite();
        $editor = User::factory()->create()->givePermissionTo(['sunrice.access', 'sites.view', 'sites.create', 'sites.update']);
        $this->workspace->users()->attach($editor, ['role' => 'member']);

        $create = $this->actingAs($editor)->get('/admin/sites/create')->assertOk()->viewData('page');
        $edit = $this->get(route('sunrice.admin.sites.edit', $site))->assertOk()->viewData('page');

        foreach ([$create, $edit] as $page) {
            $this->assertSame('EasyHost/Sites/Edit', $page['component']);
            $this->assertNull($page['props']['easyhostSite']['url']);
            $this->assertSame([(string) $this->workspace->id], array_column($page['props']['easyhostSite']['workspaces'], 'value'));
        }

        // The stock editor stays available as a fallback.
        $standard = $this->get(route('sunrice.admin.sites.edit', ['record' => $site, 'standard_editor' => 1]))->assertOk()->viewData('page');
        $this->assertSame('Resources/Edit', $standard['component']);
        $this->assertNull($standard['props']['easyhostSite']);
        $standardCreate = $this->get('/admin/sites/create?standard_editor=1')->assertOk()->viewData('page');
        $this->assertSame('Resources/Edit', $standardCreate['component']);
        $this->assertNull($standardCreate['props']['easyhostSite']);
    }

    public function test_create_upload_rejects_an_inaccessible_workspace(): void
    {
        $other = Workspace::create(['name' => 'Other', 'slug' => 'other']);
        $this->actingAs($this->member)->from('/admin/sites/create')->post('/admin/sites/zip', [
            ...$this->siteInput(), 'workspace' => $other->id, 'zip' => $this->archive(['index.html' => 'Not deployed']),
        ])->assertRedirect('/admin/sites/create')->assertSessionHasErrors(['workspace']);

        $this->assertDatabaseCount('sites', 0);
        $this->assertNoUnpackedUploadsLeft();
    }

    public function test_zip_uploads_apply_the_configured_size_limit(): void
    {
        config()->set('easyhost.max_upload_mb', 1);
        $large = UploadedFile::fake()->create('large.zip', 1025, 'application/zip');
        $this->actingAs($this->member)->from('/admin/sites/create')->post('/admin/sites/zip', [
            ...$this->siteInput(), 'zip' => $large,
        ])->assertRedirect('/admin/sites/create')->assertSessionHasErrors(['zip']);
        $this->assertDatabaseCount('sites', 0);
    }

    private function siteInput(): array
    {
        return ['name' => 'Browser Demo', 'subdomain' => 'browser-demo', 'workspace' => $this->workspace->id, 'published' => true];
    }

    private function assertNoUnpackedUploadsLeft(): void
    {
        $staging = app(SiteStorage::class)->root().'/.staging';
        $this->assertSame([], is_dir($staging) ? array_values(array_diff(scandir($staging), ['.', '..'])) : []);
    }

    /** @return array{Site, int} */
    private function existingSite(): array
    {
        $manager = app(SiteManager::class);
        $site = $manager->create($this->workspace, 'Existing', 'existing', $this->member);
        $zip = $this->archive(['index.html' => 'Version one']);
        $deployment = $manager->deploy($site, $zip->getPathname(), $this->member);

        return [$site, $deployment->id];
    }

    private function archive(array $files): UploadedFile
    {
        $path = $this->fixtureDir.'/'.bin2hex(random_bytes(8)).'.zip';
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::CREATE));
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        return new UploadedFile($path, 'build.zip', 'application/zip', null, true);
    }
}
