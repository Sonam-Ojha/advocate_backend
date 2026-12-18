<?php

namespace App\Models;

use App\Enums\AdminLevel;
use App\Enums\AdminStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Admin access of one user (Phase 16, D1; SUPER_ADMIN_REQUIREMENTS §2.4). It never replaces the user's role and never
 * widens practice access. Changed only through App\Services\Admin\AdminUsers (owner protection lives there).
 */
class PlatformAdmin extends Model
{
    use HasUuids;

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    protected $guarded = ['id'];

    protected $hidden = ['id', 'user_id', 'admin_role_id', 'granted_by', 'status_changed_by', 'owner_slot'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'level' => AdminLevel::class,
            'status' => AdminStatus::class,
            'granted_at' => 'datetime',
            'status_changed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<AdminRole, $this> */
    public function role(): BelongsTo
    {
        return $this->belongsTo(AdminRole::class, 'admin_role_id');
    }

    /** @return BelongsTo<User, $this> */
    public function grantedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'granted_by');
    }

    public function isOwner(): bool
    {
        return $this->level === AdminLevel::Owner;
    }

    public function isActive(): bool
    {
        return $this->status === AdminStatus::Active;
    }
}
