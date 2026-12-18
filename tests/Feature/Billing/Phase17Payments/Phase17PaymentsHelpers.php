<?php

namespace Tests\Feature\Billing\Phase17Payments;

use App\Models\Payment;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\Billing\Gateways\MockGateway;
use Illuminate\Testing\TestResponse;

/** Phase 17 group B fixtures (use with AuthTestHelpers, PracticeTestHelpers, BillingTestHelpers, AdminTestHelpers). */
trait Phase17PaymentsHelpers
{
    /** @param  array<string, mixed>  $body */
    protected function startCheckout(User $advocate, SubscriptionPlan $plan, array $body = [], array $headers = []): TestResponse
    {
        return $this->withHeaders([...$this->bearer($advocate), ...$headers])
            ->postJson('/api/v1/billing/checkout', ['plan' => $plan->uuid, ...$body]);
    }

    /** A checkout paid through a verified sandbox webhook. */
    protected function paidPayment(User $advocate, SubscriptionPlan $plan): Payment
    {
        $payment = $this->checkout($advocate, $plan);
        $this->mockWebhook($payment)->assertOk()->assertJsonPath('data.outcome', 'processed');

        return $payment->refresh();
    }

    /** Posts a signed sandbox body to the mock webhook endpoint. */
    protected function signedMockWebhook(string $body): TestResponse
    {
        return $this->call('POST', '/api/v1/billing/webhooks/mock', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_MOCK_SIGNATURE' => app(MockGateway::class)->sign($body),
        ], $body);
    }
}
