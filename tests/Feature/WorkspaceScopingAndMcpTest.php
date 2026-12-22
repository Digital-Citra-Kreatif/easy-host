<?php

namespace Tests\Feature;

use App\Admin\SiteResource;
use App\Ai\Tools\DeploySite;
use App\Ai\Tools\DownloadSite;
use App\Ai\Tools\EasyHostGuide;
use App\Ai\Tools\ListDeployments;
use App\Http\Controllers\PreviewController;
use App\Models\User;
use App\Models\Workspace;
use App\Services\SiteManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Sunrice\Admin\Actions\Permissions\SeedRoles;
use Sunrice\Admin\Actions\Permissions\SyncPermissions;
use Sunrice\Admin\Ai\PanelServer;
use Tests\TestCase;
use ZipArchive;

class WorkspaceScopingAndMcpTest extends TestCase
{
    use RefreshDatabase;

    private string $sitesRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sitesRoot = sys_get_temp_dir().'/easyhost-mcp-'.bin2hex(random_bytes(4));
        config()->set('easyhost.sites_path', $this->sitesRoot);
        config()->set('easyhost.preview_domain', 'demo-ku.com');
        config()->set('easyhost.preview_scheme', 'https');

        app(SyncPermissions::class)->handle();
        app(SeedRoles::class)->handle();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->sitesRoot);
        parent::tearDown();
    }

    private function mcpJson(object $response): array
    {
        $content = (\Closure::bind(fn () => $this->content(), $response, $response))();

        return json_decode((string) ($content[0] ?? '{}'), true, flags: JSON_THROW_ON_ERROR);
    }

    private function makeZipBytes(array $files): string
    {
        $path = tempnam(sys_get_temp_dir(), 'eh-zip-').'.zip';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        $bytes = file_get_contents($path);
        @unlink($path);

        return $bytes;
    }

    public function test_sites_list_domains_and_author_filters_respect_workspace_access(): void
    {
        $member = User::factory()->create();
        $member->assignRole('member');
        $other = User::factory()->create();
        $hidden = User::factory()->create();
        $manager = app(SiteManager::class);
        foreach (['alpha', 'beta', 'private'] as $slug) {
            $spaces[$slug] = Workspace::create(['name' => $slug, 'slug' => $slug]);
            if ($slug !== 'private') {
                $spaces[$slug]->users()->attach($member->id, ['role' => 'member']);
            }
        }
        $manager->create($spaces['alpha'], 'Main', 'main-site', $member);
        $manager->create($spaces['beta'], 'Beta', 'beta-site', $member);
        $manager->create($spaces['alpha'], 'Other', 'other-site', $other);
        $manager->create($spaces['private'], 'Hidden', 'hidden-site', $hidden);
        $this->actingAs($member);
        $props = $this->get('/admin/sites')->assertOk()->viewData('page')['props'];
        $filters = collect($props['filters'])->keyBy('name');
        $this->assertSame('Author', $filters['created_by']['label']);
        $this->assertEqualsCanonicalizing([$member->name, $other->name], array_column($filters['created_by']['options'], 'label'));
        $this->assertEqualsCanonicalizing(['alpha', 'beta'], array_column($filters['workspace_id']['options'], 'label'));
        $this->assertCount(3, $props['rows']['data']);
        $query = http_build_query(['filters' => ['created_by' => [$member->id], 'workspace_id' => [$spaces['alpha']->id]]]);
        $rows = $this->get('/admin/sites?'.$query)->assertOk()->viewData('page')['props']['rows']['data'];
        $this->assertCount(1, $rows);
        $this->assertSame('main-site.demo-ku.com', $rows[0]['cells']['subdomain']);
        $this->assertSame($member->name, $rows[0]['cells']['creator.name']);
    }

    public function test_workspace_scoping_isolates_members_and_allows_super_admin(): void
    {
        $wsA = Workspace::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $wsB = Workspace::create(['name' => 'Beta', 'slug' => 'beta']);

        $memberA = User::factory()->create();
        $memberA->assignRole('member');
        $wsA->users()->attach($memberA->id, ['role' => 'member']);

        $super = User::factory()->create();
        $super->assignRole(config('sunrice-admin.super_admin_role', 'super-admin'));

        $manager = app(SiteManager::class);
        $siteA = $manager->create($wsA, 'Alpha Site', 'alpha-site', $memberA);
        $siteB = $manager->create($wsB, 'Beta Site', 'beta-site', $super);

        // Member A only sees Alpha Site
        $this->actingAs($memberA);
        $this->assertSame([$siteA->id], SiteResource::query()->pluck('id')->all());

        // Member A cannot download Beta Site
        $this->get(route('sunrice.admin.sites.download', $siteB))->assertForbidden();

        // Super admin sees both
        $this->actingAs($super);
        $this->assertEqualsCanonicalizing([$siteA->id, $siteB->id], SiteResource::query()->pluck('id')->all());
    }

    public function test_mcp_deploy_list_deployments_and_signed_download_flow(): void
    {
        $ws = Workspace::create(['name' => 'Design', 'slug' => 'design']);
        $otherWs = Workspace::create(['name' => 'Other', 'slug' => 'other']);

        $designer = User::factory()->create();
        $designer->assignRole('member');
        $ws->users()->attach($designer->id, ['role' => 'member']);

        $otherSite = app(SiteManager::class)->create($otherWs, 'Secret', 'secret-site', null);

        $context = ['description' => 'Furniture catalog for interior designers to request samples.', 'visual_style' => 'Warm oak tones, serif headlines, large product photos.'];
        foreach ([[], ['description' => '   '], ['visual_style' => str_repeat('x', 601)]] as $bad) {
            PanelServer::actingAs($designer)->tool(DeploySite::class, ['name' => 'Incomplete', ...($bad ? $bad + $context : [])])->assertHasErrors();
        }
        $this->assertDatabaseMissing('sites', ['name' => 'Incomplete']);

        $schema = app(DeploySite::class)->toArray()['inputSchema'];
        foreach (array_keys($context) as $key) {
            $this->assertContains($key, $schema['required']);
            $this->assertSame(600, $schema['properties'][$key]['maxLength']);
        }

        // 1. Call deploy_site via MCP
        $response = PanelServer::actingAs($designer)->tool(DeploySite::class, [
            ...$context,
            'name' => 'Client Demo',
            'subdomain' => 'client-demo',
            'note' => 'Initial build',
        ]);
        $response->assertOk();
        $data = $this->mcpJson($response);

        $this->assertSame('client-demo', $data['site']['subdomain']);
        $this->assertSame('https://client-demo.demo-ku.com', $data['site']['url']);
        $this->assertNotEmpty($data['upload_url']);

        // 2. Upload zip to the returned single-use URL
        $zipBytes = $this->makeZipBytes([
            'index.html' => '<h1>Hello Client</h1>',
            'robots.txt' => "User-agent: *\nAllow: /\n",
        ]);

        $upload = $this->call('POST', $data['upload_url'], [], [], [], [
            'CONTENT_TYPE' => 'application/zip',
        ], $zipBytes);

        $upload->assertCreated()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('subdomain', 'client-demo')
            ->assertJsonPath('file_count', 2);

        // Token is single-use: second upload fails with 404
        $retry = $this->call('POST', $data['upload_url'], [], [], [], [
            'CONTENT_TYPE' => 'application/zip',
        ], $zipBytes);
        $retry->assertNotFound();

        // 3. list_deployments works for own workspace and denies other workspace
        $list = PanelServer::actingAs($designer)->tool(ListDeployments::class, ['site' => 'client-demo']);
        $list->assertOk();
        $listData = $this->mcpJson($list);
        $guide = $this->mcpJson(PanelServer::actingAs($designer)->tool(EasyHostGuide::class, ['topic' => 'context']));
        foreach ($context as $key => $value) {
            $this->assertSame($value, $guide['context']['sites'][0][$key]);
            $this->assertSame($value, $listData['site'][$key]);
            $upload->assertJsonPath($key, $value);
        }
        $this->assertCount(1, $listData['deployments']);
        $this->assertTrue($listData['deployments'][0]['live']);

        $denied = PanelServer::actingAs($designer)->tool(ListDeployments::class, ['site' => $otherSite->subdomain]);
        $denied->assertHasErrors();

        // 4. download_site returns signed URL that serves a valid ZIP
        $dlTool = PanelServer::actingAs($designer)->tool(DownloadSite::class, ['site' => 'client-demo']);
        $dlTool->assertOk();
        $dlData = $this->mcpJson($dlTool);

        $this->assertSame($context['visual_style'], $dlData['visual_style']);
        $dlResponse = $this->get($dlData['download_url']);
        $dlResponse->assertOk();
        $dlResponse->assertHeader('content-type', 'application/zip');

        $next = ['description' => 'Lighting store for architects.', 'visual_style' => 'Monochrome product grid with cobalt buttons.'];
        $pending = $this->mcpJson(PanelServer::actingAs($designer)->tool(DeploySite::class, ['site' => 'client-demo', ...$next]));
        $headers = ['CONTENT_TYPE' => 'application/zip'];
        $this->call('POST', $pending['upload_url'], [], [], [], $headers, 'bad zip')->assertStatus(422);
        $this->assertDatabaseHas('sites', ['subdomain' => 'client-demo', ...$context]);
        $this->call('POST', $pending['upload_url'], [], [], [], $headers, $zipBytes)->assertCreated();
        $this->assertDatabaseHas('sites', ['subdomain' => 'client-demo', ...$next]);

        $history = $this->mcpJson(PanelServer::actingAs($designer)->tool(ListDeployments::class, ['site' => 'client-demo']))['deployments'];
        $this->assertSame($context['visual_style'], $history[1]['visual_style']);
        $this->assertSame($next['description'], $history[0]['description']);
        $this->assertStringContainsString('No file changes', $history[0]['changelog']);
        $this->assertSame($history[1]['id'], $history[0]['changes']['base_id']);
        $old = $this->mcpJson(PanelServer::actingAs($designer)->tool(DownloadSite::class, ['site' => 'client-demo', 'deployment' => $history[1]['id']]));
        $this->assertSame($context['description'], $old['description']);
        $this->assertSame($history[1]['changelog'], $old['changelog']);

        $downloader = User::factory()->create()->givePermissionTo(['sunrice.access', 'sites.download']);
        $ws->users()->attach($downloader->id, ['role' => 'member']);
        $downloadOnly = $this->mcpJson(PanelServer::actingAs($downloader)->tool(DownloadSite::class, ['site' => 'client-demo']));
        $this->assertNotEmpty($downloadOnly['download_url']);
        $this->assertArrayNotHasKey('description', $downloadOnly);
        $this->assertArrayNotHasKey('visual_style', $downloadOnly);
        $this->assertArrayNotHasKey('changelog', $downloadOnly);
        $this->actingAs($designer);

        // Unsigned URL is rejected
        $this->get(route('easyhost.sites.signed-download', ['site' => $data['site']['id']]))->assertForbidden();

        // 5. Preview controller serves with X-Robots-Tag noindex and forces robots.txt Disallow: /
        $controller = app(PreviewController::class);
        $page = $controller->show(Request::create('/'), 'client-demo', '');
        $this->assertSame(200, $page->getStatusCode());
        $this->assertSame('noindex, nofollow, noarchive', $page->headers->get('X-Robots-Tag'));

        $robots = $controller->show(Request::create('/robots.txt'), 'client-demo', 'robots.txt');
        $this->assertSame(200, $robots->getStatusCode());
        $this->assertSame("User-agent: *\nDisallow: /\n", $robots->getContent());
        $this->assertSame('noindex, nofollow, noarchive', $robots->headers->get('X-Robots-Tag'));
    }

    public function test_version_context_is_immutable_and_compares_against_the_rolled_back_build(): void
    {
        $ws = Workspace::create(['name' => 'Studio', 'slug' => 'studio']);
        $manager = app(SiteManager::class);
        $site = $manager->create($ws, 'Demo', 'my-demo', null);
        $site->update(['description' => 'Studio', 'visual_style' => 'Gray']);
        $deploy = function ($files) use ($manager, $site) {
            $path = $this->sitesRoot.'/test.zip';
            File::ensureDirectoryExists($this->sitesRoot);
            file_put_contents($path, $this->makeZipBytes($files));

            return $manager->deploy($site, $path, null, 'dashboard');
        };
        $first = $deploy(['index.html' => 'one', 'old.css' => 'x']);
        $site->update(['visual_style' => 'Blue']);
        $second = $deploy(['index.html' => 'two', 'new.js' => 'x']);
        $this->assertSame('Gray', $first->fresh()->visual_style);
        $this->assertSame('Blue', $second->visual_style);
        $this->assertSame(1, $second->changes['groups']['HTML']);
        $this->assertStringContainsString('Visual style updated', $second->changelog);
        foreach (['added', 'modified', 'removed'] as $key) {
            $this->assertSame(1, $second->changes[$key]);
        }
        $manager->rollback($site, $first);
        $this->assertSame('Gray', $site->visual_style);
        $third = $deploy(['index.html' => 'one', 'old.css' => 'x']);
        $this->assertSame($first->id, $third->changes['base_id']);
        $this->assertSame(0, $third->changes['modified']);
        $copy = $manager->clone($site, 'Cloned', 'cloned', $ws, null);
        $this->assertSame('Gray', $copy->currentDeployment->visual_style);
        $this->assertSame('clone', $copy->currentDeployment->changes['kind']);
    }

    public function test_easyhost_guide_returns_scoped_context_and_supports_topic_filter(): void
    {
        $wsA = Workspace::create(['name' => 'Design', 'slug' => 'design']);
        $wsB = Workspace::create(['name' => 'Private', 'slug' => 'private']);

        $designer = User::factory()->create();
        $designer->assignRole('member');
        $wsA->users()->attach($designer->id, ['role' => 'member']);

        $manager = app(SiteManager::class);
        $manager->create($wsA, 'Landing', 'landing', $designer);
        $manager->create($wsB, 'Secret', 'secret', null);

        // Full guide returns all sections and only the user's workspaces/sites
        $all = PanelServer::actingAs($designer)->tool(EasyHostGuide::class, []);
        $all->assertOk();
        $data = $this->mcpJson($all);

        $this->assertArrayHasKey('context', $data);
        $this->assertArrayHasKey('deploy', $data);
        $this->assertArrayHasKey('manage', $data);
        $this->assertArrayHasKey('limits', $data);
        $this->assertSame(['design'], array_column($data['context']['workspaces'], 'slug'));
        $this->assertSame(['landing'], array_column($data['context']['sites'], 'subdomain'));

        // Topic filter returns only the requested section to save tokens
        $ctxOnly = PanelServer::actingAs($designer)->tool(EasyHostGuide::class, ['topic' => 'context']);
        $ctxOnly->assertOk();
        $ctxData = $this->mcpJson($ctxOnly);
        $this->assertSame(['context'], array_keys($ctxData));

        // Invalid topic returns an error
        $invalid = PanelServer::actingAs($designer)->tool(EasyHostGuide::class, ['topic' => 'unknown']);
        $invalid->assertHasErrors();
    }
}
