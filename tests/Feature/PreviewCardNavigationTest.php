<?php

namespace Tests\Feature;

use App\Models\Site;
use App\Models\User;
use App\Models\Workspace;
use App\Providers\AppServiceProvider;
use App\Services\SiteManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Inertia\Support\Header;
use Sunrice\Admin\Actions\Permissions\SeedRoles;
use Sunrice\Admin\Actions\Permissions\SyncPermissions;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\TestCase;
use ZipArchive;

class PreviewCardNavigationTest extends TestCase
{
    use RefreshDatabase;

    private string $fixtureDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixtureDir = sys_get_temp_dir().'/easyhost-preview-card-'.bin2hex(random_bytes(8));
        File::makeDirectory($this->fixtureDir);
        config()->set('easyhost.sites_path', $this->fixtureDir.'/sites');
        config()->set('easyhost.preview_domain', 'host.example.test');
        app(SyncPermissions::class)->handle();
        app(SeedRoles::class)->handle();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->fixtureDir);
        parent::tearDown();
    }

    public function test_panel_shell_loads_the_versioned_preview_tab_script(): void
    {
        $hash = substr(hash_file('sha256', public_path('easy-host/preview-tabs.js')), 0, 12);
        $this->get(route('sunrice.admin.login'))->assertOk()
            ->assertSee('/easy-host/preview-tabs.js?v='.$hash, escape: false)
            ->assertSee('data-easyhost-preview-route="/admin/sites/__site__/preview"', escape: false);
        $this->get('/up')->assertOk()->assertDontSee('preview-tabs.js');
    }

    public function test_peek_allows_preview_frames_but_not_preview_scripts_in_the_admin_origin(): void
    {
        $origin = str_replace('://preview.', '://*.', (new Site(['subdomain' => 'preview']))->url());
        $this->app->getProvider(AppServiceProvider::class)->boot();
        $policy = $this->get(route('sunrice.admin.login'))->assertOk()->headers->get('Content-Security-Policy');
        $this->assertMatchesRegularExpression('~frame-src [^;]*'.preg_quote($origin, '~').'~', $policy);
        $this->assertDoesNotMatchRegularExpression('~script-src [^;]*'.preg_quote($origin, '~').'~', $policy);
        $this->assertStringContainsString("frame-ancestors 'none'", $policy);
    }

    public function test_open_preview_hands_the_browser_off_to_the_live_subdomain(): void
    {
        [$site, $member, $links, $headers] = $this->deployedSite();
        $target = $links['Open preview'];
        $this->assertStringStartsWith('/admin/sites/', $target);

        $this->get($target, $headers)
            ->assertStatus(409)->assertHeader(Header::LOCATION, $site->url());
        $this->get($target)->assertRedirect($site->url());

        $outsider = User::factory()->create()->assignRole('member');
        $this->actingAs($outsider)->get($target, $headers)->assertForbidden();
        $this->actingAs($member);
        app(SiteManager::class)->unpublish($site);
        $this->get($target)->assertNotFound();
    }

    public function test_download_zip_hands_off_to_a_native_attachment_request(): void
    {
        [$site, , $links, $headers] = $this->deployedSite();
        $target = $links['Download ZIP'].'?deployment='.$site->current_deployment_id;
        $native = route('sunrice.admin.sites.download', [
            'site' => $site,
            'deployment' => $site->current_deployment_id,
        ], absolute: false);

        $request = $this->get($target, $headers);
        try {
            $request->assertStatus(409)->assertHeader(Header::LOCATION, $native);
        } finally {
            if ($request->baseResponse instanceof BinaryFileResponse) {
                File::delete($request->baseResponse->getFile()->getPathname());
            }
        }

        $response = $this->get($native)->assertOk()->assertDownload()->assertHeader('content-type', 'application/zip');
        $attachment = $response->baseResponse;
        $this->assertInstanceOf(BinaryFileResponse::class, $attachment);
        $path = $attachment->getFile()->getPathname();
        $zip = new ZipArchive;
        $opened = $zip->open($path);
        try {
            $this->assertTrue($opened);
            $this->assertSame('<h1>Preview card fixture</h1>', $zip->getFromName('index.html'));
        } finally {
            if ($opened === true) {
                $zip->close();
            }
            File::delete($path);
        }
    }

    /** @return array{Site, User, array<string, string>, array<string, string>} */
    private function deployedSite(): array
    {
        $workspace = Workspace::create(['name' => 'Preview QA', 'slug' => 'preview-qa']);
        $member = User::factory()->create()->assignRole('member');
        $workspace->users()->attach($member->id, ['role' => 'member']);
        $manager = app(SiteManager::class);
        $site = $manager->create($workspace, 'Preview card fixture', 'preview-card', $member);

        $path = $this->fixtureDir.'/build.zip';
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::CREATE));
        $zip->addFromString('index.html', '<h1>Preview card fixture</h1>');
        $zip->close();
        $manager->deploy($site, $path, $member, 'test');
        $site->refresh();

        $page = $this->actingAs($member)->get(route('sunrice.admin.sites.edit', $site))->assertOk()->viewData('page');
        $links = array_column($page['props']['aside'][0]['links'], 'url', 'label');

        return [$site, $member, $links, [Header::INERTIA => 'true', Header::VERSION => $page['version']]];
    }
}
