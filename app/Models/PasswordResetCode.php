<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A one-time code for resetting a password in the mobile app (#198). Only an HMAC of the code is stored.
 */
#[Fillable(['user_id', 'code_hash', 'attempts', 'expires_at', 'consumed_at', 'created_at'])]
class PasswordResetCode extends Model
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
