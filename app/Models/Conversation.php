<?php

namespace App\Models;

use App\Enums\ConversationType;
use App\Enums\GroupPosting;
use App\Enums\GroupVisibility;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A direct, case or group conversation (Phase 14). Access always goes through ConversationAccess.
 */
#[Hidden(['id', 'case_id', 'organization_id', 'created_by', 'last_message_id', 'pair_key', 'photo_disk', 'photo_path', 'name_key'])]
class Conversation extends Model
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
            'type' => ConversationType::class,
            'visibility' => GroupVisibility::class,
            'posting' => GroupPosting::class,
            'join_approval' => 'boolean',
            'last_message_at' => 'datetime',
            'photo_updated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<LegalCase, $this> */
    public function legalCase(): BelongsTo
    {
        return $this->belongsTo(LegalCase::class, 'case_id');
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<Message, $this> */
    public function lastMessage(): BelongsTo
    {
        return $this->belongsTo(Message::class, 'last_message_id');
    }

    /** @return HasMany<ConversationMember, $this> */
    public function members(): HasMany
    {
        return $this->hasMany(ConversationMember::class);
    }

    /** @return HasMany<Message, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    /** @return HasMany<ConversationMember, $this> */
    public function activeMembers(): HasMany
    {
        return $this->hasMany(ConversationMember::class)->whereNull('left_at');
    }

    public function isGroup(): bool
    {
        return $this->type === ConversationType::Group;
    }

    public function isClosed(): bool
    {
        return $this->status === 'closed';
    }

    public static function directKey(int $a, int $b): string
    {
        return min($a, $b).':'.max($a, $b);
    }
}
