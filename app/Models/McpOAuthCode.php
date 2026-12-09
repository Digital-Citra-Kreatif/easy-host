<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Single-use, short-lived OAuth 2.1 authorization code with PKCE S256.
 *
 * @property int $id
 * @property string $code_hash
 * @property string $client_id
 * @property int $user_id
 * @property string $redirect_uri
 * @property string $code_challenge
 * @property string|null $scope
 * @property string|null $resource
 * @property bool $read_only
 * @property Carbon $expires_at
 * @property Carbon|null $used_at
 * @property-read User $user
 */
class McpOAuthCode extends Model
{
    protected $table = 'mcp_oauth_codes';

    protected $guarded = [];

    protected $hidden = ['code_hash'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'read_only' => 'boolean',
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Issue a new single-use authorization code valid for 5 minutes.
     *
     * @return array{0: self, 1: string}
     */
    public static function issue(
        McpOAuthClient $client,
        User $user,
        string $redirectUri,
        string $codeChallenge,
        ?string $scope = null,
        ?string $resource = null,
        bool $readOnly = false,
    ): array {
        $plain = Str::random(64);

        $record = static::query()->create([
            'code_hash' => hash('sha256', $plain),
            'client_id' => $client->client_id,
            'user_id' => $user->id,
            'redirect_uri' => $redirectUri,
            'code_challenge' => $codeChallenge,
            'scope' => $scope,
            'resource' => $resource,
            'read_only' => $readOnly,
            'expires_at' => now()->addMinutes(5),
        ]);

        return [$record, $plain];
    }

    public static function findByPlain(string $plain): ?self
    {
        if ($plain === '') {
            return null;
        }

        return static::query()->where('code_hash', hash('sha256', $plain))->first();
    }

    public function verifyPkce(string $verifier): bool
    {
        if (strlen($verifier) < 43 || strlen($verifier) > 128) {
            return false;
        }

        $computed = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        return hash_equals($this->code_challenge, $computed);
    }

    /** Atomically consume the code; returns false if already used or expired. */
    public function consume(): bool
    {
        if ($this->used_at !== null || $this->expires_at->isPast()) {
            return false;
        }

        $updated = static::query()
            ->whereKey($this->id)
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->update(['used_at' => now()]);

        return $updated === 1;
    }
}
