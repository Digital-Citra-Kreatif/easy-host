<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Dynamically registered MCP OAuth 2.1 client (RFC 7591).
 *
 * @property int $id
 * @property string $client_id
 * @property string $name
 * @property list<string> $redirect_uris
 * @property string $token_endpoint_auth_method
 * @property string|null $client_secret_hash
 * @property Carbon|null $last_used_at
 */
class McpOAuthClient extends Model
{
    protected $table = 'mcp_oauth_clients';

    protected $guarded = [];

    protected $hidden = ['client_secret_hash'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'redirect_uris' => 'array',
            'last_used_at' => 'datetime',
        ];
    }

    /**
     * Register a new OAuth client and return [client, plainSecret|null].
     *
     * @param  list<string>  $redirectUris
     * @return array{0: self, 1: ?string}
     */
    public static function register(string $name, array $redirectUris, string $authMethod = 'none'): array
    {
        $clientId = 'mcp_'.Str::random(32);
        $plainSecret = $authMethod === 'none' ? null : 'mcps_'.Str::random(40);

        $client = static::query()->create([
            'client_id' => $clientId,
            'name' => Str::limit(trim($name) !== '' ? trim($name) : 'MCP Client', 120, ''),
            'redirect_uris' => array_values($redirectUris),
            'token_endpoint_auth_method' => $authMethod,
            'client_secret_hash' => $plainSecret !== null ? hash('sha256', $plainSecret) : null,
        ]);

        return [$client, $plainSecret];
    }

    public function verifySecret(?string $secret): bool
    {
        if ($this->token_endpoint_auth_method === 'none') {
            return true;
        }

        if ($secret === null || $secret === '' || $this->client_secret_hash === null) {
            return false;
        }

        return hash_equals($this->client_secret_hash, hash('sha256', $secret));
    }

    /**
     * Check whether a redirect URI matches one registered for this client.
     * Supports exact matching and RFC 8252 loopback dynamic ports.
     */
    public function allowsRedirectUri(string $uri): bool
    {
        foreach ($this->redirect_uris as $registered) {
            if ($registered === $uri) {
                return true;
            }

            if ($this->matchesLoopbackUri($registered, $uri)) {
                return true;
            }
        }

        return false;
    }

    public static function isValidRedirectUri(string $uri): bool
    {
        if ($uri === '' || strlen($uri) > 1000 || preg_match('/[\r\n\s]/', $uri)) {
            return false;
        }

        $parts = parse_url($uri);
        if (! is_array($parts) || empty($parts['scheme']) || isset($parts['fragment'])) {
            return false;
        }

        $scheme = strtolower($parts['scheme']);
        if (! preg_match('/^[a-z][a-z0-9+.-]*$/', $scheme)) {
            return false;
        }

        if (in_array($scheme, ['javascript', 'data', 'vbscript', 'file', 'blob'], true)) {
            return false;
        }

        if ($scheme === 'https') {
            return ! empty($parts['host']);
        }

        if ($scheme === 'http') {
            return isset($parts['host']) && self::isLoopbackHost($parts['host']);
        }

        // Native / IDE custom URI schemes (cursor://, vscode://, antigravity://, claude://, etc.)
        return ! empty($parts['host']) || ! empty($parts['path']);
    }

    private function matchesLoopbackUri(string $registered, string $candidate): bool
    {
        $a = parse_url($registered);
        $b = parse_url($candidate);

        if (! is_array($a) || ! is_array($b)) {
            return false;
        }

        if (strtolower((string) ($a['scheme'] ?? '')) !== 'http' || strtolower((string) ($b['scheme'] ?? '')) !== 'http') {
            return false;
        }

        $hostA = strtolower((string) ($a['host'] ?? ''));
        $hostB = strtolower((string) ($b['host'] ?? ''));

        if ($hostA === '' || $hostA !== $hostB || ! self::isLoopbackHost($hostA)) {
            return false;
        }

        return ($a['path'] ?? '') === ($b['path'] ?? '')
            && ($a['query'] ?? null) === ($b['query'] ?? null)
            && ! isset($b['fragment']);
    }

    private static function isLoopbackHost(string $host): bool
    {
        $normalized = strtolower(trim($host, '[]'));

        return in_array($normalized, ['localhost', '127.0.0.1', '::1'], true);
    }
}
