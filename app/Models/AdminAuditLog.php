<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One Super Admin console action (Phase 16, D4; SUPER_ADMIN_REQUIREMENTS §8). Append-only: the application can insert rows
 * but never update or delete them (enforced here and tested). Written only through App\Services\Admin\AdminAudit.
 */
class AdminAuditLog extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    protected $guarded = ['id'];

    protected $hidden = ['id', 'admin_user_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['changes' => 'array', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Admin audit log entries cannot be changed.'));
        static::deleting(fn () => throw new LogicException('Admin audit log entries cannot be deleted.'));
    }

    /** @return BelongsTo<User, $this> */
    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_user_id');
    }
}
