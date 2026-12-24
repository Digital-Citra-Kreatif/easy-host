<?php

namespace App\Models;

use App\Observers\SiteObserver;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;

#[ObservedBy(SiteObserver::class)]
class Site extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = ['workspace_id', 'name', 'subdomain', 'published', 'current_deployment_id', 'created_by', 'description', 'visual_style', 'recommended'];

    protected function casts(): array
    {
        return [
            'published' => 'boolean',
            'recommended' => 'boolean',
            'usage_count' => 'integer',
        ];
    }

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** @return HasMany<Deployment, $this> */
    public function deployments(): HasMany
    {
        return $this->hasMany(Deployment::class)->latest('id');
    }

    /** @return BelongsTo<Deployment, $this> */
    public function currentDeployment(): BelongsTo
    {
        return $this->belongsTo(Deployment::class, 'current_deployment_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<SiteReference, $this> The projects that used this site as a reference. */
    public function usages(): HasMany
    {
        return $this->hasMany(SiteReference::class);
    }

    /** @return HasMany<SiteReference, $this> The references this site used. */
    public function references(): HasMany
    {
        return $this->hasMany(SiteReference::class, 'project_site_id');
    }

    /**
     * The panel's editor refuses a save when any stored value changed since the form was opened. Being
     * used as a reference is not such an edit, so the whole set leaves the counter out.
     */
    public function getRawOriginal($key = null, $default = null)
    {
        $original = parent::getRawOriginal($key, $default);

        return $key === null ? Arr::except($original, 'usage_count') : $original;
    }

    /**
     * Loads what usageInfo() shows besides the counter.
     *
     * @param  Builder<Site>  $query
     */
    #[Scope]
    protected function withUsage(Builder $query): void
    {
        $query->withCount(['usages as usage_30d' => fn (Builder $q) => $q->where('used_at', '>=', now()->subDays(30))])
            ->withMax('usages as last_used_at', 'used_at');
    }

    /** @return array{recommended: bool, usage_count: int, usage_30d: int, last_used_at: ?string} For a site read withUsage(). */
    public function usageInfo(): array
    {
        $last = $this->getAttribute('last_used_at');

        return [
            'recommended' => (bool) $this->recommended,
            'usage_count' => (int) $this->usage_count,
            'usage_30d' => (int) $this->getAttribute('usage_30d'),
            'last_used_at' => $last === null ? null : Carbon::parse($last)->toIso8601ZuluString(),
        ];
    }

    public function projectInfo(): array
    {
        return [
            ...$this->only('id', 'name', 'subdomain', 'description', 'visual_style', 'current_deployment_id'),
            'workspace' => $this->workspace?->slug,
            'status' => $this->status(),
            'url' => $this->url(),
        ];
    }

    public function url(): string
    {
        $port = parse_url(config('app.url'), PHP_URL_PORT);
        $domain = config('easyhost.preview_domain');

        return config('easyhost.preview_scheme').'://'.$this->subdomain.'.'.$domain
            .($port && in_array($domain, ['localhost', 'test'], true) ? ':'.$port : '');
    }

    /** Live = published, not deleted, and has a deployment to show. */
    public function isLive(): bool
    {
        return $this->published && ! $this->trashed() && $this->current_deployment_id !== null;
    }

    public function status(): string
    {
        return match (true) {
            $this->trashed() => 'deleted',
            $this->current_deployment_id === null => 'empty',
            $this->published => 'live',
            default => 'offline',
        };
    }
}
