<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A one-time code proving that a user owns their email address (Phase 09).
 * Only an HMAC of the code is stored.
 */
#[Fillable(['user_id', 'email', 'code_hash', 'attempts', 'expires_at', 'consumed_at', 'created_at'])]
class EmailVerificationCode extends Model
{
    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'expires_at' => 'datetime',
            'consumed_at' => 'datetime',
        ];
    }
}
