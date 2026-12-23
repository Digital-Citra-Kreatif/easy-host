<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\McpOAuthClient;
use App\Models\McpOAuthCode;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Sunrice\Admin\Actions\Ai\CreateAiToken;
use Sunrice\Admin\Panel;
use Sunrice\Admin\Security\AccountGuard;
use Sunrice\Admin\Users\Impersonation;

final class McpOAuthController extends Controller
{
    public const SCOPE = 'mcp:use';

    public function protectedResourceMetadata(string $path = ''): JsonResponse
    {
        $mcpPath = ltrim($path !== '' ? $path : (string) config('sunrice-admin.ai.path', 'mcp'), '/');

        return $this->corsJson([
            'resource' => rtrim(url('/'.$mcpPath), '/'),
            'authorization_servers' => [rtrim(url('/'), '/')],
            'bearer_methods_supported' => ['header'],
            'scopes_supported' => [self::SCOPE],
        ]);
    }

    public function authorizationServerMetadata(): JsonResponse
    {
        return $this->corsJson([
            'issuer' => rtrim(url('/'), '/'),
            'authorization_endpoint' => route('mcp.oauth.authorize'),
            'token_endpoint' => route('mcp.oauth.token'),
            'registration_endpoint' => route('mcp.oauth.register'),
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none', 'client_secret_post', 'client_secret_basic'],
            'scopes_supported' => [self::SCOPE],
        ]);
    }

