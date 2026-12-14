<?php

namespace App\Models;

use App\Enums\AdvocateAvailability;
use App\Enums\ContactVisibility;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An advocate's professional profile for other advocates (Phase 13).
 * The verification badge is not here: it comes from AdvocateProfile.
 */
#[Fillable(['headline', 'about', 'city', 'state', 'practicing_since', 'availability', 'availability_note', 'phone_visibility', 'email_visibility', 'contact_phone', 'contact_email', 'office_address', 'is_listed'])]
#[Hidden(['id', 'user_id', 'photo_disk', 'photo_path', 'city_key', 'state_key'])]
class AdvocateNetworkProfile extends Model
{
    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'is_listed' => 'boolean',
            'practicing_since' => 'integer',
            'availability' => AdvocateAvailability::class,
            'phone_visibility' => ContactVisibility::class,
            'email_visibility' => ContactVisibility::class,
            'photo_updated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<AdvocateProfileItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(AdvocateProfileItem::class, 'profile_id');
    }

    public function hasPhoto(): bool
    {
        return $this->photo_path !== null;
    }
}
