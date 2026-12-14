<?php

namespace App\Models;

use App\Enums\AnnouncementPriority;
use App\Enums\AnnouncementStatus;
use App\Enums\AnnouncementType;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A platform announcement (Phase 16, group C). Changed only through App\Services\Announcements\Announcements; who sees it is
 * decided by AnnouncementAudience. Title and body are plain text in English and (optionally) Hindi.
 */
class Announcement extends Model
{
    use HasUuids;

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    protected $guarded = ['id'];

    protected $hidden = ['id', 'published_by', 'archived_by', 'created_by', 'updated_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'type' => AnnouncementType::class,
            'priority' => AnnouncementPriority::class,
            'status' => AnnouncementStatus::class,
            'audience_roles' => 'array',
            'audience_plans' => 'array',
            'verified_only' => 'boolean',
            'requires_acknowledgement' => 'boolean',
            'dismissible' => 'boolean',
            'notify' => 'boolean',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'notification_queued_at' => 'datetime',
            'published_at' => 'datetime',
            'archived_at' => 'datetime',
        ];
    }

    /** @return HasMany<AnnouncementReceipt, $this> */
    public function receipts(): HasMany
    {
        return $this->hasMany(AnnouncementReceipt::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function publisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }
}
