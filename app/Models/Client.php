<?php

namespace App\Models;

use App\Enums\ClientPortalStatus;
use App\Enums\ClientType;
use Database\Factories\ClientFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A person or organization an advocate represents (practice data, tenant
 * column organization_id). `user_id` links the client portal account once
 * an invitation is accepted. Access rules: App\Services\Practice\PracticeAccess.
 */
#[Fillable(['type', 'name', 'phone', 'alternate_phone', 'email', 'address', 'city', 'state', 'pincode', 'preferred_locale', 'internal_notes'])]
#[Hidden(['id', 'organization_id', 'advocate_id', 'user_id'])]
class Client extends Model
{
    /** @use HasFactory<ClientFactory> */
    use HasFactory, HasUuids;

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
            'type' => ClientType::class,
            'archived_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** @return BelongsTo<User, $this> */
    public function advocate(): BelongsTo
    {
        return $this->belongsTo(User::class, 'advocate_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsToMany<LegalCase, $this> */
    public function cases(): BelongsToMany
    {
        return $this->belongsToMany(LegalCase::class, 'case_client', 'client_id', 'case_id')->withTimestamps();
    }

    /** @return HasMany<ClientInvitation, $this> */
    public function invitations(): HasMany
    {
        return $this->hasMany(ClientInvitation::class);
    }

    /** @return HasOne<ClientInvitation, $this> */
    public function latestInvitation(): HasOne
    {
        return $this->hasOne(ClientInvitation::class)->latestOfMany();
    }

    /** @param  Builder<Client>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('clients.archived_at');
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    public function portalStatus(): ClientPortalStatus
    {
        if ($this->user_id !== null) {
            return ClientPortalStatus::Linked;
        }
        $invitation = $this->latestInvitation;
        if ($invitation === null || $invitation->revoked_at !== null || $invitation->accepted_at !== null) {
            return ClientPortalStatus::None;
        }

        return $invitation->expires_at->isPast() ? ClientPortalStatus::Expired : ClientPortalStatus::Invited;
    }
}
