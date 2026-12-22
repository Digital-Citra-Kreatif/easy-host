<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class Deployment extends Model
{
    protected $fillable = ['site_id', 'file_count', 'size_bytes', 'source', 'note', 'created_by', 'description', 'visual_style', 'changelog', 'changes'];

    protected function casts(): array
    {
        return [
            'changes' => 'array',
            'file_count' => 'integer',
            'size_bytes' => 'integer',
        ];
    }

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** "1 file", "12 files". */
    public function humanFileCount(): string
    {
        return $this->file_count.' '.Str::plural('file', $this->file_count);
    }

    public function humanSize(): string
    {
        $bytes = $this->size_bytes;
        foreach (['B', 'KB', 'MB', 'GB'] as $unit) {
            if ($bytes < 1024 || $unit === 'GB') {
                return round($bytes, 1).' '.$unit;
            }
            $bytes /= 1024;
        }

        return $bytes.' B';
    }
}
