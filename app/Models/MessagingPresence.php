<?php

namespace App\Models;

use App\Enums\PresenceVisibility;
use Illuminate\Database\Eloquent\Model;

/**
 * A person's last activity and presence privacy (Phase 14).
 */
class MessagingPresence extends Model
{
    protected $table = 'messaging_presence';

    protected $primaryKey = 'user_id';

    public $incrementing = false;

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'last_seen_at' => 'datetime',
            'last_seen_visibility' => PresenceVisibility::class,
            'read_receipts' => 'boolean',
        ];
    }
}
