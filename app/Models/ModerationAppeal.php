<?php

namespace App\Models;

use App\Enums\AppealStatus;
use App\Enums\AppealSubject;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An appeal against a moderation decision (Phase 16): the appellant's own restriction, or the action that
 * removed their post or comment. Decided by a moderator; an overturn lifts or restores through Moderation.
 */
class ModerationAppeal extends Model
{
    use HasUuids;

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    protected $guarded = ['id'];

    protected $hidden = ['id', 'appellant_id', 'restriction_id', 'moderation_action_id', 'decided_by', 'open_key'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'subject_type' => AppealSubject::class,
            'status' => AppealStatus::class,
            'decided_at' => 'datetime',
            'withdrawn_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function appellant(): BelongsTo
    {
        return $this->belongsTo(User::class, 'appellant_id');
    }

    /** @return BelongsTo<UserRestriction, $this> */
    public function restriction(): BelongsTo
    {
        return $this->belongsTo(UserRestriction::class);
    }

    /** @return BelongsTo<ModerationAction, $this> */
    public function action(): BelongsTo
    {
        return $this->belongsTo(ModerationAction::class, 'moderation_action_id');
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function isPending(): bool
    {
        return $this->status === AppealStatus::Pending;
    }
}
