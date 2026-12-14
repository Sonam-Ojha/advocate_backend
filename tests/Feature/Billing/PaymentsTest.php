<?php

namespace Tests\Feature\Billing;

use App\Enums\BillingAuditType;
use App\Enums\PaymentStatus;
use App\Models\BillingAudit;
use App\Models\Invoice;
use App\Models\NotificationDelivery;
use App\Models\Payment;
use App\Models\PaymentWebhookEvent;
use App\Models\Subscription;
use App\Services\Billing\Gateways\GatewayEvent;
use App\Services\Billing\Gateways\MockGateway;
use App\Services\Billing\Gateways\PaymentGatewayException;
use App\Services\Billing\Gateways\RazorpayGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\Support\AuthTestHelpers;
use Tests\Support\BillingTestHelpers;
use Tests\Support\HearingTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 11: checkout, sandbox payments, signed idempotent webhooks, renewal, failed payments and invoices. */
class PaymentsTest extends TestCase
{
    use AuthTestHelpers, BillingTestHelpers, HearingTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        $this->enforceSubscriptions();
        $this->useMockGateway();
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_checkout_fixes_the_amount_and_a_verified_webhook_activates_the_subscription(): void
    {
        $this->freezeNow('2026-12-10 10:00');
        config(['legalworkspace.subscriptions.invoice.tax_percent' => 18]);
        $advocate = $this->practiceOwner(['name' => 'Meera Joshi']);
        $plan = $this->billingPlan(['name' => 'Professional', 'price_minor' => 100000, 'discount_percent' => 10, 'billing_cycle' => 'quarterly', 'duration_months' => 3]);

        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/billing/plans')->assertOk()
            ->assertJsonPath('data.plans.0.price_minor', 100000)->assertJsonPath('data.plans.0.discount_minor', 10000)
            ->assertJsonPath('data.plans.0.tax_minor', 16200)->assertJsonPath('data.plans.0.payable_minor', 106200)
            ->assertJsonPath('data.payments', ['gateway' => 'mock', 'available' => true, 'sandbox' => true]);

        $response = $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/billing/checkout', ['plan' => $plan->uuid])
            ->assertCreated()
            ->assertJsonPath('data.payment.status', 'created')->assertJsonPath('data.payment.purpose', 'new')
            ->assertJsonPath('data.payment.amount_minor', 106200)->assertJsonPath('data.checkout.mode', 'mock');
        // Gateway ids are never sent to the client.
        $this->assertStringNotContainsString('mock_order_', $response->getContent());
        $payment = Payment::query()->sole();

        // Checkout alone changes nothing: the advocate is still on the trial.
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/auth/me')->assertJsonPath('data.subscription.status', 'trial');

        $this->mockWebhook($payment)->assertOk()->assertJsonPath('data.outcome', 'processed');

        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/billing/subscription')->assertOk()
            ->assertJsonPath('data.access.status', 'active')->assertJsonPath('data.access.mode', 'full')
            ->assertJsonPath('data.access.plan.code', $plan->code)
            ->assertJsonPath('data.subscription.source', 'payment');
        $this->assertSame('2027-03-10', Subscription::query()->sole()->ends_at->setTimezone('Asia/Kolkata')->toDateString());

        $invoice = Invoice::query()->sole();
        $this->assertMatchesRegularExpression('/^INV-2026-\d{6}$/', $invoice->number);
        $this->assertSame([100000, 10000, 16200, 106200], [$invoice->base_minor, $invoice->discount_minor, $invoice->tax_minor, $invoice->amount_minor]);
        $this->assertSame('Meera Joshi', $invoice->billed_name);

        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/billing/payments')->assertOk()
            ->assertJsonPath('data.items.0.status', 'paid')->assertJsonPath('data.items.0.invoice.number', $invoice->number);
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/billing/invoices')->assertOk()
            ->assertJsonPath('data.items.0.number', $invoice->number)->assertJsonPath('data.items.0.plan_name', 'Professional');

        $pdf = $this->withHeaders($this->bearer($advocate))->get("/api/v1/billing/invoices/{$invoice->uuid}/download")->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->assertStringContainsString($invoice->number, $pdf->getContent());
        $this->assertStringContainsString('INR 1,062.00', $pdf->getContent());

        $this->assertSame(1, NotificationDelivery::query()->where('user_id', $advocate->id)->where('channel', 'in_app')->where('kind', 'subscription.payment_received')->count());
        $this->assertSame(1, BillingAudit::query()->where('type', BillingAuditType::PaymentSucceeded)->count());
    }

