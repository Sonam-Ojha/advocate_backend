<?php

namespace App\Services\Referrals;

/** A reward that cannot be applied yet; it stays `pending` with this reason code and is retried until it expires. */
class RewardNotApplicable extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
