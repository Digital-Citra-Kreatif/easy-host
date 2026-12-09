<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    use HasRoles;
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /** @return BelongsToMany<Workspace, $this> */
    public function workspaces(): BelongsToMany
    {
        return $this->belongsToMany(Workspace::class, 'workspace_user')->withPivot('role')->withTimestamps();
    }

    public function isSuperAdmin(): bool
    {
        return $this->hasRole(config('sunrice-admin.super_admin_role', 'super-admin'));
    }

    /**
     * The workspaces this user can reach, or null for "all of them"
     * (super admins).
     *
     * @return list<int>|null
     */
    public function workspaceIds(): ?array
    {
        if ($this->isSuperAdmin()) {
            return null;
        }

        return $this->workspaces()->pluck('workspaces.id')->map(fn ($id) => (int) $id)->all();
    }

    public function belongsToWorkspace(Workspace|int $workspace): bool
    {
        $ids = $this->workspaceIds();
        $id = $workspace instanceof Workspace ? $workspace->id : $workspace;

        return $ids === null || in_array((int) $id, $ids, true);
    }

    public function ownsWorkspace(Workspace $workspace): bool
    {
        return $this->isSuperAdmin()
            || $this->workspaces()->where('workspaces.id', $workspace->id)->wherePivot('role', 'owner')->exists();
    }
}
