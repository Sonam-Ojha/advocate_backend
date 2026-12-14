<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A Super Admin console role (Phase 16, D2): a preset or custom list of AdminPermission keys. Changed only through AdminRoles. */
class AdminRole extends Model
{
    use HasUuids;

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    protected $guarded = ['id'];

    protected $hidden = ['id', 'created_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['permissions' => 'array', 'is_preset' => 'boolean'];
    }

    /** @return HasMany<PlatformAdmin, $this> */
    public function admins(): HasMany
    {
        return $this->hasMany(PlatformAdmin::class);
    }

    /** @return list<string> */
    public function permissionList(): array
    {
        return array_values(array_unique((array) $this->permissions));
    }
}
