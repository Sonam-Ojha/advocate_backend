<?php

namespace App\Models;

use App\Enums\MembershipRole;
use App\Enums\MembershipStatus;
use App\Enums\UserStatus;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['name', 'email', 'phone', 'password', 'preferred_locale'])]
#[Hidden(['id', 'password', 'remember_token'])]
class User extends Authenticatable implements HasLocalePreference
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasRoles, HasUuids, Notifiable, SoftDeletes;

    /**
     * HasUuids fills the public `uuid` column; the primary key stays an integer.
     *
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
            'email_verified_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
            'status' => UserStatus::class,
        ];
    }

    /**
     * @return BelongsToMany<Organization, $this>
     */
    public function organizations(): BelongsToMany
    {
        return $this->belongsToMany(Organization::class)
            ->withPivot(Organization::PIVOT)
            ->withTimestamps();
    }

    /**
     * Theme, text size, dashboard layout, quick actions and onboarding state (Phase 15); made on first change.
     *
     * @return HasOne<UserPreference, $this>
     */
    public function preference(): HasOne
    {
        return $this->hasOne(UserPreference::class);
    }

    /**
     * Super Admin console access (Phase 16). Read access decisions only through App\Services\Admin\AdminAccess.
     *
     * @return HasOne<PlatformAdmin, $this>
     */
    public function platformAdmin(): HasOne
    {
        return $this->hasOne(PlatformAdmin::class);
    }

    /**
     * @return HasOne<AdvocateProfile, $this>
     */
    public function advocateProfile(): HasOne
    {
        return $this->hasOne(AdvocateProfile::class);
    }

    /**
     * Professional profile for other advocates (Phase 13); made on first use.
     *
     * @return HasOne<AdvocateNetworkProfile, $this>
     */
    public function networkProfile(): HasOne
    {
        return $this->hasOne(AdvocateNetworkProfile::class);
    }

    /**
     * Client records (in any practice) linked to this client portal account.
     *
     * @return HasMany<Client, $this>
     */
    public function clientRecords(): HasMany
    {
        return $this->hasMany(Client::class);
    }

    /**
     * Advocate-wise counts for Super Admin analytics (advocates only).
     *
     * @return HasOne<AdvocateStatistic, $this>
     */
    public function advocateStatistic(): HasOne
    {
        return $this->hasOne(AdvocateStatistic::class, 'advocate_id');
    }

    /** Language for notifications (password reset mail, OTP messages). */
    /** Mobile push tokens (Phase 07). @return HasMany<PushToken, $this> */
    public function pushTokens(): HasMany
    {
        return $this->hasMany(PushToken::class);
    }

    /** Channel choices per category (Phase 07). @return HasMany<NotificationPreference, $this> */
    public function notificationPreferences(): HasMany
    {
        return $this->hasMany(NotificationPreference::class);
    }

    /**
     * Current trial or paid period (Phase 11).
     *
     * @return HasOne<Subscription, $this>
     */
    public function subscription(): HasOne
    {
        return $this->hasOne(Subscription::class);
    }

    /**
     * Complimentary access history (Phase 11).
     *
     * @return HasMany<ComplimentaryAccess, $this>
     */
    public function complimentaryAccesses(): HasMany
    {
        return $this->hasMany(ComplimentaryAccess::class);
    }

    public function preferredLocale(): ?string
    {
        return $this->preferred_locale;
    }

    public function hasPassword(): bool
    {
        return $this->password !== null && $this->password !== '';
    }

    public function isActive(): bool
    {
        return $this->status === UserStatus::Active;
    }

    /** Joins (or re-joins, after a removal) an organization with a fresh membership. */
    public function joinOrganization(Organization $organization, MembershipRole $role, ?User $invitedBy = null): void
    {
        $this->organizations()->syncWithoutDetaching([
            $organization->id => [
                'role' => $role->value,
                'permissions' => null,
                'status' => MembershipStatus::Active->value,
                'joined_at' => now(),
                'invited_by' => $invitedBy?->id,
                'removed_at' => null,
                'removed_by' => null,
            ],
        ]);
    }
}
