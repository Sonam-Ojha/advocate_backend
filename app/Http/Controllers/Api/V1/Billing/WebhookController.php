<?php

namespace App\Http\Controllers\Api\V1\Billing;

use App\Http\Controllers\Controller;
use App\Services\Billing\Gateways\PaymentGatewayException;
use App\Services\Billing\Gateways\PaymentGateways;
use App\Services\Billing\PaymentWebhooks;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * POST /api/v1/billing/webhooks/{gateway} — payment gateway webhooks
 * (Phase 11). Public by nature, so the request is trusted only after the
 * gateway's signature over the raw body has been verified. Only the
 * configured gateway is accepted (anything else is 404). A verified event
 * always gets 200, also when it is a duplicate or matches no payment, so
 * the gateway stops retrying; a bad signature gets 400 and nothing is
 * read from the body. Neither the payload nor the signature is logged.
 */
class WebhookController extends Controller
{
    public function __invoke(Request $request, string $gateway, PaymentGateways $gateways, PaymentWebhooks $webhooks): JsonResponse
    {
        $driver = $gateways->configuredKey() === $gateway ? $gateways->active() : null;
        abort_if($driver === null, 404);

        try {
            $event = $driver->parseWebhook($request);
        } catch (PaymentGatewayException $e) {
            Log::warning('Payment webhook refused.', ['gateway' => $gateway, 'error' => $e->errorCode]);

            return ApiResponse::error(__('billing.errors.invalid_signature'), 'invalid_signature', 400);
        }

        $outcome = $event === null ? 'ignored' : $webhooks->process($driver->key(), $event, (string) $request->getContent());

        return ApiResponse::success(['outcome' => $outcome]);
    }
}
