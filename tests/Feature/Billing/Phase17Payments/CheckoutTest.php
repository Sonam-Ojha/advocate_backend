<?php

namespace Tests\Feature\Billing\Phase17Payments;

use App\Enums\PaymentStatus;
use App\Enums\PlatformRole;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Subscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\Support\AuthTestHelpers;
use Tests\Support\BillingTestHelpers;
use Tests\Support\HearingTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 17 D8–D10: checkout idempotency, server-fixed amounts, store platforms, cancel and retry. */
class CheckoutTest extends TestCase
{
    use AuthTestHelpers, BillingTestHelpers, HearingTestHelpers, Phase17PaymentsHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        $this->enforceSubscriptions();
        $this->useMockGateway();
        Http::preventStrayRequests();
        $this->freezeNow('2026-12-12 10:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_same_request_id_returns_the_same_payment_and_a_different_plan_is_refused(): void
    {
        $advocate = $this->practiceOwner();
        $plan = $this->billingPlan(['price_minor' => 50000]);
        $other = $this->billingPlan(['price_minor' => 70000]);

        $first = $this->startCheckout($advocate, $plan, ['request_id' => 'req-0001-abcdef'])->assertCreated()
            ->assertJsonPath('data.reused', false)->json('data.payment.uuid');
        $this->startCheckout($advocate, $plan, ['request_id' => 'req-0001-abcdef'])->assertOk()
            ->assertJsonPath('data.reused', true)->assertJsonPath('data.payment.uuid', $first)->assertJsonPath('data.checkout.mode', 'mock');
        $this->assertSame(1, Payment::query()->count());

        $this->startCheckout($advocate, $other, ['request_id' => 'req-0001-abcdef'])->assertStatus(409)
            ->assertJsonPath('code', 'request_id_reused');

        // The request id is per advocate: another advocate may use the same string.
        $this->startCheckout($this->practiceOwner(), $plan, ['request_id' => 'req-0001-abcdef'])->assertCreated();
        $this->assertSame(2, Payment::query()->count());
    }

    public function test_the_amount_is_fixed_by_the_server_and_client_amounts_or_success_flags_are_ignored(): void
    {
        $advocate = $this->practiceOwner();
        $plan = $this->billingPlan(['price_minor' => 50000]);

        $this->startCheckout($advocate, $plan, ['amount_minor' => 1, 'amount' => 1, 'status' => 'paid', 'discount_minor' => 50000])
            ->assertCreated()->assertJsonPath('data.payment.amount_minor', 50000)->assertJsonPath('data.payment.status', 'created');
        $payment = Payment::query()->sole();
        $this->assertSame(50000, $payment->amount_minor);

        // A webhook that reports a different amount than the server fixed is not applied.
        $body = (string) json_encode(['id' => 'evt_low', 'type' => 'payment.succeeded', 'order_id' => $payment->gateway_order_id,
            'payment_id' => 'pay_x', 'amount' => 1, 'currency' => 'INR', 'created_at' => now()->getTimestamp()]);
        $this->signedMockWebhook($body)->assertOk()->assertJsonPath('data.outcome', 'amount_mismatch');
        $this->assertSame(PaymentStatus::Created, $payment->refresh()->status);
        $this->assertNull(Subscription::query()->where('user_id', $advocate->id)->where('source', 'payment')->first());
    }

    public function test_the_mobile_apps_cannot_start_a_purchase(): void
    {
        $advocate = $this->practiceOwner();
        $plan = $this->billingPlan();

        $this->startCheckout($advocate, $plan, [], ['X-Client-Platform' => 'android'])->assertForbidden()
            ->assertJsonPath('code', 'store_billing_required');
        $this->startCheckout($advocate, $plan, [], ['User-Agent' => 'LegalApp/1.0 CFNetwork Darwin'])->assertForbidden()
            ->assertJsonPath('code', 'store_billing_required');
        $this->assertSame(0, Payment::query()->count());
    }

    public function test_clients_and_other_advocates_cannot_touch_a_payment(): void
    {
        $advocate = $this->practiceOwner();
        $plan = $this->billingPlan();
        $payment = $this->checkout($advocate, $plan);
        $intruder = $this->practiceOwner();

        $this->withHeaders($this->bearer($intruder))->getJson("/api/v1/billing/payments/{$payment->uuid}")->assertNotFound();
        $this->withHeaders($this->bearer($intruder))->postJson("/api/v1/billing/payments/{$payment->uuid}/cancel")->assertNotFound();
        $this->withHeaders($this->bearer($intruder))->postJson("/api/v1/billing/payments/{$payment->uuid}/verify")->assertNotFound();

        $client = $this->makeUser(PlatformRole::Client);
        $this->withHeaders($this->bearer($client))->postJson('/api/v1/billing/checkout', ['plan' => $plan->uuid])->assertForbidden();
        $this->withHeaders($this->bearer($client))->getJson('/api/v1/billing/refunds')->assertForbidden();
        $this->assertSame(PaymentStatus::Created, $payment->refresh()->status);
    }

    public function test_cancel_releases_the_attempt_and_a_new_request_id_retries(): void
    {
        $advocate = $this->practiceOwner();
        $plan = $this->billingPlan(['price_minor' => 50000]);

        $first = $this->startCheckout($advocate, $plan, ['request_id' => 'attempt-one-1'])->assertCreated()->json('data.payment.uuid');

        $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/billing/payments/{$first}/cancel")->assertOk()
            ->assertJsonPath('data.payment.status', 'cancelled')->assertJsonPath('data.payment.can_cancel', false);
        $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/billing/payments/{$first}/cancel")->assertStatus(422)
            ->assertJsonPath('code', 'payment_not_cancellable');

        // A late failure webhook leaves the cancelled payment cancelled.
        $cancelled = Payment::query()->where('uuid', $first)->sole();
        $this->mockWebhook($cancelled, false)->assertOk()->assertJsonPath('data.outcome', 'ignored');

        // The retry is a new payment with a new request id.
        $second = $this->startCheckout($advocate, $plan, ['request_id' => 'attempt-two-2'])->assertCreated()->json('data.payment.uuid');
        $this->assertNotSame($first, $second);
        $this->mockWebhook(Payment::query()->where('uuid', $second)->sole())->assertOk()->assertJsonPath('data.outcome', 'processed');
    }
}
