<?php

namespace App\Models;

use App\Enums\AuthChannel;
use App\Enums\AuthEventType;
use App\Enums\AuthMethod;
use App\Enums\OtpPurpose;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One authentication event (sign-in, failure, OTP step). Written by
 * App\Services\Auth\AuthEvents only; immutable. Never holds an OTP code,
 * password, token, phone number or email address (identifiers are hashed).
 * Pruned after `legalworkspace.auth.tracking.event_retention_days`.
 */
#[Fillable(['type', 'user_id', 'method', 'channel', 'portal', 'otp_purpose', 'otp_tracking_id', 'reason', 'identifier_hash', 'properties', 'ip_address', 'user_agent', 'occurred_at'])]
#[Hidden(['id', 'user_id', 'identifier_hash'])]
class AuthEvent extends Model
{
    use HasUuids;
    use MassPrunable;

    public const UPDATED_AT = null;

    /**
     * @return array<int, string>
     */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /**
     * @return Builder<AuthEvent>
     */
    public function prunable(): Builder
    {
        return static::where('occurred_at', '<', now()->subDays(max(1, (int) config('legalworkspace.auth.tracking.event_retention_days'))));
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => AuthEventType::class,
            'method' => AuthMethod::class,
            'channel' => AuthChannel::class,
            'otp_purpose' => OtpPurpose::class,
            'properties' => 'array',
            'occurred_at' => 'datetime',
        ];
    }
}