    public function register(Request $request): JsonResponse
    {
        $redirectUris = $request->input('redirect_uris');
        if (! is_array($redirectUris) || count($redirectUris) === 0 || count($redirectUris) > 10) {
            return $this->oauthError('invalid_redirect_uri', 'At least one (and at most 10) redirect_uris must be provided.', 400);
        }

        $validatedUris = [];
        foreach ($redirectUris as $uri) {
            if (! is_string($uri) || ! McpOAuthClient::isValidRedirectUri($uri)) {
                return $this->oauthError('invalid_redirect_uri', 'One or more redirect_uris are invalid or use a disallowed scheme.', 400);
            }
            $validatedUris[] = $uri;
        }

        $authMethod = (string) $request->input('token_endpoint_auth_method', 'none');
        if (! in_array($authMethod, ['none', 'client_secret_post', 'client_secret_basic'], true)) {
            return $this->oauthError('invalid_client_metadata', 'Unsupported token_endpoint_auth_method.', 400);
        }

        $clientName = $request->input('client_name');
        $name = is_string($clientName) && trim($clientName) !== '' ? trim($clientName) : 'MCP Client';

        [$client, $plainSecret] = McpOAuthClient::register($name, array_values(array_unique($validatedUris)), $authMethod);

        $payload = [
            'client_id' => $client->client_id,
            'client_name' => $client->name,
            'redirect_uris' => $client->redirect_uris,
            'grant_types' => ['authorization_code'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => $client->token_endpoint_auth_method,
            'client_id_issued_at' => $client->created_at?->getTimestamp() ?? time(),
        ];

        if ($plainSecret !== null) {
            $payload['client_secret'] = $plainSecret;
            $payload['client_secret_expires_at'] = 0;
        }

        return $this->corsJson($payload, 201);
    }

    public function showAuthorize(Request $request, Panel $panel): Response|RedirectResponse
    {
        abort_if(app(Impersonation::class)->active(), 403, 'Return to your own account before authorizing MCP access.');
        $guard = $panel->getGuard();
        if (Auth::guard($guard)->guest()) {
            return redirect()->guest(Route::has('sunrice.admin.login') ? route('sunrice.admin.login') : '/admin/login');
        }

        $validation = $this->validateAuthorizationRequest($request);
        if ($validation instanceof Response || $validation instanceof RedirectResponse) {
            return $validation;
        }

        /** @var User $user */
        $user = Auth::guard($guard)->user();
        $denialReason = $this->eligibilityError($user);

        return response()
            ->view('oauth.authorize', [
                'appName' => (string) config('app.name', 'Easy Host'),
                'client' => $validation['client'],
                'user' => $user,
                'denialReason' => $denialReason,
                'params' => [
                    'client_id' => $validation['client']->client_id,
                    'redirect_uri' => $validation['redirect_uri'],
                    'response_type' => 'code',
                    'code_challenge' => $validation['code_challenge'],
                    'code_challenge_method' => 'S256',
                    'state' => $validation['state'],
                    'scope' => $validation['scope'],
                    'resource' => $validation['resource'],
                ],
                'redirectHost' => $this->formatRedirectTarget($validation['redirect_uri']),
            ])
            ->header('X-Frame-Options', 'DENY')
            ->header('Content-Security-Policy', "frame-ancestors 'none'")
            ->header('Cache-Control', 'no-store');
    }

    public function approveAuthorize(Request $request, Panel $panel): Response|RedirectResponse
    {
        abort_if(app(Impersonation::class)->active(), 403, 'Return to your own account before authorizing MCP access.');
        $guard = $panel->getGuard();
        if (Auth::guard($guard)->guest()) {
            return redirect()->guest(Route::has('sunrice.admin.login') ? route('sunrice.admin.login') : '/admin/login');
        }

        $validation = $this->validateAuthorizationRequest($request);
        if ($validation instanceof Response || $validation instanceof RedirectResponse) {
            return $validation;
        }

        $redirectUri = $validation['redirect_uri'];
        $state = $validation['state'];

        if ($request->input('decision') !== 'approve') {
            return $this->redirectWithParams($redirectUri, array_filter([
                'error' => 'access_denied',
                'error_description' => 'The user denied the authorization request.',
                'state' => $state,
            ], fn ($v) => $v !== null && $v !== ''));
        }

        /** @var User $user */
        $user = Auth::guard($guard)->user();
        if ($denialReason = $this->eligibilityError($user)) {
            return $this->redirectWithParams($redirectUri, array_filter([
                'error' => 'access_denied',
                'error_description' => $denialReason,
                'state' => $state,
            ], fn ($v) => $v !== null && $v !== ''));
        }

        $readOnly = $request->boolean('read_only');

        [, $plainCode] = McpOAuthCode::issue(
            client: $validation['client'],
            user: $user,
            redirectUri: $redirectUri,
            codeChallenge: $validation['code_challenge'],
            scope: $validation['scope'],
            resource: $validation['resource'],
            readOnly: $readOnly,
        );

        return $this->redirectWithParams($redirectUri, array_filter([
            'code' => $plainCode,
            'state' => $state,
        ], fn ($v) => $v !== null && $v !== ''));
    }

    public function token(Request $request, CreateAiToken $createToken): JsonResponse
    {
        if ((string) $request->input('grant_type') !== 'authorization_code') {
            return $this->oauthError('unsupported_grant_type', 'Only grant_type=authorization_code is supported.', 400);
        }

        [$clientId, $clientSecret] = $this->extractClientCredentials($request);
        $code = (string) $request->input('code', '');
        $redirectUri = (string) $request->input('redirect_uri', '');
        $codeVerifier = (string) $request->input('code_verifier', '');

        if ($clientId === '' || $code === '' || $redirectUri === '' || $codeVerifier === '') {
            return $this->oauthError('invalid_request', 'Missing required parameters (code, client_id, redirect_uri, code_verifier).', 400);
        }

        $client = McpOAuthClient::query()->where('client_id', $clientId)->first();
        if ($client === null || ! $client->verifySecret($clientSecret)) {
            return $this->oauthError('invalid_client', 'Client authentication failed.', 401);
        }

        $authCode = McpOAuthCode::findByPlain($code);
        if (
            $authCode === null
            || $authCode->client_id !== $client->client_id
            || $authCode->redirect_uri !== $redirectUri
        ) {
            return $this->oauthError('invalid_grant', 'Invalid or expired authorization code.', 400);
        }

        $requestedResource = $request->input('resource');
        if (is_string($requestedResource) && $requestedResource !== '' && $authCode->resource !== null && rtrim($requestedResource, '/') !== rtrim($authCode->resource, '/')) {
            return $this->oauthError('invalid_grant', 'Resource parameter does not match the authorization request.', 400);
        }

        if (! $authCode->verifyPkce($codeVerifier)) {
            return $this->oauthError('invalid_grant', 'PKCE code_verifier verification failed.', 400);
        }

        if (! $authCode->consume()) {
            return $this->oauthError('invalid_grant', 'Authorization code has expired or was already used.', 400);
        }

        $user = $authCode->user;
        if ($user === null || $this->eligibilityError($user) !== null) {
            return $this->oauthError('access_denied', 'User is not permitted to connect AI agents.', 403);
        }

        $tokenDays = max(1, (int) config('easyhost.oauth_token_days', 90));
        $expiresAt = now()->addDays($tokenDays);

        [, $plainToken] = $createToken->handle(
            user: $user,
            name: $client->name.' (OAuth)',
            readOnly: $authCode->read_only,
            expiresAt: $expiresAt,
        );

        $client->forceFill(['last_used_at' => now()])->saveQuietly();

        return $this->corsJson([
            'access_token' => $plainToken,
            'token_type' => 'Bearer',
            'expires_in' => $tokenDays * 86400,
            'scope' => $authCode->scope ?: self::SCOPE,
        ])->header('Cache-Control', 'no-store')->header('Pragma', 'no-cache');
    }

    /**
     * @return array{client: McpOAuthClient, redirect_uri: string, code_challenge: string, state: ?string, scope: string, resource: ?string}|Response|RedirectResponse
     */
    private function validateAuthorizationRequest(Request $request): array|Response|RedirectResponse
    {
        $clientId = (string) $request->input('client_id', '');
        $redirectUri = (string) $request->input('redirect_uri', '');

        $client = $clientId !== '' ? McpOAuthClient::query()->where('client_id', $clientId)->first() : null;
        if ($client === null) {
            return $this->renderError('Unknown OAuth client', 'The client_id is missing or not registered with this server.');
        }

        if ($redirectUri === '' || ! $client->allowsRedirectUri($redirectUri)) {
            return $this->renderError('Invalid redirect URI', 'The redirect_uri does not match any URI registered for this client.');
        }

        $state = $request->input('state');
        $state = is_string($state) && $state !== '' ? $state : null;

        if ((string) $request->input('response_type', '') !== 'code') {
            return $this->redirectWithParams($redirectUri, array_filter([
                'error' => 'unsupported_response_type',
                'error_description' => 'Only response_type=code is supported.',
                'state' => $state,
            ], fn ($v) => $v !== null && $v !== ''));
        }

        $codeChallenge = (string) $request->input('code_challenge', '');
        $codeChallengeMethod = (string) $request->input('code_challenge_method', '');
        if ($codeChallengeMethod !== 'S256' || strlen($codeChallenge) < 43 || strlen($codeChallenge) > 128) {
            return $this->redirectWithParams($redirectUri, array_filter([
                'error' => 'invalid_request',
                'error_description' => 'PKCE with code_challenge_method=S256 is required.',
                'state' => $state,
            ], fn ($v) => $v !== null && $v !== ''));
        }

        $resource = $request->input('resource');
        $resource = is_string($resource) && trim($resource) !== '' ? trim($resource) : null;
        if ($resource !== null && ! $this->isAllowedResource($resource)) {
            return $this->redirectWithParams($redirectUri, array_filter([
                'error' => 'invalid_target',
                'error_description' => 'The requested resource does not match this MCP server.',
                'state' => $state,
            ], fn ($v) => $v !== null && $v !== ''));
        }

        $scope = $request->input('scope');
        $scope = is_string($scope) && trim($scope) !== '' ? trim($scope) : self::SCOPE;

        return [
            'client' => $client,
            'redirect_uri' => $redirectUri,
            'code_challenge' => $codeChallenge,
            'state' => $state,
            'scope' => $scope,
            'resource' => $resource,
        ];
    }

    private function isAllowedResource(string $resource): bool
    {
        $normalized = rtrim($resource, '/');
        $mcpPath = ltrim((string) config('sunrice-admin.ai.path', 'mcp'), '/');
        $allowed = [
            rtrim(url('/'), '/'),
            rtrim(url('/'.$mcpPath), '/'),
        ];

        return in_array($normalized, $allowed, true);
    }

    private function eligibilityError(User $user): ?string
    {
        if (! $user->can(Panel::ACCESS)) {
            return 'Your account does not have permission to access the admin panel.';
        }

        if (! $user->can('sunrice.ai.connect')) {
            return 'Your account does not have the "Connect AI agents" permission.';
        }

        if (app(AccountGuard::class)->isLocked($user)) {
            return 'Your account is locked. Ask an administrator to unlock it.';
        }

        return null;
    }

    /** @return array{0: string, 1: ?string} */
    private function extractClientCredentials(Request $request): array
    {
        $basicUser = $request->getUser();
        if (is_string($basicUser) && $basicUser !== '') {
            return [$basicUser, $request->getPassword()];
        }

        return [
            (string) $request->input('client_id', ''),
            is_string($request->input('client_secret')) ? $request->input('client_secret') : null,
        ];
    }

    /** @param  array<string, string>  $params */
    private function redirectWithParams(string $baseUri, array $params): RedirectResponse
    {
        $separator = str_contains($baseUri, '?') ? '&' : '?';

        return redirect()->away($baseUri.$separator.http_build_query($params));
    }

    private function formatRedirectTarget(string $uri): string
    {
        $parts = parse_url($uri);
        if (! is_array($parts)) {
            return $uri;
        }

        $scheme = $parts['scheme'] ?? '';
        $host = $parts['host'] ?? '';
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return $host !== '' ? "{$scheme}://{$host}{$port}" : $uri;
    }

    private function renderError(string $title, string $message): Response
    {
        return response()
            ->view('oauth.error', [
                'appName' => (string) config('app.name', 'Easy Host'),
                'title' => $title,
                'message' => $message,
            ], 400)
            ->header('X-Frame-Options', 'DENY')
            ->header('Content-Security-Policy', "frame-ancestors 'none'");
    }

    private function oauthError(string $error, string $description, int $status): JsonResponse
    {
        return $this->corsJson([
            'error' => $error,
            'error_description' => $description,
        ], $status)->header('Cache-Control', 'no-store');
    }

    /** @param  array<string, mixed>  $data */
    private function corsJson(array $data, int $status = 200): JsonResponse
    {
        return response()
            ->json($data, $status)
            ->header('Access-Control-Allow-Origin', '*')
            ->header('Access-Control-Allow-Methods', 'GET, POST, OPTIONS')
            ->header('Access-Control-Allow-Headers', 'Authorization, Content-Type, MCP-Protocol-Version');
    }
}
