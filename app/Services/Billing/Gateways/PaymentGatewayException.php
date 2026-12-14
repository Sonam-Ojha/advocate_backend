<?php

namespace App\Services\Billing\Gateways;

use RuntimeException;

/** The only exception a gateway driver throws; `errorCode` is a stable, secret-free code. */
class PaymentGatewayException extends RuntimeException
{
    public function __construct(public readonly string $errorCode)
    {
        parent::__construct("Payment gateway error: {$errorCode}");
    }
}
