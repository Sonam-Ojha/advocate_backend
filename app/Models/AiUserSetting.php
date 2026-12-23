<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Per-user AI settings (Phase 09): limit overrides set by a Super Admin
 * (null = platform default) and the user's acknowledgement that messages may
 * be sent to an external AI provider.
 */
#[Fillable([
    'user_id', 'daily_request_limit', 'monthly_request_limit', 'daily_token_limit', 'monthly_token_limit',
    'external_consent_at',
])]
class AiUserSetting extends Model
{
    /** Request attribute where AiUsage::userSettings() keeps each user's row for the rest of the request. */
    public const MEMO = 'legalworkspace.ai_user_settings';

    /** Any save or delete makes the next read fresh. */
    protected static function booted(): void
    {
        $forget = function () {
            if (app()->bound('request')) {
                app('request')->attributes->remove(self::MEMO);
            }
        };
        static::saved($forget);
        static::deleted($forget);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'daily_request_limit' => 'integer',
            'monthly_request_limit' => 'integer',
            'daily_token_limit' => 'integer',
            'monthly_token_limit' => 'integer',
            'external_consent_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
