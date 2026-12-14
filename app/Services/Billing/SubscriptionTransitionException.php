<?php

namespace App\Services\Billing;

use App\Support\Api\ApiResponse;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * A subscription status change that the lifecycle table does not allow (Phase 17 D7). In a request it answers 422
 * `transition_not_allowed` with `meta.from` / `meta.to`; jobs catch it by type.
 */
class SubscriptionTransitionException extends HttpResponseException
{
    public function __construct(public readonly ?string $from, public readonly string $to, string $code = 'transition_not_allowed')
    {
        parent::__construct(ApiResponse::error(
            __('subscriptions_admin.errors.'.$code), $code, 422, null, [], ['from' => $from, 'to' => $to],
        ));
    }
}
