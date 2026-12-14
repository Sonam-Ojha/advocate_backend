<?php

namespace App\Models;

use App\Enums\MembershipStatus;
use App\Enums\OrganizationStatus;
use App\Enums\OrganizationType;
use Database\Factories\OrganizationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Tenant boundary: an advocate's practice, law firm or chamber. Chambers
 * (Phase 08) have members with roles and permissions (organization_user).
 */
#[Fillable(['name', 'slug', 'type', 'description', 'city', 'court', 'owner_id', 'email', 'phone', 'country_code', 'timezone', 'default_locale', 'settings'])]
#[Hidden(['id', 'owner_id'])]
class Organization extends Model
{
    /** @use HasFactory<OrganizationFactory> */
    use HasFactory, HasUuids, SoftDeletes;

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
            'type' => OrganizationType::class,
            'status' => OrganizationStatus::class,
            'settings' => 'array',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class)
            ->withPivot(self::PIVOT)
            ->withTimestamps();
    }

    /** Columns of organization_user loaded with every membership. */
    public const PIVOT = ['role', 'permissions', 'status', 'joined_at', 'invited_by', 'removed_at', 'removed_by'];

    /**
     * @return BelongsToMany<User, $this>
     */
    public function activeMembers(): BelongsToMany
    {
        return $this->members()->wherePivot('status', MembershipStatus::Active->value);
    }

    /**
     * @return HasMany<ChamberInvitation, $this>
     */
    public function chamberInvitations(): HasMany
    {
        return $this->hasMany(ChamberInvitation::class);
    }

    /**
     * @return HasOne<ChamberStatistic, $this>
     */
    public function chamberStatistic(): HasOne
    {
        return $this->hasOne(ChamberStatistic::class);
    }

    public function isChamber(): bool
    {
        return $this->type === OrganizationType::Chamber;
    }
}
