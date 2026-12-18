<?php

namespace Tests\Feature\Billing\Phase17Payments;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Services\Billing\Gateways\CashfreeGateway;
use App\Services\Billing\Gateways\GatewayPaymentStatus;
use App\Services\Billing\Gateways\GatewayRefund;
use App\Services\Billing\Gateways\PaymentGatewayException;
use App\Services\Billing\Gateways\RazorpayGateway;
use App\Services\Billing\Gateways\RealGatewayGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\BillingTestHelpers;
use Tests\Support\HearingTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 17 D8/D9: the Cashfree and Razorpay server drivers (request shapes only, Http::fake — never the real services). */
class GatewayDriversTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, BillingTestHelpers, HearingTestHelpers, Phase17PaymentsHelpers, PracticeTestHelpers, RefreshDatabase;

    private const CF_SECRET = 'cf-test-secret-not-real';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        $this->enforceSubscriptions();
        Http::preventStrayRequests();
        $this->freezeNow('2026-12-12 10:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function useCashfree(): void
    {
        config([
            'legalworkspace.subscriptions.gateway' => 'cashfree',
            'legalworkspace.subscriptions.gateways.cashfree' => [
                'client_id' => 'cf-test-id', 'client_secret' => self::CF_SECRET,
                'base_url' => 'https://cashfree.test/pg', 'api_version' => '2023-08-01', 'timeout' => 5,
            ],
        ]);
    }

    private function cashfreeWebhook(array $payload, ?string $timestamp = null, ?string $signature = null)
    {
        $body = (string) json_encode($payload);
        $timestamp ??= (string) (now()->getTimestamp() * 1000);
        $signature ??= base64_encode(hash_hmac('sha256', $timestamp.$body, self::CF_SECRET, true));

        return $this->call('POST', '/api/v1/billing/webhooks/cashfree', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_WEBHOOK_SIGNATURE' => $signature, 'HTTP_X_WEBHOOK_TIMESTAMP' => $timestamp,
        ], $body);
    }

    public function test_cashfree_creates_an_order_and_a_signed_webhook_activates_the_subscription(): void
    {
        $this->useCashfree();
        $advocate = $this->practiceOwner(['email' => 'meera@example.test', 'phone' => '+919800000001']);
        $plan = $this->billingPlan(['price_minor' => 49900]);
        Http::fake(['cashfree.test/pg/orders' => fn (HttpRequest $r) => Http::response([
            'order_id' => $r['order_id'], 'payment_session_id' => 'session_abc', 'order_status' => 'ACTIVE',
        ])]);

        $response = $this->startCheckout($advocate, $plan)->assertCreated()
            ->assertJsonPath('data.checkout.mode', 'cashfree')->assertJsonPath('data.checkout.payment_session_id', 'session_abc');
        $this->assertStringNotContainsString(self::CF_SECRET, $response->getContent());
        Http::assertSent(function (HttpRequest $r) use ($advocate) {
            return $r->url() === 'https://cashfree.test/pg/orders' && $r->method() === 'POST'
                && $r->header('x-api-version')[0] === '2023-08-01' && $r['order_amount'] == 499.0 && $r['order_currency'] === 'INR'
                && ! str_contains($r->body(), (string) $advocate->email) && ! str_contains($r->body(), '9800000001');
        });
        $payment = Payment::query()->sole();
        $this->assertSame(CashfreeGateway::orderIdFor($payment), $payment->gateway_order_id);

        $event = ['type' => 'PAYMENT_SUCCESS_WEBHOOK', 'data' => [
            'order' => ['order_id' => $payment->gateway_order_id, 'order_amount' => 499.0],
            'payment' => ['cf_payment_id' => 98765, 'payment_amount' => 499.0, 'payment_currency' => 'INR', 'payment_status' => 'SUCCESS'],
        ]];
        $this->cashfreeWebhook($event, null, 'bad-signature')->assertStatus(400);
        $this->cashfreeWebhook($event, (string) now()->subDays(3)->getTimestamp())->assertOk()->assertJsonPath('data.outcome', 'replayed');
        $this->cashfreeWebhook($event)->assertOk()->assertJsonPath('data.outcome', 'processed');
        $this->assertSame(PaymentStatus::Paid, $payment->refresh()->status);
        $this->assertSame('98765', $payment->gateway_payment_id);
    }

    public function test_cashfree_status_query_and_refund_request_shapes(): void
    {
        $this->useCashfree();
        $payment = Payment::query()->forceCreate([
            'uuid' => (string) Str::uuid(), 'user_id' => $this->practiceOwner()->id, 'subscription_plan_id' => $this->billingPlan()->id, 'gateway' => 'cashfree',
            'gateway_order_id' => 'lw_order1', 'gateway_payment_id' => '98765', 'status' => PaymentStatus::Paid,
            'purpose' => 'new', 'base_minor' => 49900, 'discount_minor' => 0, 'tax_minor' => 0, 'amount_minor' => 49900, 'currency' => 'INR',
            'plan_snapshot' => ['code' => 'x'],
        ]);
        Http::fake([
            'cashfree.test/pg/orders/lw_order1' => Http::response(['order_status' => 'PAID', 'order_amount' => 499.0, 'order_currency' => 'INR']),
            'cashfree.test/pg/orders/lw_order1/payments' => Http::response([['payment_status' => 'SUCCESS', 'payment_amount' => 499.0, 'cf_payment_id' => 98765]]),
            'cashfree.test/pg/orders/lw_order1/refunds' => fn (HttpRequest $r) => Http::response(['refund_id' => $r['refund_id'], 'refund_status' => 'PENDING']),
        ]);
        $gateway = app(CashfreeGateway::class);

        $status = $gateway->fetchStatus($payment);
        $this->assertSame([GatewayPaymentStatus::PAID, 49900, 'INR', '98765'], [$status->status, $status->amountMinor, $status->currency, $status->paymentId]);

        $refund = PaymentRefund::query()->create(['payment_id' => $payment->id, 'user_id' => $payment->user_id, 'gateway' => 'cashfree',
            'type' => 'partial', 'amount_minor' => 10000, 'currency' => 'INR', 'status' => 'requested', 'reason' => 'Test', 'requested_at' => now()]);
        $answer = $gateway->refund($payment, $refund);
        $this->assertSame(GatewayRefund::PENDING, $answer->status);
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/orders/lw_order1/refunds') && $r['refund_amount'] == 100.0
            && str_starts_with((string) $r['refund_id'], 'lwr_'));
    }

    public function test_real_drivers_never_send_refunds_outside_production_and_testing(): void
    {
        $this->app['env'] = 'local';
        try {
            RealGatewayGuard::ensureRefundsAllowed(true);
            $this->fail('A real refund was allowed in development.');
        } catch (PaymentGatewayException $e) {
            $this->assertSame('refunds_disabled_in_development', $e->errorCode);
        } finally {
            $this->app['env'] = 'testing';
        }
        Http::assertNothingSent();
    }

    public function test_razorpay_status_query_and_refund_request_shapes(): void
    {
        config(['legalworkspace.subscriptions.gateways.razorpay' => [
            'key_id' => 'rzp_test_x', 'key_secret' => 'not-real', 'webhook_secret' => 'whsec-not-real',
            'base_url' => 'https://api.razorpay.test/v1', 'timeout' => 5,
        ]]);
        $payment = Payment::query()->forceCreate([
            'uuid' => (string) Str::uuid(), 'user_id' => $this->practiceOwner()->id, 'subscription_plan_id' => $this->billingPlan()->id, 'gateway' => 'razorpay',
            'gateway_order_id' => 'order_1', 'gateway_payment_id' => 'pay_1', 'status' => PaymentStatus::Paid,
            'purpose' => 'new', 'base_minor' => 49900, 'discount_minor' => 0, 'tax_minor' => 0, 'amount_minor' => 49900, 'currency' => 'INR',
            'plan_snapshot' => ['code' => 'x'],
        ]);
        Http::fake([
            'api.razorpay.test/v1/orders/order_1' => Http::response(['status' => 'paid', 'amount' => 49900, 'amount_paid' => 49900, 'currency' => 'INR']),
            'api.razorpay.test/v1/orders/order_1/payments' => Http::response(['items' => [['id' => 'pay_1', 'status' => 'captured']]]),
            'api.razorpay.test/v1/payments/pay_1/refunds*' => Http::response(['entity' => 'collection', 'count' => 0, 'items' => []]),
            'api.razorpay.test/v1/payments/pay_1/refund' => Http::response(['id' => 'rfnd_1', 'status' => 'processed']),
        ]);
        $gateway = app(RazorpayGateway::class);

        $status = $gateway->fetchStatus($payment);
        $this->assertSame([GatewayPaymentStatus::PAID, 49900, 'pay_1'], [$status->status, $status->amountMinor, $status->paymentId]);

        $refund = PaymentRefund::query()->create(['payment_id' => $payment->id, 'user_id' => $payment->user_id, 'gateway' => 'razorpay',
            'type' => 'full', 'amount_minor' => 49900, 'currency' => 'INR', 'status' => 'requested', 'reason' => 'Test', 'requested_at' => now()]);
        $answer = $gateway->refund($payment, $refund);
        $this->assertSame([GatewayRefund::SUCCEEDED, 'rfnd_1'], [$answer->status, $answer->refundId]);
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/payments/pay_1/refund') && $r['amount'] === 49900);
    }

    public function test_a_razorpay_refund_that_already_reached_the_gateway_is_not_sent_again(): void
    {
        config(['legalworkspace.subscriptions.gateways.razorpay' => [
            'key_id' => 'rzp_test_x', 'key_secret' => 'not-real', 'webhook_secret' => 'whsec-not-real',
            'base_url' => 'https://api.razorpay.test/v1', 'timeout' => 5,
        ]]);
        $payment = Payment::query()->forceCreate([
            'uuid' => (string) Str::uuid(), 'user_id' => $this->practiceOwner()->id, 'subscription_plan_id' => $this->billingPlan()->id, 'gateway' => 'razorpay',
            'gateway_order_id' => 'order_2', 'gateway_payment_id' => 'pay_2', 'status' => PaymentStatus::Paid,
            'purpose' => 'new', 'base_minor' => 49900, 'discount_minor' => 0, 'tax_minor' => 0, 'amount_minor' => 49900, 'currency' => 'INR',
            'plan_snapshot' => ['code' => 'x'],
        ]);
        // The first request timed out: the refund stayed "requested" with no gateway id, but Razorpay did process it.
        $refund = PaymentRefund::query()->create(['payment_id' => $payment->id, 'user_id' => $payment->user_id, 'gateway' => 'razorpay',
            'type' => 'partial', 'amount_minor' => 10000, 'currency' => 'INR', 'status' => 'requested', 'reason' => 'Test', 'requested_at' => now(),
            'failure_code' => 'gateway_unreachable']);
        Http::fake([
            'api.razorpay.test/v1/payments/pay_2/refunds*' => Http::response(['entity' => 'collection', 'count' => 2, 'items' => [
                ['id' => 'rfnd_other', 'status' => 'processed', 'amount' => 5000, 'receipt' => 'someone-else'],
                ['id' => 'rfnd_2', 'status' => 'processed', 'amount' => 10000, 'receipt' => $refund->uuid],
            ]]),
            'api.razorpay.test/v1/payments/pay_2/refund' => Http::response(['id' => 'rfnd_duplicate', 'status' => 'processed']),
        ]);

        $answer = app(RazorpayGateway::class)->refund($payment, $refund);

        $this->assertSame([GatewayRefund::SUCCEEDED, 'rfnd_2'], [$answer->status, $answer->refundId]);
        Http::assertNotSent(fn (HttpRequest $r) => $r->method() === 'POST');
    }

    public function test_provider_status_shows_configuration_without_keys_and_the_apps_have_no_gateway(): void
    {
        $this->useCashfree();
        $this->asAdmin($this->adminWith(['payments.view']));
        $response = $this->getJson('/api/v1/admin/payments/providers')->assertOk()
            ->assertJsonPath('data.platforms', ['web' => 'cashfree', 'android' => 'none', 'ios' => 'none']);
        $providers = collect($response->json('data.providers'))->keyBy('key');
        $this->assertTrue($providers['cashfree']['configured']);
        $this->assertTrue($providers['cashfree']['selected']);
        $this->assertFalse($providers['razorpay']['configured']);
        $this->assertStringNotContainsString(self::CF_SECRET, $response->getContent());
        $this->assertStringNotContainsString('cf-test-id', $response->getContent());

        $this->asAdmin($this->adminWith(['invoices.view']));
        $this->getJson('/api/v1/admin/payments/providers')->assertForbidden();
    }
}
