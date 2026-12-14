<?php

namespace App\Models;

use App\Enums\CampaignStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A notification campaign (Phase 18, D9). Written only through App\Services\Platform\Campaigns\Campaigns; sent by the
 * SendNotificationCampaign job.
 *
 * @property CampaignStatus $status
 */
class NotificationCampaign extends Model
{
    use HasUuids;

    protected $guarded = ['id', 'uuid'];

    protected $hidden = ['id', 'template_id', 'created_by', 'sent_by'];

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => CampaignStatus::class,
            'filters' => 'array',
            'channels' => 'array',
            'stats' => 'array',
            'emergency' => 'boolean',
            'recipients_count' => 'integer',
            'scheduled_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function localizedTitle(?string $locale = null): string
    {
        return ($locale ?? app()->getLocale()) === 'hi' && $this->title_hi ? $this->title_hi : $this->title_en;
    }

    public function localizedBody(?string $locale = null): string
    {
        return ($locale ?? app()->getLocale()) === 'hi' && $this->body_hi ? $this->body_hi : $this->body_en;
    }

    /** @return BelongsToMany<User, $this> chosen people (audience `selected`) */
    public function recipients(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'notification_campaign_recipients')->withTimestamps();
    }

    /** @return BelongsTo<NotificationTemplate, $this> */
    public function template(): BelongsTo
    {
        return $this->belongsTo(NotificationTemplate::class, 'template_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }
}
