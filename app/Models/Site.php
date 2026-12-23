<?php

namespace App\Models;

use App\Observers\SiteObserver;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[ObservedBy(SiteObserver::class)]
class Site extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = ['workspace_id', 'name', 'subdomain', 'published', 'current_deployment_id', 'created_by', 'description', 'visual_style'];

    protected function casts(): array
    {
        return [
            'published' => 'boolean',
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
