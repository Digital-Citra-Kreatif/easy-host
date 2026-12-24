<?php

namespace Tests\Feature;

use App\Models\Deployment;
use App\Models\Site;
use App\Models\User;
use App\Models\Workspace;
use App\Services\SiteManager;
use App\Services\SiteStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Sunrice\Admin\Actions\Permissions\SeedRoles;
use Sunrice\Admin\Actions\Permissions\SyncPermissions;
use Tests\TestCase;
use ZipArchive;

/**
 * The site page lists the deployments itself (public/easy-host/site-zip.js): choosing an older one
 * rolls back to it, after a confirmation, through the list's own Roll back action.
 */
class SitePageRollbackTest extends TestCase
{
    use RefreshDatabase;

    private string $fixtureDir;

    private User $member;

    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtureDir = sys_get_temp_dir().'/easyhost-rollback-'.bin2hex(random_bytes(8));
        File::makeDirectory($this->fixtureDir);
        app(SyncPermissions::class)->handle();
        app(SeedRoles::class)->handle();
        $this->member = User::factory()->create(['name' => 'Mia'])->assignRole('member');
        $this->workspace = Workspace::create(['name' => 'Design', 'slug' => 'design']);
        $this->workspace->users()->attach($this->member, ['role' => 'member']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->fixtureDir);
        parent::tearDown();
    }

    public function test_the_site_page_lists_the_deployments_by_number_with_where_to_roll_back(): void
    {
        [$site, $one, $two] = $this->siteWithTwoBuilds();
        $page = $this->actingAs($this->member)->get(route('sunrice.admin.sites.edit', $site))->assertOk()->viewData('page');

        $deployments = $page['props']['easyhostSite']['deployments'];
        $this->assertSame('/admin/sites/'.$site->id.'/actions/rollback', $deployments['url']);
        $this->assertSame($two, $deployments['current']);
        $this->assertSame([$two, $one], array_column($deployments['items'], 'id'));
        $this->assertSame(['#'.$two.' (live)', '#'.$one], array_column($deployments['items'], 'label'));
        $this->assertSame('1 file · 11 B · mcp · Mia', $deployments['items'][1]['meta']);

        // The page draws that card itself; the stock editor keeps its read-only card, listing the same.
        $this->assertSame(['Preview', 'Reference use'], array_column($page['props']['aside'], 'title'));
        $stock = $this->get(route('sunrice.admin.sites.edit', ['record' => $site, 'standard_editor' => 1]))->assertOk()->viewData('page');
        $this->assertSame(['Preview', 'Reference use', 'Deployments'], array_column($stock['props']['aside'], 'title'));
        $listed = $stock['props']['aside'][2]['blocks'][0]['items'];
        foreach (['label', 'meta', 'at'] as $key) {
            $this->assertSame(array_column($listed, $key), array_column($deployments['items'], $key));
        }

        // Creating a site lists nothing.
        $create = $this->get('/admin/sites/create')->assertOk()->viewData('page');
        $this->assertNull($create['props']['easyhostSite']['deployments']);
    }

    public function test_choosing_an_older_deployment_rolls_back_to_it(): void
    {
        [$site, $one, $two] = $this->siteWithTwoBuilds();
        $edit = route('sunrice.admin.sites.edit', $site);

        $this->actingAs($this->member)->from($edit)
            ->post('/admin/sites/'.$site->id.'/actions/rollback', ['deployment' => $one])
            ->assertRedirect($edit)
            ->assertSessionHas('success', 'Now showing deployment #'.$one.'.');

        $site->refresh();
        $storage = app(SiteStorage::class);
        $this->assertSame($one, $site->current_deployment_id);
        $this->assertTrue($site->published);
        $this->assertSame($one, $storage->linkedDeployment($site->subdomain));
        $this->assertSame('Version one', file_get_contents($storage->currentLink($site->subdomain).'/index.html'));
        $this->assertDatabaseHas('sunrice_activity', ['action' => 'rollback', 'subject_type' => 'sites', 'subject_id' => (string) $site->id]);

        // The newer build stays listed, ready to switch back to.
        $deployments = $this->get($edit)->assertOk()->viewData('page')['props']['easyhostSite']['deployments'];
        $this->assertSame($one, $deployments['current']);
        $this->assertSame(['#'.$two, '#'.$one.' (live)'], array_column($deployments['items'], 'label'));
        $this->from($edit)->post($deployments['url'], ['deployment' => $two])->assertRedirect($edit);
        $this->assertSame($two, $site->fresh()->current_deployment_id);
        $this->assertSame('Version two', file_get_contents($storage->currentLink($site->subdomain).'/index.html'));
    }

    public function test_rolling_back_an_offline_site_keeps_it_offline(): void
    {
        [$site, $one] = $this->siteWithTwoBuilds();
        app(SiteManager::class)->unpublish($site);
        $edit = route('sunrice.admin.sites.edit', $site);

        $deployments = $this->actingAs($this->member)->get($edit)->assertOk()->viewData('page')['props']['easyhostSite']['deployments'];
        $this->assertStringEndsWith(' (current)', $deployments['items'][0]['label']);
        $this->assertNotNull($deployments['url']);

        $this->from($edit)->post($deployments['url'], ['deployment' => $one])->assertRedirect($edit);

        $site->refresh();
        $this->assertSame($one, $site->current_deployment_id);
        $this->assertFalse($site->published);
        $this->assertNull(app(SiteStorage::class)->servedDir($site->subdomain));
    }

    public function test_roll_back_stays_within_the_site_and_the_users_workspaces(): void
    {
        [$site, $one, $two] = $this->siteWithTwoBuilds();
        $other = app(SiteManager::class)->create($this->workspace, 'Other', 'other', $this->member);
        $foreign = app(SiteManager::class)->deploy($other, $this->zip('Other site'), $this->member)->id;
        $edit = route('sunrice.admin.sites.edit', $site);
        $url = '/admin/sites/'.$site->id.'/actions/rollback';

        // Another site's deployment: refused, and nothing changes.
        $this->actingAs($this->member)->from($edit)->post($url, ['deployment' => $foreign])
            ->assertRedirect($edit)->assertSessionHas('error', 'No such deployment to roll back to.');
        $this->assertSame($two, $site->fresh()->current_deployment_id);

        // Outside the site's workspace, the site isn't there at all.
        $stranger = User::factory()->create()->assignRole('member');
        $this->actingAs($stranger)->post($url, ['deployment' => $one])->assertNotFound();
        $this->assertSame($two, $site->fresh()->current_deployment_id);
    }

    public function test_a_site_with_nothing_deployed_offers_no_roll_back(): void
    {
        $site = app(SiteManager::class)->create($this->workspace, 'Empty', 'empty', $this->member);
        $page = $this->actingAs($this->member)->get(route('sunrice.admin.sites.edit', $site))->assertOk()->viewData('page');

        $this->assertSame(['url' => null, 'current' => null, 'items' => []], $page['props']['easyhostSite']['deployments']);
    }

    public function test_file_counts_read_naturally(): void
    {
        $this->assertSame(['0 files', '1 file', '2 files'], array_map(
            fn (int $count): string => (new Deployment(['file_count' => $count]))->humanFileCount(),
            [0, 1, 2],
        ));
    }

    public function test_a_user_without_panel_access_gets_no_site_page_data(): void
    {
        [$site] = $this->siteWithTwoBuilds();
        // Site rights without panel access (no default role is like this). The panel's middleware runs
        // before its access check, and the 403 page carries what the panel shares.
        $user = User::factory()->create()->givePermissionTo(['sites.view', 'sites.create', 'sites.update', 'sites.deploy']);
        $this->workspace->users()->attach($user, ['role' => 'member']);

        foreach ([route('sunrice.admin.sites.edit', $site), '/admin/sites/create'] as $url) {
            $page = $this->actingAs($user)->get($url)->assertForbidden()->viewData('page');
            $this->assertSame('Error', $page['component'], $url);
            $this->assertArrayHasKey('easyhostSite', $page['props'], $url);
            $this->assertNull($page['props']['easyhostSite'], $url);
        }
    }

    /** @return array{Site, int, int} the site, its first deployment and its second (current) one */
    private function siteWithTwoBuilds(): array
    {
        $manager = app(SiteManager::class);
        $site = $manager->create($this->workspace, 'Existing', 'existing', $this->member);
        $one = $manager->deploy($site, $this->zip('Version one'), $this->member)->id;
        $two = $manager->deploy($site->refresh(), $this->zip('Version two'), $this->member)->id;

        return [$site->refresh(), $one, $two];
    }

    private function zip(string $index): string
    {
        $path = $this->fixtureDir.'/'.bin2hex(random_bytes(8)).'.zip';
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::CREATE));
        $zip->addFromString('index.html', $index);
        $zip->close();

        return $path;
    }
}
