<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What one user did with one announcement: seen, acknowledged, dismissed (Phase 16, group C). */
class AnnouncementReceipt extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['id', 'announcement_id', 'user_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['seen_at' => 'datetime', 'acknowledged_at' => 'datetime', 'dismissed_at' => 'datetime'];
    }

    /** @return BelongsTo<Announcement, $this> */
    public function announcement(): BelongsTo
    {
        return $this->belongsTo(Announcement::class);
    }
}
