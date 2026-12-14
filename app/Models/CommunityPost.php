<?php

namespace App\Models;

use App\Enums\PostKind;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A community post (Phase 14): discussion, question or shared knowledge. Plain text only.
 */
class CommunityPost extends Model
{
    use HasUuids;

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'kind' => PostKind::class,
            'removed_at' => 'datetime',
            'last_activity_at' => 'datetime',
            'edited_at' => 'datetime',
            'deleted_at' => 'datetime',
            'like_count' => 'integer',
            'comment_count' => 'integer',
            'bookmark_count' => 'integer',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    /** @return BelongsTo<CommunityCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(CommunityCategory::class, 'category_id');
    }

    /** @return HasMany<CommunityPostAttachment, $this> */
    public function attachments(): HasMany
    {
        return $this->hasMany(CommunityPostAttachment::class, 'post_id');
    }

    /** @return HasMany<CommunityComment, $this> */
    public function comments(): HasMany
    {
        return $this->hasMany(CommunityComment::class, 'post_id');
    }

    public function isVisible(): bool
    {
        return $this->status === 'published' && $this->deleted_at === null;
    }
}
