<?php

namespace App\Models;

use App\Enums\SupportPriority;
use App\Enums\SupportTicketCategory;
use App\Enums\SupportTicketStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A support ticket (Phase 16, group C). Changed only through App\Services\SupportTickets\SupportTickets. The readable number
 * (`T-000123`) is set from the id right after the row is created.
 */
class SupportTicket extends Model
{
    use HasUuids;

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    protected $guarded = ['id'];

    protected $hidden = ['id', 'user_id', 'assigned_to'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'category' => SupportTicketCategory::class,
            'status' => SupportTicketStatus::class,
            'priority' => SupportPriority::class,
            'assigned_at' => 'datetime',
            'first_response_at' => 'datetime',
            'resolved_at' => 'datetime',
            'closed_at' => 'datetime',
            'last_activity_at' => 'datetime',
            'rated_at' => 'datetime',
            'rating' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::created(function (SupportTicket $ticket) {
            $ticket->forceFill(['number' => self::numberFor($ticket->id)])->saveQuietly();
        });
    }

    public static function numberFor(int $id): string
    {
        return 'T-'.str_pad((string) $id, 6, '0', STR_PAD_LEFT);
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /** @return HasMany<SupportTicketMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(SupportTicketMessage::class);
    }

    /** @return HasMany<SupportTicketAttachment, $this> */
    public function attachments(): HasMany
    {
        return $this->hasMany(SupportTicketAttachment::class);
    }

    /** @return HasMany<SupportTicketEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(SupportTicketEvent::class);
    }
}
