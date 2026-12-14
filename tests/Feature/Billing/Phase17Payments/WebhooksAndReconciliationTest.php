<?php

namespace Tests\Feature\Billing\Phase17Payments;

use App\Enums\BillingAuditType;
use App\Enums\PaymentStatus;
use App\Enums\ReconciliationStatus;
use App\Enums\SubscriptionStatus;
use App\Models\BillingAudit;
use App\Models\Payment;
use App\Models\PaymentWebhookEvent;
use App\Models\Subscription;
use App\Services\Billing\Gateways\GatewayPaymentStatus;
use App\Services\Billing\Gateways\MockGateway;
use App\Services\Billing\PaymentReconciliation;
use App\Services\Billing\PaymentWebhooks;
use App\Services\Billing\SubscriptionChanges;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\BillingTestHelpers;
use Tests\Support\HearingTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 17 D8: webhook signature, duplicates, replay window, amount mismatch, unmatched; reconciliation and status checks. */
class WebhooksAndReconciliationTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, BillingTestHelpers, HearingTestHelpers, Phase17PaymentsHelpers, PracticeTestHelpers, RefreshDatabase;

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

    public function test_an_invalid_signature_is_refused_and_nothing_is_recorded(): void
    {
        $payment = $this->checkout($this->practiceOwner(), $this->billingPlan());
        $body = app(MockGateway::class)->eventBody($payment, true);

        $this->call('POST', '/api/v1/billing/webhooks/mock', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_MOCK_SIGNATURE' => str_repeat('0', 64),
        ], $body)->assertStatus(400)->assertJsonPath('code', 'invalid_signature');
        $this->call('POST', '/api/v1/billing/webhooks/mock', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $body)
            ->assertStatus(400);

        $this->assertSame(0, PaymentWebhookEvent::query()->count());
        $this->assertSame(PaymentStatus::Created, $payment->refresh()->status);
    }

    public function test_a_payment_confirmed_while_suspended_is_recorded_held_and_applied_on_unsuspend(): void
    {
        $advocate = $this->practiceOwner();
        $plan = $this->billingPlan(['price_minor' => 50000]);
        $first = $this->checkout($advocate, $plan);
        $this->mockWebhook($first)->assertOk()->assertJsonPath('data.outcome', 'processed');
        $subscription = Subscription::query()->where('user_id', $advocate->id)->sole();
        $endsAt = $subscription->ends_at;

        // A renewal order was opened, then the account was suspended, then the gateway confirmed the money.
        $this->app['auth']->forgetGuards();
        $renewal = $this->checkout($advocate, $plan);
        $admin = $this->ownerAdmin();
        DB::transaction(fn () => app(SubscriptionChanges::class)->suspend($subscription, $admin, 'Billing review'));
        $this->mockWebhook($renewal)->assertOk()->assertJsonPath('data.outcome', 'processed');

        $renewal->refresh();
        $this->assertSame(PaymentStatus::Paid, $renewal->status);
        $this->assertSame(PaymentWebhooks::HELD_SUSPENDED, $renewal->checkout_data['held']);
        $this->assertNull($renewal->invoice);
        $this->assertSame(SubscriptionStatus::Suspended, $subscription->fresh()->status);
        $this->assertTrue($endsAt->equalTo($subscription->fresh()->ends_at));
        $this->assertTrue(BillingAudit::query()->where('type', BillingAuditType::PaymentSucceeded)->get()
            ->contains(fn (BillingAudit $a) => ($a->properties['held'] ?? null) === 'subscription_suspended'));

        // Unsuspending applies the held payment: one more period and its invoice.
        DB::transaction(fn () => app(SubscriptionChanges::class)->unsuspend($subscription->fresh(), $admin, 'Review done'));
        $renewal->refresh();
        $this->assertNotNull($renewal->invoice);
        $this->assertArrayNotHasKey('held', $renewal->checkout_data ?? []);
        $row = $subscription->fresh();
        $this->assertSame(SubscriptionStatus::Active, $row->status);
        $this->assertTrue($row->ends_at->gt($endsAt));
        // Unsuspending again later never applies it twice.
        $this->assertFalse(app(PaymentWebhooks::class)->applyHeld($renewal));
    }

    public function test_a_duplicate_event_is_applied_once(): void
    {
        $payment = $this->checkout($this->practiceOwner(), $this->billingPlan());
        $body = app(MockGateway::class)->eventBody($payment, true, 'evt_same');

        $this->signedMockWebhook($body)->assertOk()->assertJsonPath('data.outcome', 'processed');
        $this->signedMockWebhook($body)->assertOk()->assertJsonPath('data.outcome', 'duplicate');
        // A new event for a payment that is already paid changes nothing.
        $this->mockWebhook($payment)->assertOk()->assertJsonPath('data.outcome', 'already_paid');
        $this->assertSame(1, BillingAudit::query()->where('type', BillingAuditType::PaymentSucceeded)->count());
    }

    public function test_an_event_older_than_the_replay_window_is_refused(): void
    {
        config(['legalworkspace.subscriptions.webhook_replay_window_minutes' => 60]);
        $payment = $this->checkout($this->practiceOwner(), $this->billingPlan());

        $old = app(MockGateway::class)->eventBody($payment, true, 'evt_old', now()->subHours(2)->getTimestamp());
        $this->signedMockWebhook($old)->assertOk()->assertJsonPath('data.outcome', 'replayed');
        $this->assertSame(PaymentStatus::Created, $payment->refresh()->status);
        $this->assertSame('replayed', PaymentWebhookEvent::query()->sole()->outcome);
        $this->assertTrue(BillingAudit::query()->where('type', BillingAuditType::WebhookRefused)->exists());

        // Far in the future is refused too.
        $future = app(MockGateway::class)->eventBody($payment, true, 'evt_future', now()->addHour()->getTimestamp());
        $this->signedMockWebhook($future)->assertOk()->assertJsonPath('data.outcome', 'replayed');

        $fresh = app(MockGateway::class)->eventBody($payment, true, 'evt_fresh', now()->subMinutes(5)->getTimestamp());
        $this->signedMockWebhook($fresh)->assertOk()->assertJsonPath('data.outcome', 'processed');
        $this->assertSame(PaymentStatus::Paid, $payment->refresh()->status);
    }

    public function test_amount_mismatch_and_unmatched_events_change_nothing(): void
    {
        $payment = $this->checkout($this->practiceOwner(), $this->billingPlan(['price_minor' => 50000]));
        $event = fn (array $over) => (string) json_encode([
            'id' => 'evt_'.bin2hex(random_bytes(4)), 'type' => 'payment.succeeded', 'order_id' => $payment->gateway_order_id,
            'payment_id' => 'pay_1', 'amount' => 50000, 'currency' => 'INR', 'created_at' => now()->getTimestamp(), ...$over,
        ]);

        $this->signedMockWebhook($event(['amount' => 49999]))->assertOk()->assertJsonPath('data.outcome', 'amount_mismatch');
        $this->signedMockWebhook($event(['currency' => 'USD']))->assertOk()->assertJsonPath('data.outcome', 'amount_mismatch');
        $this->signedMockWebhook($event(['order_id' => 'mock_order_unknown']))->assertOk()->assertJsonPath('data.outcome', 'unmatched');
        $this->assertSame(PaymentStatus::Created, $payment->refresh()->status);
    }

    public function test_a_pending_status_read_before_a_webhook_never_undoes_the_payment(): void
    {
        $advocate = $this->practiceOwner();
        $payment = $this->checkout($advocate, $this->billingPlan(['price_minor' => 50000]));
        // The status check read the payment while it was still "created" ...
        $stale = Payment::query()->findOrFail($payment->id);
        $gateway = app(MockGateway::class);
        // ... and meanwhile the payment was confirmed and applied.
        $gateway->setSandboxOrder($payment->gateway_order_id, GatewayPaymentStatus::PAID, $payment->amount_minor, 'INR', 'mock_pay_1');
        $this->assertSame(PaymentReconciliation::RECOVERED, app(PaymentReconciliation::class)->check($payment));
        $endsAt = Subscription::query()->where('user_id', $advocate->id)->sole()->ends_at;

        // The gateway answered "pending" to the stale check: the paid payment stays paid.
        $gateway->setSandboxOrder($payment->gateway_order_id, GatewayPaymentStatus::PENDING, $payment->amount_minor, 'INR');
        app(PaymentReconciliation::class)->check($stale);
        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);

        // A later "paid" answer under another event id is not applied a second time (no extra period).
        $gateway->setSandboxOrder($payment->gateway_order_id, GatewayPaymentStatus::PAID, $payment->amount_minor, 'INR', 'mock_pay_2');
        $this->assertSame(PaymentReconciliation::MATCHED, app(PaymentReconciliation::class)->check($payment->fresh()));
        $this->assertTrue($endsAt->equalTo(Subscription::query()->where('user_id', $advocate->id)->sole()->ends_at));
    }

    public function test_reconciliation_recovers_a_missed_webhook_and_flags_a_mismatch(): void
    {
        $advocate = $this->practiceOwner();
        $plan = $this->billingPlan(['price_minor' => 50000]);
        $missed = $this->checkout($advocate, $plan);
        $gateway = app(MockGateway::class);
        // The gateway took the money but the webhook never arrived.
        $gateway->setSandboxOrder($missed->gateway_order_id, GatewayPaymentStatus::PAID, $missed->amount_minor, 'INR', 'mock_pay_missed');

        $this->assertSame(PaymentReconciliation::RECOVERED, app(PaymentReconciliation::class)->check($missed));
        $missed->refresh();
        $this->assertSame(PaymentStatus::Paid, $missed->status);
        $this->assertSame(ReconciliationStatus::Matched, $missed->reconciliation_status);
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/billing/subscription')->assertJsonPath('data.access.status', 'active');

        // Paid here, but the gateway reports a different amount: flagged, nothing changed.
        $other = $this->paidPayment($this->practiceOwner(), $plan);
        $gateway->setSandboxOrder($other->gateway_order_id, GatewayPaymentStatus::PAID, 100, 'INR', 'mock_pay_x');
        $this->assertSame(PaymentReconciliation::AMOUNT_MISMATCH, app(PaymentReconciliation::class)->check($other));
        $this->assertSame(ReconciliationStatus::Mismatch, $other->refresh()->reconciliation_status);
        $this->assertSame(PaymentStatus::Paid, $other->status);

        // The admin sees the mismatch; the daily command checks recent payments again.
        $this->asAdmin($this->adminWith(['payments.view', 'payments.edit']));
        $this->getJson('/api/v1/admin/payments/reconciliation')->assertOk()
            ->assertJsonPath('data.counts.mismatch', 1)->assertJsonPath('data.mismatches.items.0.uuid', $other->uuid);
        $this->postJson('/api/v1/admin/payments/reconciliation/run', ['days' => 2])->assertOk()->assertJsonPath('data.totals.mismatch', 1);
        $this->artisan('legalworkspace:reconcile-payments', ['--days' => 2])->assertSuccessful();
    }

    public function test_the_advocate_can_ask_the_server_to_check_a_payment_but_cannot_mark_it_paid(): void
    {
        $advocate = $this->practiceOwner();
        $payment = $this->checkout($advocate, $this->billingPlan());

        // The gateway has nothing yet: still open.
        $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/billing/payments/{$payment->uuid}/verify", ['status' => 'paid'])
            ->assertOk()->assertJsonPath('data.payment.status', 'created');

        app(MockGateway::class)->setSandboxOrder($payment->gateway_order_id, GatewayPaymentStatus::PAID, $payment->amount_minor, 'INR', 'mock_pay_ok');
        $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/billing/payments/{$payment->uuid}/verify")
            ->assertOk()->assertJsonPath('data.payment.status', 'paid')->assertJsonPath('data.access.status', 'active');
    }
}
