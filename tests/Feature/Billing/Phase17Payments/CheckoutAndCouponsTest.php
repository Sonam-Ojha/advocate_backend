<?php

namespace Tests\Feature\Billing\Phase17Payments;

use App\Enums\CouponRedemptionStatus;
use App\Enums\CouponType;
use App\Enums\PaymentStatus;
use App\Enums\PlatformRole;
use App\Models\CouponRedemption;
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

/** Phase 17 D8–D10: checkout idempotency, server-fixed amounts, store platforms, coupons, cancel and retry. */
class CheckoutAndCouponsTest extends TestCase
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
        $this->withHeaders($this->bearer($client))->postJson('/api/v1/billing/quote', ['plan' => $plan->uuid])->assertForbidden();
        $this->withHeaders($this->bearer($client))->getJson('/api/v1/billing/refunds')->assertForbidden();
        $this->assertSame(PaymentStatus::Created, $payment->refresh()->status);
    }

    public function test_cancel_releases_the_attempt_and_a_new_request_id_retries(): void
    {
        $advocate = $this->practiceOwner();
        $plan = $this->billingPlan(['price_minor' => 50000]);
        $coupon = $this->coupon(['value' => 20]);

        $first = $this->startCheckout($advocate, $plan, ['request_id' => 'attempt-one-1', 'coupon' => strtolower($coupon->code)])
            ->assertCreated()->assertJsonPath('data.payment.coupon.code', $coupon->code)->json('data.payment.uuid');
        $this->assertSame(CouponRedemptionStatus::Reserved, CouponRedemption::query()->sole()->status);

        $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/billing/payments/{$first}/cancel")->assertOk()
            ->assertJsonPath('data.payment.status', 'cancelled')->assertJsonPath('data.payment.can_cancel', false);
        $this->assertSame(CouponRedemptionStatus::Released, CouponRedemption::query()->sole()->status);
        $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/billing/payments/{$first}/cancel")->assertStatus(422)
            ->assertJsonPath('code', 'payment_not_cancellable');

        // A late failure webhook leaves the cancelled payment cancelled.
        $cancelled = Payment::query()->where('uuid', $first)->sole();
        $this->mockWebhook($cancelled, false)->assertOk()->assertJsonPath('data.outcome', 'ignored');

        // The retry is a new payment with a new request id; the released coupon can be used again.
        $second = $this->startCheckout($advocate, $plan, ['request_id' => 'attempt-two-2', 'coupon' => $coupon->code])
            ->assertCreated()->json('data.payment.uuid');
        $this->assertNotSame($first, $second);
        $this->mockWebhook(Payment::query()->where('uuid', $second)->sole())->assertOk()->assertJsonPath('data.outcome', 'processed');
        $this->assertSame(1, CouponRedemption::query()->where('status', CouponRedemptionStatus::Confirmed->value)->count());
    }

    public function test_quote_and_checkout_apply_a_percent_coupon_with_a_cap(): void
    {
        config(['legalworkspace.subscriptions.invoice.tax_percent' => 18]);
        $advocate = $this->practiceOwner();
        $plan = $this->billingPlan(['price_minor' => 100000]);
        $coupon = $this->coupon(['value' => 50, 'max_discount_minor' => 20000]);

        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/billing/quote', ['plan' => $plan->uuid, 'coupon' => $coupon->code])
            ->assertOk()->assertJsonPath('data.coupon.discount_minor', 20000)
            ->assertJsonPath('data.quote.payable_minor', 94400); // (100000 − 20000) × 1.18
        $this->assertSame(0, CouponRedemption::query()->count(), 'a quote reserves nothing');

        $this->startCheckout($advocate, $plan, ['coupon' => $coupon->code])->assertCreated()
            ->assertJsonPath('data.payment.amount_minor', 94400)->assertJsonPath('data.payment.coupon.discount_minor', 20000);
        $payment = Payment::query()->sole();
        $this->mockWebhook($payment)->assertOk();
        $invoice = Invoice::query()->sole();
        $this->assertSame($coupon->code, $invoice->coupon_code);
        $this->assertSame(94400, $invoice->amount_minor);
    }

    public function test_another_persons_coupon_looks_like_no_coupon_whatever_its_dates(): void
    {
        $advocate = $this->practiceOwner();
        $plan = $this->billingPlan(['price_minor' => 50000]);
        $quote = fn (string $code) => $this->withHeaders($this->bearer($advocate))
            ->postJson('/api/v1/billing/quote', ['plan' => $plan->uuid, 'coupon' => $code]);

        $quote($this->coupon(['user_id' => $this->practiceOwner()->id, 'ends_at' => now()->subMinute()])->code)->assertJsonPath('code', 'coupon_invalid');
        $quote($this->coupon(['user_id' => $this->practiceOwner()->id, 'starts_at' => now()->addDay()])->code)->assertJsonPath('code', 'coupon_invalid');
        // The owner still gets the real reason.
        $quote($this->coupon(['user_id' => $advocate->id, 'ends_at' => now()->subMinute()])->code)->assertJsonPath('code', 'coupon_expired');
    }

    public function test_coupon_rules_are_checked_on_the_server(): void
    {
        $advocate = $this->practiceOwner();
        $plan = $this->billingPlan(['price_minor' => 50000]);
        $otherPlan = $this->billingPlan(['price_minor' => 50000]);
        $quote = fn (string $code) => $this->withHeaders($this->bearer($advocate))
            ->postJson('/api/v1/billing/quote', ['plan' => $plan->uuid, 'coupon' => $code]);

        $quote('NOPE-NOPE')->assertStatus(422)->assertJsonPath('code', 'coupon_invalid');
        $quote($this->coupon(['is_active' => false])->code)->assertJsonPath('code', 'coupon_invalid');
        $quote($this->coupon(['user_id' => $this->practiceOwner()->id])->code)->assertJsonPath('code', 'coupon_invalid');
        $quote($this->coupon(['starts_at' => now()->addDay()])->code)->assertJsonPath('code', 'coupon_not_started');
        $quote($this->coupon(['ends_at' => now()->subMinute()])->code)->assertJsonPath('code', 'coupon_expired');
        $quote($this->coupon(['plan_ids' => [$otherPlan->id]])->code)->assertJsonPath('code', 'coupon_not_for_plan');
        $quote($this->coupon(['min_amount_minor' => 60000])->code)->assertJsonPath('code', 'coupon_min_amount');
        $quote($this->coupon(['purchase_type' => 'renewal'])->code)->assertJsonPath('code', 'coupon_renewal_only');
        $quote($this->coupon(['plan_ids' => [$plan->id], 'user_id' => $advocate->id])->code)->assertOk();
        // Nine requests: under the production limit of 10 per minute per advocate (billing-checkout), kept as it is.
    }

    public function test_a_first_purchase_coupon_is_refused_after_a_paid_purchase(): void
    {
        $advocate = $this->practiceOwner();
        $plan = $this->billingPlan(['price_minor' => 50000]);
        $first = $this->coupon(['purchase_type' => 'first_purchase']);
        $quote = fn () => $this->withHeaders($this->bearer($advocate))
            ->postJson('/api/v1/billing/quote', ['plan' => $plan->uuid, 'coupon' => $first->code]);

        $quote()->assertOk();
        $this->paidPayment($advocate, $plan);
        $quote()->assertStatus(422)->assertJsonPath('code', 'coupon_first_purchase_only');
    }

    public function test_a_coupon_with_one_use_left_cannot_be_reserved_twice(): void
    {
        $plan = $this->billingPlan(['price_minor' => 50000]);
        $coupon = $this->coupon(['max_redemptions' => 1]);
        $a = $this->practiceOwner();
        $b = $this->practiceOwner();

        // Two reservations against a limit of one: the coupon row is locked while reserving and reserved uses count.
        $this->startCheckout($a, $plan, ['coupon' => $coupon->code])->assertCreated();
        $this->startCheckout($b, $plan, ['coupon' => $coupon->code])->assertStatus(422)->assertJsonPath('code', 'coupon_limit_reached');
        $this->assertSame(1, CouponRedemption::query()->count());

        // The same advocate cannot use it twice either (per-user limit).
        $this->startCheckout($a, $plan, ['coupon' => $coupon->code])->assertStatus(422);

        // A failed payment releases the use for someone else.
        $this->mockWebhook(Payment::query()->where('user_id', $a->id)->sole(), false)->assertOk()->assertJsonPath('data.outcome', 'processed');
        $this->assertSame(CouponRedemptionStatus::Released, CouponRedemption::query()->sole()->status);
        $this->startCheckout($b, $plan, ['coupon' => $coupon->code])->assertCreated();
    }

    public function test_a_full_discount_coupon_activates_through_the_normal_path_without_a_gateway(): void
    {
        config(['legalworkspace.subscriptions.gateway' => 'none']);
        $advocate = $this->practiceOwner();
        $plan = $this->billingPlan(['price_minor' => 50000]);
        $coupon = $this->coupon(['type' => CouponType::Percent, 'value' => 100]);

        // Without a coupon there is no gateway to pay through.
        $this->startCheckout($advocate, $plan)->assertStatus(503)->assertJsonPath('code', 'payments_unavailable');

        $this->startCheckout($advocate, $plan, ['coupon' => $coupon->code])->assertCreated()
            ->assertJsonPath('data.payment.status', 'paid')->assertJsonPath('data.payment.amount_minor', 0)
            ->assertJsonPath('data.checkout.mode', 'coupon');
        $payment = Payment::query()->where('status', 'paid')->sole();
        $this->assertSame('coupon', $payment->gateway);
        $this->assertSame(CouponRedemptionStatus::Confirmed, CouponRedemption::query()->sole()->status);
        $this->assertSame(0, Invoice::query()->sole()->amount_minor);
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/billing/subscription')->assertOk()
            ->assertJsonPath('data.access.status', 'active')->assertJsonPath('data.access.plan.code', $plan->code);
    }

    public function test_a_fixed_coupon_never_takes_the_amount_below_zero(): void
    {
        config(['legalworkspace.subscriptions.gateway' => 'none']);
        $advocate = $this->practiceOwner();
        $plan = $this->billingPlan(['price_minor' => 50000]);
        $coupon = $this->coupon(['type' => CouponType::Fixed, 'value' => 900000, 'currency' => 'INR']);

        $this->startCheckout($advocate, $plan, ['coupon' => $coupon->code])->assertCreated()
            ->assertJsonPath('data.payment.amount_minor', 0)->assertJsonPath('data.payment.coupon.discount_minor', 50000);
    }
}