    public function test_webhooks_are_verified_and_processed_exactly_once(): void
    {
        $advocate = $this->practiceOwner();
        $plan = $this->billingPlan(['duration_months' => 1]);
        $payment = $this->checkout($advocate, $plan);
        $gateway = app(MockGateway::class);
        $body = $gateway->eventBody($payment, true, 'evt_fixed_1');

        // Wrong or missing signature: refused, nothing read from the body.
        $this->call('POST', '/api/v1/billing/webhooks/mock', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_MOCK_SIGNATURE' => str_repeat('0', 64)], $body)
            ->assertStatus(400)->assertJsonPath('code', 'invalid_signature');
        $this->call('POST', '/api/v1/billing/webhooks/mock', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $body)->assertStatus(400);
        // A signature of a different body does not fit a tampered one.
        $tampered = str_replace('payment.succeeded', 'payment.failed', $body);
        $this->call('POST', '/api/v1/billing/webhooks/mock', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_MOCK_SIGNATURE' => $gateway->sign($body)], $tampered)->assertStatus(400);
        $this->assertSame(PaymentStatus::Created, $payment->fresh()->status);
        $this->assertSame(0, PaymentWebhookEvent::query()->count());

        // Only the configured gateway has a webhook endpoint.
        $this->postJson('/api/v1/billing/webhooks/razorpay', [])->assertStatus(404);

        $this->mockWebhook($payment, body: $body)->assertOk()->assertJsonPath('data.outcome', 'processed');
        $endsAt = Subscription::query()->sole()->ends_at;

        // The same event again, and a second event for the same payment: no second period, no second invoice.
        $this->mockWebhook($payment, body: $body)->assertOk()->assertJsonPath('data.outcome', 'duplicate');
        $this->mockWebhook($payment, true, 'evt_fixed_2')->assertOk()->assertJsonPath('data.outcome', 'already_paid');
        // A late "failed" event never takes a paid payment back.
        $this->mockWebhook($payment, false, 'evt_fixed_3')->assertOk()->assertJsonPath('data.outcome', 'already_paid');

        $this->assertTrue($endsAt->equalTo(Subscription::query()->sole()->ends_at));
        $this->assertSame(1, Invoice::query()->count());
        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
        $this->assertSame(3, PaymentWebhookEvent::query()->count());
        $this->assertSame(1, BillingAudit::query()->where('type', BillingAuditType::SubscriptionActivated)->count());

        // An event for an unknown order is acknowledged and ignored.
        $unknown = (string) json_encode(['id' => 'evt_x', 'type' => GatewayEvent::SUCCEEDED, 'order_id' => 'mock_order_unknown', 'amount' => 1, 'currency' => 'INR']);
        $this->mockWebhook($payment, body: $unknown)->assertOk()->assertJsonPath('data.outcome', 'unmatched');
    }

    public function test_a_paid_amount_that_does_not_match_activates_nothing(): void
    {
        $advocate = $this->practiceOwner();
        $payment = $this->checkout($advocate, $this->billingPlan(['price_minor' => 99900]));
        $body = (string) json_encode(['id' => 'evt_low', 'type' => GatewayEvent::SUCCEEDED, 'order_id' => $payment->gateway_order_id, 'amount' => 100, 'currency' => 'INR']);

        $this->mockWebhook($payment, body: $body)->assertOk()->assertJsonPath('data.outcome', 'amount_mismatch');

        $this->assertSame(PaymentStatus::Created, $payment->fresh()->status);
        $this->assertSame(0, Invoice::query()->count());
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/auth/me')->assertJsonPath('data.subscription.status', 'trial');
    }

    public function test_a_failed_payment_changes_no_access_and_the_advocate_can_pay_again(): void
    {
        $advocate = $this->practiceOwner();
        $plan = $this->billingPlan();
        $this->trial($advocate, now()->subDay());
        $client = ['name' => 'Asha Verma', 'type' => 'individual', 'preferred_locale' => 'en'];

        $first = $this->checkout($advocate, $plan);
        $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/billing/payments/{$first->uuid}/simulate", ['outcome' => 'failure'])
            ->assertOk()->assertJsonPath('data.outcome', 'processed')
            ->assertJsonPath('data.payment.status', 'failed')->assertJsonPath('data.payment.failure_code', 'payment_declined')
            ->assertJsonPath('data.access.mode', 'read_only');

        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/clients', $client)->assertStatus(402);
        $this->assertSame(0, Invoice::query()->count());
        $this->assertSame(1, NotificationDelivery::query()->where('user_id', $advocate->id)->where('channel', 'in_app')->where('kind', 'subscription.payment_failed')->count());
        $this->assertSame(1, BillingAudit::query()->where('type', BillingAuditType::PaymentFailed)->count());

        // Paying again works, and access is back on the very next request.
        $second = $this->checkout($advocate, $plan);
        $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/billing/payments/{$second->uuid}/simulate", ['outcome' => 'success'])
            ->assertOk()->assertJsonPath('data.payment.status', 'paid')->assertJsonPath('data.access.mode', 'full')->assertJsonPath('data.access.status', 'active');
        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/clients', $client)->assertCreated();

        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/billing/payments')->assertOk()
            ->assertJsonPath('data.pagination.total', 2)
            ->assertJsonPath('data.items.0.status', 'paid')->assertJsonPath('data.items.1.status', 'failed');
    }

    public function test_renewal_is_added_after_the_running_period_and_restores_an_expired_account_from_today(): void
    {
        $this->freezeNow('2026-12-10 10:00');
        $advocate = $this->practiceOwner();
        $plan = $this->billingPlan(['duration_months' => 1]);
        $this->subscribe($advocate, $plan, Carbon::parse('2026-12-20 10:00', 'Asia/Kolkata'));

        // Early renewal: the new month starts when the current one ends.
        $payment = $this->checkout($advocate, $plan);
        $this->assertSame('renewal', $payment->purpose);
        $this->mockWebhook($payment)->assertOk();
        $this->assertSame('2027-01-20', Subscription::query()->sole()->ends_at->setTimezone('Asia/Kolkata')->toDateString());
        $this->assertSame('2026-12-20', Invoice::query()->sole()->period_start->setTimezone('Asia/Kolkata')->toDateString());

        // Long after expiry: read-only, then a renewal starts from the day of payment.
        $this->freezeNow('2027-03-01 10:00');
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/auth/me')->assertJsonPath('data.subscription.mode', 'read_only');
        $this->mockWebhook($this->checkout($advocate, $plan))->assertOk();
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/auth/me')
            ->assertJsonPath('data.subscription.mode', 'full')->assertJsonPath('data.subscription.status', 'active');
        $this->assertSame('2027-04-01', Subscription::query()->sole()->ends_at->setTimezone('Asia/Kolkata')->toDateString());
    }

    public function test_payments_invoices_and_notices_show_the_plan_name_in_the_readers_language(): void
    {
        $plan = $this->billingPlan(['name' => 'Professional', 'name_hi' => 'प्रोफेशनल']);
        $advocate = $this->practiceOwner();
        $advocate->forceFill(['preferred_locale' => 'hi'])->save();
        $hindi = ['Accept-Language' => 'hi', ...$this->bearer($advocate)];

        // A failed payment: the notice is written in the advocate's own language.
        $failed = $this->checkout($advocate, $plan);
        $this->mockWebhook($failed, success: false)->assertOk();
        $this->withHeaders($hindi)->getJson('/api/v1/account/notifications')->assertOk()
            ->assertJsonPath('data.0.body', '"प्रोफेशनल" के लिए आपका भुगतान पूरा नहीं हो सका। सदस्यता के लिए कोई राशि नहीं ली गई; आप सदस्यता से फिर प्रयास कर सकते हैं।');

        $paid = $this->checkout($advocate, $plan);
        $this->mockWebhook($paid)->assertOk();
        // The plan is renamed later: the payment and the invoice keep the names they were sold under.
        $plan->forceFill(['name' => 'Pro', 'name_hi' => 'प्रो'])->save();

        $this->app['auth']->forgetGuards();
        $this->withHeaders($hindi)->getJson('/api/v1/billing/payments')->assertOk()
            ->assertJsonPath('data.items.0.plan.name', 'प्रोफेशनल')->assertJsonPath('data.items.1.plan.name', 'प्रोफेशनल');
        $this->withHeaders($hindi)->getJson('/api/v1/billing/invoices')->assertOk()->assertJsonPath('data.items.0.plan_name', 'प्रोफेशनल');
        $invoice = $paid->refresh()->invoice;
        $this->withHeaders($hindi)->getJson("/api/v1/billing/invoices/{$invoice->uuid}")->assertOk()->assertJsonPath('data.plan_name', 'प्रोफेशनल');

        $this->app['auth']->forgetGuards();
        $english = ['Accept-Language' => 'en', ...$this->bearer($advocate)];
        $this->withHeaders($english)->getJson('/api/v1/billing/payments')->assertOk()->assertJsonPath('data.items.0.plan.name', 'Professional');
        $this->withHeaders($english)->getJson("/api/v1/billing/invoices/{$invoice->uuid}")->assertOk()->assertJsonPath('data.plan_name', 'Professional');
        // A plan without a Hindi name falls back to its default name.
        $plain = $this->checkout($advocate, $this->billingPlan(['name' => 'Starter']));
        $this->withHeaders($hindi)->getJson("/api/v1/billing/payments/{$plain->uuid}")->assertOk()->assertJsonPath('data.payment.plan.name', 'Starter');
        $this->assertSame('Professional', $invoice->plan_name);
    }

    public function test_payments_and_invoices_belong_to_their_advocate(): void
    {
        $advocate = $this->practiceOwner();
        $other = $this->practiceOwner();
        $payment = $this->checkout($advocate, $this->billingPlan());
        $this->mockWebhook($payment)->assertOk();
        $invoice = Invoice::query()->sole();

        $this->withHeaders($this->bearer($other))->getJson("/api/v1/billing/payments/{$payment->uuid}")->assertStatus(404);
        $this->withHeaders($this->bearer($other))->postJson("/api/v1/billing/payments/{$payment->uuid}/simulate", ['outcome' => 'success'])->assertStatus(404);
        $this->withHeaders($this->bearer($other))->getJson("/api/v1/billing/invoices/{$invoice->uuid}")->assertStatus(404);
        $this->withHeaders($this->bearer($other))->get("/api/v1/billing/invoices/{$invoice->uuid}/download")->assertStatus(404);
        $this->withHeaders($this->bearer($other))->getJson('/api/v1/billing/invoices')->assertOk()->assertJsonPath('data.pagination.total', 0);

        $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/billing/invoices/{$invoice->uuid}")->assertOk()->assertJsonPath('data.number', $invoice->number);
    }

    public function test_without_a_gateway_online_payment_is_not_offered_and_the_sandbox_never_runs_in_production(): void
    {
        $advocate = $this->practiceOwner();
        $plan = $this->billingPlan();

        config(['legalworkspace.subscriptions.gateway' => 'none']);
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/billing/plans')
            ->assertJsonPath('data.payments', ['gateway' => 'none', 'available' => false, 'sandbox' => false]);
        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/billing/checkout', ['plan' => $plan->uuid])
            ->assertStatus(503)->assertJsonPath('code', 'payments_unavailable');
        $this->assertSame(0, Payment::query()->count());

        // Inactive plans cannot be bought.
        $this->useMockGateway();
        $hidden = $this->billingPlan(['is_active' => false]);
        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/billing/checkout', ['plan' => $hidden->uuid])
            ->assertStatus(422)->assertJsonPath('code', 'plan_unavailable');

        $payment = $this->checkout($advocate, $plan);
        $this->app->detectEnvironment(fn () => 'production');
        try {
            $this->assertFalse(app(MockGateway::class)->available());
            $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/billing/payments/{$payment->uuid}/simulate", ['outcome' => 'success'])->assertStatus(404);
            $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/billing/checkout', ['plan' => $plan->uuid])->assertStatus(503);
            $this->mockWebhook($payment)->assertStatus(404);
        } finally {
            $this->app->detectEnvironment(fn () => 'testing');
        }
        $this->assertSame(PaymentStatus::Created, $payment->fresh()->status);
    }

    public function test_razorpay_driver_creates_orders_and_verifies_webhook_signatures_without_a_real_account(): void
    {
        $gateway = app(RazorpayGateway::class);
        $this->assertFalse($gateway->available());

        config(['legalworkspace.subscriptions.gateways.razorpay' => [
            'key_id' => 'rzp_test_placeholder', 'key_secret' => 'placeholder-secret', 'webhook_secret' => 'placeholder-webhook',
            'base_url' => 'https://api.razorpay.test/v1', 'timeout' => 5,
        ], 'legalworkspace.subscriptions.gateway' => 'razorpay']);
        $this->assertTrue($gateway->available());

        Http::fake(['api.razorpay.test/v1/orders' => Http::response(['id' => 'order_TEST123', 'status' => 'created'])]);
        $advocate = $this->practiceOwner(['name' => 'Meera Joshi', 'email' => 'meera@example.test']);
        $response = $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/billing/checkout', ['plan' => $this->billingPlan(['price_minor' => 50000])->uuid])
            ->assertCreated()->assertJsonPath('data.checkout.mode', 'razorpay')->assertJsonPath('data.checkout.order_id', 'order_TEST123');
        $this->assertStringNotContainsString('placeholder-secret', $response->getContent());
        $payment = Payment::query()->sole();

        // Only the amount, currency and our payment uuid go to the gateway: no personal data.
        Http::assertSent(function ($request) use ($payment) {
            $sent = json_encode($request->data());

            return $request->url() === 'https://api.razorpay.test/v1/orders'
                && $request['amount'] === 50000 && $request['currency'] === 'INR' && $request['receipt'] === $payment->uuid
                && ! str_contains($sent, 'Meera') && ! str_contains($sent, 'meera@example.test');
        });

        $body = (string) json_encode(['event' => 'payment.captured', 'payload' => ['payment' => ['entity' => [
            'id' => 'pay_TEST456', 'order_id' => 'order_TEST123', 'amount' => 50000, 'currency' => 'INR',
        ]]]]);
        $server = fn (string $signature) => ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_RAZORPAY_SIGNATURE' => $signature, 'HTTP_X_RAZORPAY_EVENT_ID' => 'evt_rzp_1'];

        $this->call('POST', '/api/v1/billing/webhooks/razorpay', [], [], [], $server('bad'), $body)->assertStatus(400);
        $this->call('POST', '/api/v1/billing/webhooks/razorpay', [], [], [], $server(hash_hmac('sha256', $body, 'placeholder-webhook')), $body)
            ->assertOk()->assertJsonPath('data.outcome', 'processed');
        $this->call('POST', '/api/v1/billing/webhooks/razorpay', [], [], [], $server(hash_hmac('sha256', $body, 'placeholder-webhook')), $body)
            ->assertOk()->assertJsonPath('data.outcome', 'duplicate');
        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
        $this->assertSame(1, Invoice::query()->count());

        // Events the app does not act on are acknowledged.
        $other = (string) json_encode(['event' => 'refund.created', 'payload' => []]);
        $request = Request::create('/', 'POST', [], [], [], [], $other);
        $request->headers->set('X-Razorpay-Signature', hash_hmac('sha256', $other, 'placeholder-webhook'));
        $this->assertNull($gateway->parseWebhook($request));

        // Gateway errors become stable codes; the payment is closed as failed.
        config(['legalworkspace.subscriptions.gateways.razorpay.base_url' => 'https://rzp-down.test/v1']);
        Http::fake(['rzp-down.test/*' => Http::response(['error' => ['code' => 'BAD_REQUEST_ERROR']], 401)]);
        $this->expectException(PaymentGatewayException::class);
        $gateway->createOrder($payment);
    }
}
