<?php

namespace App\Models;

use App\Enums\ReminderAudience;
use App\Enums\ReminderStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A planned reminder for one recipient (Phase 07). Written only by
 * App\Services\Reminders\HearingReminders; sent by the SendHearingReminder job.
 */
class HearingReminder extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected $hidden = ['id', 'organization_id', 'hearing_id', 'user_id', 'dedupe_key'];

    /**
     * @return array<int, string>
     */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'audience' => ReminderAudience::class,
            'status' => ReminderStatus::class,
            'days_before' => 'integer',
            'hearing_date' => 'date',
            'remind_at' => 'datetime',
            'claimed_at' => 'datetime',
            'sent_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Hearing, $this> */
    public function hearing(): BelongsTo
    {
        return $this->belongsTo(Hearing::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<NotificationDelivery, $this> */
    public function deliveries(): HasMany
    {
        return $this->hasMany(NotificationDelivery::class);
    }
}
