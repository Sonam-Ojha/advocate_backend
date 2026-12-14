<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One website session (Phase 19, D3). Written only through App\Services\Auth\UserSessions. `key_hash` is the SHA-256 of a
 * random key kept in the session (never the session id or cookie); `network` is the masked IP address.
 */
class UserSession extends Model
{
    use HasUuids;

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    protected $guarded = ['id'];

    protected $hidden = ['id', 'user_id', 'key_hash'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'last_seen_at' => 'datetime',
            'admin_started_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isActive(): bool
    {
        return $this->ended_at === null;
    }
}
