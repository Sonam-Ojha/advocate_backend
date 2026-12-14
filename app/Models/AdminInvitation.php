<?php

namespace App\Models;

use App\Enums\AdminInvitationStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An invitation of an existing advocate to the Super Admin console (Phase 16; SUPER_ADMIN_REQUIREMENTS §3). It is answered by the
 * invited advocate in their own signed-in session — there is no token that grants access on its own.
 */
class AdminInvitation extends Model
{
    use HasUuids;

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    protected $guarded = ['id'];

    protected $hidden = ['id', 'user_id', 'admin_role_id', 'invited_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => AdminInvitationStatus::class,
            'expires_at' => 'datetime',
            'answered_at' => 'datetime',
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
    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    public function isOpen(): bool
    {
        return $this->status === AdminInvitationStatus::Pending && $this->expires_at->isFuture();
    }
}
