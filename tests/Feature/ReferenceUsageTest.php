<?php

namespace Tests\Feature;

use App\Ai\Tools\DeploySite;
use App\Ai\Tools\DownloadSite;
use App\Ai\Tools\EasyHostGuide;
use App\Ai\Tools\ListDeployments;
use App\Ai\Tools\ListSites;
use App\Ai\Tools\RecordReferenceUse;
use App\Models\Site;
use App\Models\SiteReference;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ReferenceUsage;
use App\Services\SiteManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use Sunrice\Admin\Actions\Permissions\SeedRoles;
use Sunrice\Admin\Actions\Permissions\SyncPermissions;
use Sunrice\Admin\Ai\AiToken;
use Sunrice\Admin\Ai\PanelServer;
use Sunrice\Admin\Ai\Tools\RunAction;
use Sunrice\Admin\Ai\Tools\SaveRecord;
use Sunrice\Admin\Resources\EditVersion;
use Tests\TestCase;
use ZipArchive;

class ReferenceUsageTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    private User $member;

    private Workspace $design;

    private Site $oak;

    private Site $noir;

    private Site $hidden;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/easyhost-refs-'.bin2hex(random_bytes(6));
        config()->set('easyhost.sites_path', $this->root);
        config()->set('easyhost.preview_domain', 'demo-ku.com');
        app(SyncPermissions::class)->handle();
        app(SeedRoles::class)->handle();
        $this->design = Workspace::create(['name' => 'Design', 'slug' => 'design']);
        $other = Workspace::create(['name' => 'Other', 'slug' => 'other']);
        $this->member = User::factory()->create()->assignRole('member');
        $this->design->users()->attach($this->member->id, ['role' => 'member']);
        $this->oak = $this->site('oak');
        $this->noir = $this->site('noir');
        $this->hidden = $this->site('hidden', $other);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    private function site(string $slug, ?Workspace $workspace = null): Site
    {
        return app(SiteManager::class)->create($workspace ?? $this->design, ucfirst($slug), $slug, $this->member);
    }

    private function mcp(string $tool, array $input, ?User $user = null): object
    {
        return PanelServer::actingAs($user ?? $this->member)->tool($tool, $input);
    }

    private function answer(object $response): array
    {
        $response->assertHasNoErrors();
        $content = (\Closure::bind(fn () => $this->content(), $response, $response))();

        return json_decode((string) $content[0], true, flags: JSON_THROW_ON_ERROR);
    }

    private function prepare(array $input): array
    {
        return $this->answer($this->mcp(DeploySite::class, $input + ['description' => 'Shop', 'visual_style' => 'Warm']));
    }

    private function upload(string $url, ?string $body = null): TestResponse
    {
        if ($body === null) {
            $path = tempnam(sys_get_temp_dir(), 'eh-ref-');
            $zip = new ZipArchive;
            $zip->open($path, ZipArchive::OVERWRITE);
            $zip->addFromString('index.html', 'hi');
            $zip->close();
            $body = file_get_contents($path);
            unlink($path);
        }

        return $this->call('POST', $url, server: ['CONTENT_TYPE' => 'application/zip'], content: $body);
    }

    private function counts(): array
    {
        return Site::query()->whereKey([$this->oak->id, $this->noir->id])->orderBy('id')->pluck('usage_count')->all();
    }

    public function test_a_deploy_counts_every_reference_once_per_project_and_only_after_the_upload(): void
    {
        $this->travelTo('2026-12-01 00:00:00');
        $before = $this->oak->fresh()->updated_at;
        $this->travelTo('2026-12-02 00:00:00');
        $first = $this->prepare(['name' => 'Shop', 'subdomain' => 'shop', 'references' => [$this->oak->id, (string) $this->noir->id, $this->oak->id]]);
        $this->assertSame([$this->oak->id, $this->noir->id], $first['pending_references']);
        $this->assertSame([0, 0], $this->counts());
        $this->upload($first['upload_url'], 'not a zip')->assertStatus(422);
        $this->assertSame([0, 0], $this->counts());
        $this->upload($first['upload_url'])->assertCreated()->assertJsonPath('references_counted', [$this->oak->id, $this->noir->id]);
        $this->assertSame([1, 1], $this->counts());
        $this->assertEquals($before, $this->oak->fresh()->updated_at);

        // A revision counts nothing again, never itself, and [] takes nothing away.
        $shop = Site::query()->where('subdomain', 'shop')->sole();
        $this->upload($this->prepare(['site' => 'shop', 'references' => [$this->oak->id, $shop->id]])['upload_url'])
            ->assertCreated()->assertJsonPath('references_counted', []);
        $this->upload($this->prepare(['site' => 'shop', 'references' => []])['upload_url'])->assertCreated();
        $this->assertSame([1, 1], $this->counts());
        $this->assertSame(0, $shop->fresh()->usage_count);

        // Another project counts, with the reference's build at that moment.
        $this->upload($this->prepare(['site' => 'oak', 'references' => []])['upload_url'])->assertCreated();
        $this->upload($this->prepare(['name' => 'Cafe', 'references' => [$this->oak->id]])['upload_url'])->assertCreated();
        $this->assertSame([2, 1], $this->counts());
        $this->assertSame($this->oak->fresh()->current_deployment_id, SiteReference::query()->latest('id')->first()->deployment_id);
    }

    public function test_a_deploy_without_references_works_and_counts_nothing(): void
    {
        foreach ([[], ['references' => null]] as $i => $input) {
            $prepared = $this->prepare(['name' => "Old $i", 'subdomain' => "old-$i"] + $input);
            $this->assertSame([], $prepared['pending_references']);
            $this->assertStringContainsString("site={$prepared['site']['id']}", $prepared['references_note']);
            $this->upload($prepared['upload_url'])->assertCreated()->assertJsonPath('references_counted', []);
        }
        $this->assertSame([0, 0], $this->counts());

        // The agent can still report afterwards; a later deploy without references takes nothing away.
        $this->answer($this->mcp(RecordReferenceUse::class, ['references' => [$this->oak->id], 'site' => $prepared['site']['id']]));
        $this->upload($this->prepare(['site' => 'old-1'])['upload_url'])->assertCreated();
        $this->assertSame([1, 0], $this->counts());
        $this->assertArrayNotHasKey('references_note', $this->prepare(['site' => 'old-1', 'references' => []]));
    }

    public function test_given_references_are_limited_to_the_users_sites(): void
    {
        $this->noir->delete();
        foreach (['oak', ['a' => 1], [$this->hidden->id], ['hidden'], [999], [$this->noir->id], [''], [[1]], range(1, 21)] as $bad) {
            $this->mcp(DeploySite::class, ['name' => 'Bad', 'description' => 'x', 'visual_style' => 'y', 'references' => $bad])->assertHasErrors();
        }
        $this->assertDatabaseMissing('sites', ['name' => 'Bad']);
        $schema = app(DeploySite::class)->toArray()['inputSchema'];
        $this->assertNotContains('references', $schema['required']);
        $this->assertSame('integer', $schema['properties']['references']['items']['type']);
    }

    public function test_projects_hosted_elsewhere_are_recorded_once_per_name_and_user(): void
    {
        $record = fn (array $input, ?User $user = null) => $this->mcp(RecordReferenceUse::class, $input + ['references' => [$this->oak->id]], $user);
        $this->assertSame([$this->oak->id], $this->answer($record(['project' => 'Toko  Kopi']))['counted']);
        $again = $this->answer($record(['project' => ' toko kopi ', 'references' => [$this->oak->id, $this->noir->id]]));
        $this->assertSame([$this->noir->id], $again['counted']);
        $this->assertSame([$this->oak->id], $again['not_counted_again']);
        $colleague = User::factory()->create()->assignRole('member');
        $this->design->users()->attach($colleague->id, ['role' => 'member']);
        $record(['project' => 'Toko Kopi'], $colleague)->assertHasNoErrors();
        $this->assertSame([2, 1], $this->counts());

        // For a site hosted here it is the same count as its deploys.
        $shop = $this->site('shop');
        $this->answer($record(['site' => $shop->id]));
        $this->upload($this->prepare(['site' => 'shop', 'references' => [$this->oak->id]])['upload_url'])->assertJsonPath('references_counted', []);
        $this->assertSame([3, 1], $this->counts());

        foreach ([[], ['project' => ' '], ['project' => "\u{00A0}"], ['project' => str_repeat('x', 121)], ['project' => 'A', 'site' => $shop->id], ['site' => $this->hidden->id], ['project' => 'A', 'references' => []], ['project' => 'A', 'references' => [$this->hidden->id]]] as $bad) {
            $record($bad)->assertHasErrors();
        }
        $viewer = User::factory()->create()->givePermissionTo(['sunrice.access', 'sites.view']);
        $this->design->users()->attach($viewer->id, ['role' => 'member']);
        $record(['project' => 'A'], $viewer)->assertHasErrors();
        // Enough for an app that only records: it can't deploy.
        $app = User::factory()->create()->givePermissionTo(['sunrice.access', 'sites.view', 'sites.record-references']);
        $this->design->users()->attach($app->id, ['role' => 'member']);
        $record(['project' => 'A'], $app)->assertHasNoErrors();
        $this->mcp(DeploySite::class, ['name' => 'X', 'description' => 'x', 'visual_style' => 'y', 'references' => []], $app)->assertHasErrors();
        $this->assertFalse(app(RecordReferenceUse::class)->isReadOnly());
    }

    public function test_a_download_counts_nothing_but_reminds_agents_that_can_report(): void
    {
        $this->upload($this->prepare(['site' => 'oak', 'references' => []])['upload_url'])->assertCreated();
        $reminder = $this->answer($this->mcp(DownloadSite::class, ['site' => 'oak']))['if_used_as_reference'];
        $this->assertStringContainsString("record_reference_use(references=[{$this->oak->id}]", $reminder);
        $this->assertSame([0, 0], $this->counts());

        $downloader = User::factory()->create()->givePermissionTo(['sunrice.access', 'sites.view', 'sites.download']);
        $this->design->users()->attach($downloader->id, ['role' => 'member']);
        $this->assertArrayNotHasKey('if_used_as_reference', $this->answer($this->mcp(DownloadSite::class, ['site' => 'oak'], $downloader)));
    }

    public function test_usage_is_listed_sorted_and_filtered_over_mcp_and_the_api(): void
    {
        $usage = app(ReferenceUsage::class);
        $this->travelTo('2026-10-01 08:00:00');
        $usage->record([$this->noir->id], 'Old', $this->member);
        $usage->record([$this->noir->id], 'Older', $this->member);
        $this->travelTo('2026-12-20 08:00:00');
        $usage->record([$this->oak->id], 'New', $this->member);
        $this->noir->update(['recommended' => true]);
        $list = fn (array $input = []) => $this->answer($this->mcp(ListSites::class, $input))['sites'];

        $this->assertSame(['oak', 'noir'], array_column($list(), 'subdomain'));
        $most = $list(['sort' => 'most_used']);
        $this->assertSame(['noir', 'oak'], array_column($most, 'subdomain'));
        $this->assertSame(['oak', 'noir'], array_column($list(['sort' => 'least_used']), 'subdomain'));
        $expected = ['recommended' => true, 'usage_count' => 2, 'usage_30d' => 0, 'last_used_at' => '2026-10-01T08:00:00Z'];
        $this->assertSame($expected, array_intersect_key($most[0], $expected));
        $this->assertSame([1, 1], [$most[1]['usage_count'], $most[1]['usage_30d']]);
        $this->assertSame(['noir'], array_column($list(['recommended' => true]), 'subdomain'));
        $this->mcp(ListSites::class, ['sort' => 'name'])->assertHasErrors();
        $this->mcp(ListSites::class, ['recommended' => 'yes'])->assertHasErrors();

        [, $token] = AiToken::issue((string) $this->member->id, 'Sync', true);
        $this->withToken($token)->getJson('/api/v1/sites')->assertOk()->assertJsonPath('data.1.usage_count', 2)
            ->assertJsonPath('data.1.recommended', true)->assertJsonPath('data.1.last_used_at', '2026-10-01T08:00:00Z')
            ->assertJsonPath('data.0.usage_30d', 1);
        $this->withToken($token)->getJson('/api/v1/sites/noir')->assertOk()->assertJsonPath('data.usage_count', 2);
    }

    public function test_the_panel_shows_usage_and_never_names_projects_or_references_of_other_workspaces(): void
    {
        $usage = app(ReferenceUsage::class);
        $usage->record([$this->oak->id], $this->hidden, null);
        $usage->record([$this->oak->id, $this->hidden->id], $this->noir, null);
        $props = fn (string $url) => $this->actingAs($this->member)->get($url)->assertOk()->viewData('page')['props'];

        $rows = $props('/admin/sites?sort=-usage_count')['rows']['data'];
        $this->assertSame([2, 0], array_map(fn ($row) => $row['cells']['usage_count'], $rows));
        $oak = $props("/admin/sites/{$this->oak->id}/edit")['aside'];
        $this->assertSame('2 projects', $oak[1]['blocks'][0]['rows'][0]['value']);
        $this->assertStringNotContainsStringIgnoringCase('hidden', json_encode($oak));
        $noir = $props("/admin/sites/{$this->noir->id}/edit")['aside'];
        $this->assertSame(['Oak'], array_column($noir[1]['blocks'][1]['items'], 'label'));
        $this->assertSame([$this->oak->id], $this->answer($this->mcp(ListDeployments::class, ['site' => 'noir']))['site']['references']);
    }

    public function test_marking_a_site_recommended_saves_even_when_it_was_used_meanwhile(): void
    {
        $edit = $this->actingAs($this->member)->get("/admin/sites/{$this->oak->id}/edit")->assertOk()->viewData('page')['props'];
        app(ReferenceUsage::class)->record([$this->oak->id], 'Meanwhile', null);
        $save = fn (array $input) => $this->put("/admin/sites/{$this->oak->id}", $input + $edit['values'], [EditVersion::HEADER => $edit['editVersion']]);
        $save(['recommended' => true])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertTrue($this->oak->fresh()->recommended);
        $this->assertSame(1, $this->oak->fresh()->usage_count);
        // A real edit in between is still refused.
        $save(['name' => 'Stale'])->assertSessionHasErrors();
        $this->assertSame('Oak', $this->oak->fresh()->name);
        $this->assertFalse(app(SiteManager::class)->clone($this->oak->fresh(), 'Copy', 'copy', null, null)->fresh()->recommended);
    }

    public function test_history_outlives_the_project_but_not_the_reference(): void
    {
        app(ReferenceUsage::class)->record([$this->oak->id], $this->noir, null);
        $this->noir->forceDelete();
        $this->assertSame(1, $this->oak->fresh()->usage_count);
        $this->assertNull(SiteReference::query()->sole()->project_site_id);
        // A new site never takes over a purged project's count.
        $this->assertSame([$this->oak->id], app(ReferenceUsage::class)->record([$this->oak->id, 999], $this->site('fresh'), null));
        $this->oak->forceDelete();
        $this->assertDatabaseCount('site_references', 0);
    }

    public function test_the_guides_action_and_edit_examples_work_as_written(): void
    {
        foreach ([1, 2] as $i) {
            $this->upload($this->prepare(['site' => 'oak', 'references' => []])['upload_url'])->assertCreated();
        }
        [$second, $first] = $this->oak->deployments()->pluck('id')->all();
        $guide = $this->answer($this->mcp(EasyHostGuide::class, ['topic' => 'manage']))['manage'];
        $this->assertSame(['publish', 'unpublish', 'rollback'], array_keys($guide['actions']['available']));
        $run = function (string $action) use ($guide): void {
            $ids = str_replace('<site_id>', (string) $this->oak->id, $guide['actions']['available'][$action]['ids']);
            $this->answer($this->mcp(RunAction::class, ['resource' => $guide['actions']['resource'], 'action' => $action, 'ids' => $ids]));
        };
        $run('unpublish');
        $this->assertFalse($this->oak->fresh()->published);
        $run('publish');
        $this->assertTrue($this->oak->fresh()->published);
        $this->assertSame($second, $this->oak->fresh()->current_deployment_id);
        $run('rollback');
        $this->assertSame($first, $this->oak->fresh()->current_deployment_id);

        $this->assertStringContainsString('values={name', $guide['records']);
        $this->answer($this->mcp(SaveRecord::class, ['resource' => 'sites', 'id' => (string) $this->oak->id, 'values' => ['recommended' => true]]));
        $this->assertTrue($this->oak->fresh()->recommended);
        $this->assertSame('Oak', $this->oak->fresh()->name);
    }
}
