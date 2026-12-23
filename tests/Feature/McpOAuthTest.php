<?php

namespace Tests\Feature;

use App\Models\McpOAuthClient;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Sunrice\Admin\Actions\Permissions\SeedRoles;
use Sunrice\Admin\Actions\Permissions\SyncPermissions;
use Sunrice\Admin\Ai\AiToken;
use Sunrice\Admin\Users\Impersonation;
use Tests\TestCase;

class McpOAuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(SyncPermissions::class)->handle();
        app(SeedRoles::class)->handle();
    }

    /** @return array{0: string, 1: string} [verifier, challenge] */
    private function makePkce(): array
    {
        $verifier = bin2hex(random_bytes(32));
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        return [$verifier, $challenge];
    }

    public function test_unauthenticated_mcp_request_advertises_oauth_resource_metadata(): void
    {
        $response = $this->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
        ]);

        $response->assertUnauthorized();
        $header = (string) $response->headers->get('WWW-Authenticate');
        $this->assertStringContainsString('Bearer', $header);
        $this->assertStringContainsString('resource_metadata=', $header);
        $this->assertStringContainsString('/.well-known/oauth-protected-resource/mcp', $header);
    }

    public function test_well_known_discovery_endpoints_return_valid_metadata(): void
    {
        $this->getJson('/.well-known/oauth-protected-resource/mcp')
            ->assertOk()
            ->assertJsonPath('resource', url('/mcp'))
            ->assertJsonPath('authorization_servers.0', rtrim(url('/'), '/'))
            ->assertJsonPath('scopes_supported.0', 'mcp:use');

        $this->getJson('/.well-known/oauth-authorization-server')
            ->assertOk()
            ->assertJsonPath('issuer', rtrim(url('/'), '/'))
            ->assertJsonPath('authorization_endpoint', route('mcp.oauth.authorize'))
            ->assertJsonPath('token_endpoint', route('mcp.oauth.token'))
            ->assertJsonPath('registration_endpoint', route('mcp.oauth.register'))
            ->assertJsonPath('code_challenge_methods_supported.0', 'S256');

        // Stateless OAuth endpoints must not carry the `web` (session/CSRF) middleware group
        foreach (['mcp.oauth.protected-resource', 'mcp.oauth.authorization-server', 'mcp.oauth.register', 'mcp.oauth.token'] as $name) {
            $route = app('router')->getRoutes()->getByName($name);
            $this->assertNotNull($route);
            $this->assertNotContains('web', $route->gatherMiddleware(), "Route {$name} must not use web middleware");
        }
    }

    public function test_impersonation_cannot_grant_persistent_oauth_access(): void
    {
        $actor = User::factory()->create()->assignRole('super-admin');
        $target = User::factory()->create()->assignRole('member');
        [$client] = McpOAuthClient::register('QA', ['http://localhost:9876/cb']);
        [, $challenge] = $this->makePkce();
        $params = ['client_id' => $client->client_id, 'redirect_uri' => 'http://localhost:9876/cb', 'response_type' => 'code', 'code_challenge' => $challenge, 'code_challenge_method' => 'S256'];
        $this->actingAs($actor)->post('/admin/users/'.$target->id.'/actions/impersonate')->assertSessionHas(Impersonation::SESSION);
        $this->assertAuthenticatedAs($target);
        $this->get('/oauth/authorize?'.http_build_query($params))->assertForbidden();
        $this->post('/oauth/authorize', $params + ['decision' => 'approve'])->assertForbidden();
        $this->assertDatabaseCount('mcp_oauth_codes', 0);
    }

    public function test_full_oauth_pkce_flow_issues_working_mcp_bearer_token(): void
    {
        $user = User::factory()->create();
        $user->assignRole('member');

        // 1. Dynamic Client Registration
        $reg = $this->postJson('/oauth/register', [
            'client_name' => 'Claude Code',
            'redirect_uris' => ['http://127.0.0.1:41234/callback'],
            'token_endpoint_auth_method' => 'none',
        ])->assertCreated();

        $clientId = $reg->json('client_id');
        $this->assertStringStartsWith('mcp_', $clientId);

        [$verifier, $challenge] = $this->makePkce();
        $authorizeParams = [
            'client_id' => $clientId,
            'redirect_uri' => 'http://127.0.0.1:41234/callback',
            'response_type' => 'code',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'state' => 'xyz-state',
            'resource' => url('/mcp'),
        ];

        // 2. Guest is redirected to admin login
        $this->get('/oauth/authorize?'.http_build_query($authorizeParams))
            ->assertRedirect(route('sunrice.admin.login'));

        // 3. Signed-in user sees consent screen
        $this->actingAs($user)
            ->get('/oauth/authorize?'.http_build_query($authorizeParams))
            ->assertOk()
            ->assertSee('Authorize Claude Code')
            ->assertHeader('X-Frame-Options', 'DENY');

        // 4. User approves -> redirected with code & state
        $approve = $this->actingAs($user)
            ->post('/oauth/authorize', array_merge($authorizeParams, ['decision' => 'approve']));

        $approve->assertRedirect();
        $location = (string) $approve->headers->get('Location');
        $this->assertStringStartsWith('http://127.0.0.1:41234/callback?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame('xyz-state', $query['state'] ?? null);
        $this->assertNotEmpty($query['code'] ?? null);

        // 5. Wrong PKCE verifier is rejected
        $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'code' => $query['code'],
            'client_id' => $clientId,
            'redirect_uri' => 'http://127.0.0.1:41234/callback',
            'code_verifier' => str_repeat('a', 64),
        ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        // 6. Valid PKCE verifier exchanges code for an AiToken (sra_...)
        $tokenRes = $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'code' => $query['code'],
            'client_id' => $clientId,
            'redirect_uri' => 'http://127.0.0.1:41234/callback',
            'code_verifier' => $verifier,
            'resource' => url('/mcp'),
        ])->assertOk();

        $accessToken = $tokenRes->json('access_token');
        $this->assertStringStartsWith('sra_', $accessToken);
        $this->assertSame('Bearer', $tokenRes->json('token_type'));

        // 7. Replaying the same authorization code fails
        $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'code' => $query['code'],
            'client_id' => $clientId,
            'redirect_uri' => 'http://127.0.0.1:41234/callback',
            'code_verifier' => $verifier,
        ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        // 8. Token is stored in sunrice_ai_tokens and authenticates against /mcp
        $stored = AiToken::findValid($accessToken);
        $this->assertNotNull($stored);
        $this->assertSame('Claude Code (OAuth)', $stored->name);
        $this->assertFalse($stored->read_only);

        $mcpRes = $this->withToken($accessToken)->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-03-26',
                'capabilities' => [],
                'clientInfo' => ['name' => 'Claude Code', 'version' => '1.0'],
            ],
        ]);
        $mcpRes->assertOk();
    }

    public function test_denying_consent_redirects_with_access_denied(): void
    {
        $user = User::factory()->create();
        $user->assignRole('member');

        [$client] = McpOAuthClient::register('Cursor', ['cursor://anysphere.cursor-retrieval/oauth/callback']);
        [, $challenge] = $this->makePkce();

        $res = $this->actingAs($user)->post('/oauth/authorize', [
            'client_id' => $client->client_id,
            'redirect_uri' => 'cursor://anysphere.cursor-retrieval/oauth/callback',
            'response_type' => 'code',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'state' => 'deny-state',
            'decision' => 'deny',
        ]);

        $res->assertRedirect();
        $location = (string) $res->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame('access_denied', $query['error'] ?? null);
        $this->assertSame('deny-state', $query['state'] ?? null);
    }

    public function test_registration_rejects_disallowed_redirect_uri_schemes_and_non_loopback_http(): void
    {
        $this->postJson('/oauth/register', [
            'client_name' => 'Evil',
            'redirect_uris' => ['javascript:alert(1)'],
        ])->assertStatus(400)->assertJsonPath('error', 'invalid_redirect_uri');

        $this->postJson('/oauth/register', [
            'client_name' => 'Insecure',
            'redirect_uris' => ['http://example.com/callback'],
        ])->assertStatus(400)->assertJsonPath('error', 'invalid_redirect_uri');
    }

    public function test_read_only_checkbox_mints_read_only_ai_token(): void
    {
        $user = User::factory()->create();
        $user->assignRole('member');

        [$client] = McpOAuthClient::register('Inspector', ['http://localhost:6274/oauth/callback']);
        [$verifier, $challenge] = $this->makePkce();

        $approve = $this->actingAs($user)->post('/oauth/authorize', [
            'client_id' => $client->client_id,
            'redirect_uri' => 'http://localhost:6274/oauth/callback',
            'response_type' => 'code',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'decision' => 'approve',
            'read_only' => '1',
        ]);

        parse_str((string) parse_url((string) $approve->headers->get('Location'), PHP_URL_QUERY), $query);

        $tokenRes = $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'code' => $query['code'],
            'client_id' => $client->client_id,
            'redirect_uri' => 'http://localhost:6274/oauth/callback',
            'code_verifier' => $verifier,
        ])->assertOk();

        $stored = AiToken::findValid($tokenRes->json('access_token'));
        $this->assertNotNull($stored);
        $this->assertTrue($stored->read_only);
    }
}
