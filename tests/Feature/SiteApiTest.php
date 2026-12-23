<?php

namespace Tests\Feature;

use App\Models\Site;
use App\Models\User;
use App\Models\Workspace;
use App\Services\SiteManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Sunrice\Admin\Actions\Permissions\SeedRoles;
use Sunrice\Admin\Actions\Permissions\SyncPermissions;
use Sunrice\Admin\Ai\AiToken;
use Tests\TestCase;
use ZipArchive;

class SiteApiTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    private Workspace $design;

    private Workspace $other;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('easyhost.preview_domain', 'demo-ku.com');
        config()->set('easyhost.preview_scheme', 'https');
        app(SyncPermissions::class)->handle();
        app(SeedRoles::class)->handle();
        $this->design = Workspace::create(['name' => 'Design', 'slug' => 'design']);
        $this->other = Workspace::create(['name' => 'Other', 'slug' => 'other']);
        $this->member = User::factory()->create();
        $this->member->assignRole('member');
        $this->design->users()->attach($this->member->id, ['role' => 'member']);
    }

    private function api(string $path, ?User $user = null, bool $readOnly = true): TestResponse
    {
        [, $plain] = AiToken::issue((string) ($user ?? $this->member)->id, 'Sync', $readOnly);

        return $this->withToken($plain)->getJson(str_starts_with($path, 'http') ? $path : '/api/v1/'.$path);
    }

    private function site(string $slug, ?Workspace $workspace = null): Site
    {
        return app(SiteManager::class)->create($workspace ?? $this->design, ucfirst($slug), $slug, $this->member);
    }

    private function deploy(Site $site, string $html): int
    {
        $path = tempnam(sys_get_temp_dir(), 'eh-api-');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('index.html', $html);
        $zip->addFromString('css/main.css', 'body{}');
        $zip->close();
        try {
            return app(SiteManager::class)->deploy($site, $path, $this->member, note: 'Build', context: [
                'description' => 'Oak furniture', 'visual_style' => 'Warm serif',
            ])->id;
        } finally {
            unlink($path);
        }
    }

    public function test_a_valid_token_and_permission_are_required(): void
    {
        $this->site('alpha');
        foreach (['sites', 'sites/alpha', 'sites/alpha/download'] as $path) {
            $this->getJson('/api/v1/'.$path)->assertUnauthorized();
        }
        $this->withToken(AiToken::PREFIX.str_repeat('a', 40))->getJson('/api/v1/sites')->assertUnauthorized();
        [, $expired] = AiToken::issue((string) $this->member->id, 'Old', true, now()->subMinute());
        $this->withToken($expired)->getJson('/api/v1/sites')->assertUnauthorized();

        $stranger = User::factory()->create()->givePermissionTo(['sunrice.access', 'sunrice.ai.connect']);
        $this->design->users()->attach($stranger->id, ['role' => 'member']);
        $this->api('sites', $stranger)->assertForbidden();
        $this->api('sites/alpha/download', $stranger)->assertForbidden();
        $this->withToken($expired)->postJson('/api/v1/sites')->assertStatus(405);
    }

    public function test_sites_are_structured_filtered_and_limited_to_the_users_workspaces(): void
    {
        $alpha = $this->site('alpha');
        $build = $this->deploy($alpha, 'one');
        $this->site('beta');
        $hidden = $this->site('hidden', $this->other);
        $this->deploy($hidden, 'secret');

        $list = $this->api('sites')->assertOk()->assertJsonPath('meta.total', 2)->assertJsonPath('meta.next_after', null)
            ->assertJsonPath('data.0.subdomain', 'alpha')
            ->assertJsonPath('data.0.url', 'https://alpha.demo-ku.com')
            ->assertJsonPath('data.0.status', 'live')
            ->assertJsonPath('data.0.description', 'Oak furniture')
            ->assertJsonPath('data.0.visual_style', 'Warm serif')
            ->assertJsonPath('data.0.workspace.slug', 'design')
            ->assertJsonPath('data.0.current_deployment_id', $build)
            ->assertJsonPath('data.0.current_deployment.file_count', 2)
            ->assertJsonPath('data.1.status', 'empty')
            ->assertJsonPath('data.1.current_deployment', null);
        $this->assertStringNotContainsString('hidden', $list->getContent());

        $this->api('sites?search=oak')->assertJsonPath('meta.total', 1);
        $this->api('sites?workspace=other')->assertJsonPath('meta.total', 0);
        foreach (['hidden', (string) $hidden->id] as $id) {
            $this->api("sites/$id")->assertNotFound();
            $this->api("sites/$id/download")->assertNotFound();
        }
        foreach (['limit=0', 'limit=101', 'after=x', 'updated_since=nope'] as $bad) {
            $this->api('sites?'.$bad)->assertUnprocessable();
        }

        $admin = User::factory()->create();
        $admin->assignRole(config('sunrice-admin.super_admin_role', 'super-admin'));
        $this->api('sites', $admin)->assertJsonPath('meta.total', 3);
        $this->api('sites/hidden/download', $admin)->assertOk();
    }

    public function test_paging_never_skips_a_site_when_one_is_deleted_between_pages(): void
    {
        $sites = array_map(fn (int $i) => $this->site("demo-$i"), range(1, 5));
        $first = $this->api('sites?limit=2')->assertJsonPath('meta.next_after', $sites[1]->id);
        $sites[0]->delete();
        $second = $this->api('sites?limit=2&after='.$first->json('meta.next_after'));
        $third = $this->api('sites?limit=2&after='.$second->json('meta.next_after'))->assertJsonPath('meta.next_after', null);
        $this->assertSame(
            array_column($sites, 'id'),
            array_column([...$first->json('data'), ...$second->json('data'), ...$third->json('data')], 'id'),
        );
    }

    public function test_updated_since_returns_only_changes_and_deletions(): void
    {
        $this->travelTo('2026-12-01 00:00:00');
        $old = $this->site('old');
        $changed = $this->site('changed');
        $gone = $this->site('gone');
        $this->travelTo('2026-12-02 00:00:00');
        $since = $this->api('sites')->json('meta.next_updated_since');
        $this->assertSame('2026-12-01T23:59:00Z', $since);

        $this->travelTo('2026-12-03 00:00:00');
        $build = $this->deploy($changed, 'new');
        $gone->delete();
        $this->api('sites?updated_since='.$since)->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.id', $changed->id)
            ->assertJsonPath('data.0.current_deployment_id', $build)
            ->assertJsonPath('data.1.id', $gone->id)
            ->assertJsonPath('data.1.status', 'deleted');
        // An offset is honoured: midnight in Jakarta on the 3rd is 17:00 UTC on the 2nd.
        $this->api('sites?updated_since='.urlencode('2026-12-03T08:00:00+07:00'))->assertJsonPath('meta.total', 0);
        $this->api('sites')->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.id', $old->id);
        $this->api('sites/gone')->assertNotFound();
        $this->api('sites/gone/download')->assertNotFound();
    }

    public function test_site_detail_lists_versions_and_a_read_only_token_downloads_each_zip(): void
    {
        $site = $this->site('alpha');
        $this->api('sites/alpha/download')->assertNotFound();
        $first = $this->deploy($site, 'one');
        $second = $this->deploy($site, 'two');
        $foreign = $this->deploy($this->site('beta'), 'beta');

        $detail = $this->api('sites/alpha')->assertOk()->assertJsonCount(2, 'data.deployments')
            ->assertJsonPath('data.deployments.0.id', $second)->assertJsonPath('data.deployments.0.live', true)
            ->assertJsonPath('data.deployments.1.id', $first)->assertJsonPath('data.deployments.1.current', false)
            ->assertJsonPath('data.deployments.1.created_by', $this->member->name);
        $this->api('sites/'.$site->id)->assertJsonPath('data.subdomain', 'alpha');

        foreach ([[$detail->json('data.current_deployment.download_url'), 'two'], [$detail->json('data.deployments.1.download_url'), 'one'], ['sites/alpha/download', 'two']] as [$url, $html]) {
            $response = $this->api($url)->assertOk()->assertHeader('content-type', 'application/zip');
            $this->assertStringContainsString('no-store', $response->headers->get('cache-control'));
            $this->assertStringNotContainsString('public', $response->headers->get('cache-control'));
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($response->baseResponse->getFile()->getPathname()));
            $this->assertSame($html, $zip->getFromName('index.html'));
            $this->assertSame('body{}', $zip->getFromName('css/main.css'));
            $zip->close();
            unlink($response->baseResponse->getFile()->getPathname());
        }
        $this->api("sites/alpha/download?deployment=$foreign")->assertNotFound();
        $this->api('sites/alpha/download?deployment=x')->assertUnprocessable();

        $viewer = User::factory()->create()->givePermissionTo(['sunrice.access', 'sunrice.ai.connect', 'sites.view']);
        $this->design->users()->attach($viewer->id, ['role' => 'member']);
        $this->api('sites/alpha', $viewer)->assertOk();
        $this->api('sites/alpha/download', $viewer)->assertForbidden();
    }
}
