<?php

namespace App\Models;

use App\Enums\DeliveryStatus;
use App\Enums\NotificationCategory;
use App\Enums\NotificationChannel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Delivery history (Phase 07): one row per message handed to a channel.
 * Never holds the message text, phone number, email address or push token.
 * Written only by App\Services\Notifications\Notifier.
 */
class NotificationDelivery extends Model
{
    use HasUuids, MassPrunable;

    protected $guarded = ['id'];

    protected $hidden = ['id', 'user_id', 'organization_id', 'hearing_reminder_id', 'dedupe_key'];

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
            'category' => NotificationCategory::class,
            'channel' => NotificationChannel::class,
            'status' => DeliveryStatus::class,
            'params' => 'array',
            'sent_at' => 'datetime',
            'delivered_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<HearingReminder, $this> */
    public function reminder(): BelongsTo
    {
        return $this->belongsTo(HearingReminder::class, 'hearing_reminder_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return Builder<NotificationDelivery> */
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subDays((int) config('legalworkspace.notifications.delivery_retention_days', 365)));
    }
}
