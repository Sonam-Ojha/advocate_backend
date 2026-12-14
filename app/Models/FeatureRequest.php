<?php

namespace App\Models;

use App\Enums\FeatureRequestStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A feature board item (Phase 18, D7). Written only through App\Services\Platform\FeatureBoard.
 *
 * @property FeatureRequestStatus $status
 */
class FeatureRequest extends Model
{
    use HasUuids;

    protected $guarded = ['id', 'uuid'];

    protected $hidden = ['id', 'source_feedback_id', 'merged_into_id', 'created_by', 'updated_by'];

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => FeatureRequestStatus::class,
            'coming_soon' => 'boolean',
            'votes_count' => 'integer',
            'released_at' => 'datetime',
        ];
    }

    public function localizedTitle(?string $locale = null): string
    {
        return ($locale ?? app()->getLocale()) === 'hi' && $this->title_hi ? $this->title_hi : $this->title_en;
    }

    public function localizedDescription(?string $locale = null): ?string
    {
        return ($locale ?? app()->getLocale()) === 'hi' && $this->description_hi ? $this->description_hi : $this->description_en;
    }

    /** @return HasMany<FeatureVote, $this> */
    public function votes(): HasMany
    {
        return $this->hasMany(FeatureVote::class);
    }

    /** @return BelongsTo<FeedbackItem, $this> */
    public function sourceFeedback(): BelongsTo
    {
        return $this->belongsTo(FeedbackItem::class, 'source_feedback_id');
    }

    /** @return BelongsTo<FeatureRequest, $this> */
    public function mergedInto(): BelongsTo
    {
        return $this->belongsTo(self::class, 'merged_into_id');
    }
}
