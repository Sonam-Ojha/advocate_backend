<?php

namespace App\Models;

use App\Enums\ChamberInvitationStatus;
use App\Enums\MembershipRole;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Invitation for an advocate to join a chamber (Phase 08). Addressed to a
 * verified mobile number or an email; kept after the answer as history.
 */
#[Fillable(['organization_id', 'invited_by', 'contact_type', 'contact', 'role', 'message', 'expires_at'])]
#[Hidden(['id', 'organization_id', 'invited_by', 'responded_by', 'cancelled_by'])]
class ChamberInvitation extends Model
{
    use HasUuids;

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
            'role' => MembershipRole::class,
            'status' => ChamberInvitationStatus::class,
            'expires_at' => 'datetime',
            'responded_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** @return BelongsTo<User, $this> */
    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    public function isPending(): bool
    {
        return $this->status === ChamberInvitationStatus::Pending;
    }

    public function hasExpired(): bool
    {
        return $this->status === ChamberInvitationStatus::Expired
            || ($this->isPending() && $this->expires_at->isPast());
    }

    /** The status a reader should see (pending past its expiry reads as expired). */
    public function effectiveStatus(): ChamberInvitationStatus
    {
        return $this->isPending() && $this->expires_at->isPast() ? ChamberInvitationStatus::Expired : $this->status;
    }

    /** "+91•••••43210" / "ra•••@example.com" for people outside the chamber. */
    public function maskedContact(): string
    {
        if ($this->contact_type === 'phone') {
            return substr($this->contact, 0, 3).str_repeat('•', max(0, strlen($this->contact) - 8)).substr($this->contact, -5);
        }
        [$name, $domain] = array_pad(explode('@', $this->contact, 2), 2, '');

        return mb_substr($name, 0, 2).'•••@'.$domain;
    }
}
