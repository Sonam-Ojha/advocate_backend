<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A free trial that was given (Phase 17 D6): one per account and one per verified phone number. `phone_hash` is the
 * SHA-256 of the normalised number (App\Services\Billing\Trials::phoneHash()); the number itself is never stored.
 */
class TrialClaim extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $hidden = ['id', 'user_id', 'phone_hash', 'subscription_plan_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['claimed_at' => 'datetime'];
    }
}
