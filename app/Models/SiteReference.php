<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One project that used a site as a design reference. Written by App\Services\ReferenceUsage. */
class SiteReference extends Model
{
    public $timestamps = false;

    protected $fillable = ['site_id', 'deployment_id', 'project_key', 'project_site_id', 'project_name', 'created_by', 'used_at'];

    protected function casts(): array
    {
        return ['used_at' => 'datetime'];
    }

    /** @return BelongsTo<Site, $this> The site that was used. */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /** @return BelongsTo<Site, $this> The project that used it, when it is hosted here. */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Site::class, 'project_site_id');
    }
}
