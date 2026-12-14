<?php

namespace App\Models;

use App\Enums\FeedbackCategory;
use App\Enums\FeedbackStatus;
use App\Enums\FeedbackType;
use App\Enums\SupportPriority;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Feedback or a feature request from an advocate or client (Phase 16, group C). Changed only through
 * App\Services\Feedback\FeedbackItems. `internal_note` is for admins only; `admin_response` is shown to the user.
 */
class FeedbackItem extends Model
{
    use HasUuids;

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    protected $guarded = ['id'];

    protected $hidden = ['id', 'user_id', 'duplicate_of_id', 'responded_by', 'internal_note'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'type' => FeedbackType::class,
            'category' => FeedbackCategory::class,
            'status' => FeedbackStatus::class,
            'priority' => SupportPriority::class,
            'responded_at' => 'datetime',
            'status_changed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<FeedbackItem, $this> */
    public function duplicateOf(): BelongsTo
    {
        return $this->belongsTo(FeedbackItem::class, 'duplicate_of_id');
    }

    /** @return HasMany<FeedbackItem, $this> */
    public function duplicates(): HasMany
    {
        return $this->hasMany(FeedbackItem::class, 'duplicate_of_id');
    }

    /** @return HasMany<FeedbackEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(FeedbackEvent::class);
    }
}
