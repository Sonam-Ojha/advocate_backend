<?php

namespace Tests\Feature\Billing\Phase17Payments;

use App\Enums\BillingAuditType;
use App\Enums\PaymentStatus;
use App\Enums\RefundStatus;
use App\Enums\SubscriptionStatus;
use App\Models\AdminAuditLog;
use App\Models\BillingAudit;
use App\Models\NotificationDelivery;
use App\Models\PaymentDispute;
use App\Models\PaymentRefund;
use App\Models\Subscription;
use App\Services\Billing\Gateways\GatewayRefund;
use App\Services\Billing\Gateways\MockGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\BillingTestHelpers;
use Tests\Support\HearingTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 17 §15: refunds (permission, re-authentication, reason, confirmation, provider answer only), credit notes, disputes. */
class RefundsAndDisputesTest extends TestCase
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

    public function test_a_refund_needs_the_permission_reauthentication_a_reason_and_confirmation(): void
    {
        $payment = $this->paidPayment($this->practiceOwner(), $this->billingPlan());
        $url = "/api/v1/admin/payments/{$payment->uuid}/refunds";

        $this->asAdmin($this->adminWith(['payments.view', 'payments.edit']));
        $this->postJson($url, ['reason' => 'Duplicate charge', 'confirm' => true])->assertForbidden();

        $admin = $this->adminWith(['payments.view', 'payments.refund']);
        $this->asAdmin($admin, reauth: false);
        $this->postJson($url, ['reason' => 'Duplicate charge', 'confirm' => true])->assertForbidden()->assertJsonPath('code', 'reauth_required');

        $this->asAdmin($admin);
        $this->postJson($url, ['reason' => 'Duplicate charge'])->assertStatus(422)->assertJsonValidationErrors(['confirm']);
        $this->postJson($url, ['reason' => 'Duplicate charge', 'confirm' => false])->assertStatus(422)->assertJsonValidationErrors(['confirm']);
        $this->postJson($url, ['confirm' => true])->assertStatus(422)->assertJsonValidationErrors(['reason']);
        $this->postJson($url, ['reason' => 'Too much', 'confirm' => true, 'amount_minor' => $payment->amount_minor + 1])
            ->assertStatus(422)->assertJsonPath('code', 'refund_amount_invalid');
        $this->assertSame(0, PaymentRefund::query()->count());

        // An advocate cannot reach the admin endpoint at all.
        $this->withHeaders($this->bearer($payment->user))->postJson($url, ['reason' => 'Please', 'confirm' => true])->assertForbidden();
        $this->assertSame(0, PaymentRefund::query()->count());
    }

    public function test_a_full_refund_succeeds_only_when_the_provider_confirms_it_and_moves_the_subscription_to_refunded(): void
    {
        $advocate = $this->practiceOwner();
        $plan = $this->billingPlan(['price_minor' => 50000]);
        $payment = $this->paidPayment($advocate, $plan);
        $admin = $this->adminWith(['payments.view', 'payments.refund', 'invoices.view']);
        $this->asAdmin($admin);

        $refund = $this->postJson("/api/v1/admin/payments/{$payment->uuid}/refunds", ['reason' => 'Charged by mistake', 'confirm' => true])
            ->assertCreated()->assertJsonPath('data.refund.status', 'pending')->assertJsonPath('data.refund.type', 'full')
            ->json('data.refund.uuid');
        // Asked, not yet confirmed: nothing changes for the advocate.
        $this->assertSame(PaymentStatus::Paid, $payment->refresh()->status);
        $this->assertSame(SubscriptionStatus::Active, Subscription::query()->where('user_id', $advocate->id)->sole()->status);
        $this->assertTrue(AdminAuditLog::query()->where('action', 'payments.refund_requested')->exists());

        // The provider's answer (a status check) completes it.
        $this->postJson("/api/v1/admin/payments/refunds/{$refund}/sync")->assertOk()
            ->assertJsonPath('data.refund.status', 'succeeded');
        $record = PaymentRefund::query()->sole();
        $this->assertMatchesRegularExpression('/^INV-CN-2026-\d{6}$/', $record->credit_note_number);
        $this->assertSame(PaymentStatus::Refunded, $payment->refresh()->status);
        $this->assertSame(50000, $payment->refunded_minor);
        $this->assertSame(SubscriptionStatus::Refunded, Subscription::query()->where('user_id', $advocate->id)->sole()->status);
        $this->assertTrue(BillingAudit::query()->where('type', BillingAuditType::RefundSucceeded)->exists());
        $this->assertTrue(NotificationDelivery::query()->where('user_id', $advocate->id)->where('kind', 'subscription.refund_succeeded')->exists());

        $this->get("/api/v1/admin/payments/refunds/{$refund}/credit-note")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->postJson("/api/v1/admin/payments/{$payment->uuid}/refunds", ['reason' => 'Again', 'confirm' => true])
            ->assertStatus(422)->assertJsonPath('code', 'payment_not_refundable');

        // The advocate sees the refund and the credit note of their own payment only.
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/billing/refunds')->assertOk()
            ->assertJsonPath('data.items.0.uuid', $refund)->assertJsonPath('data.items.0.status', 'succeeded');
        $this->withHeaders($this->bearer($advocate))->get("/api/v1/billing/refunds/{$refund}/credit-note")->assertOk();
        $this->withHeaders($this->bearer($this->practiceOwner()))->get("/api/v1/billing/refunds/{$refund}/credit-note")->assertNotFound();
        $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/billing/payments/{$payment->uuid}")->assertOk()
            ->assertJsonPath('data.payment.refund_status', 'full')->assertJsonPath('data.payment.refunded_minor', 50000);
    }

    public function test_partial_refunds_add_up_and_a_declined_refund_changes_nothing(): void
    {
        $advocate = $this->practiceOwner();
        $payment = $this->paidPayment($advocate, $this->billingPlan(['price_minor' => 50000]));
        $this->asAdmin($this->adminWith(['payments.view', 'payments.refund']));
        $url = "/api/v1/admin/payments/{$payment->uuid}/refunds";

        app(MockGateway::class)->declineNextRefund();
        $this->postJson($url, ['amount_minor' => 10000, 'reason' => 'Goodwill', 'confirm' => true])->assertCreated()
            ->assertJsonPath('data.refund.status', 'failed');
        $this->assertSame(PaymentStatus::Paid, $payment->refresh()->status);

        $first = $this->postJson($url, ['amount_minor' => 20000, 'reason' => 'Goodwill', 'confirm' => true])->assertCreated()->json('data.refund.uuid');
        // A refund webhook from the provider completes it.
        $record = PaymentRefund::query()->where('uuid', $first)->sole();
        $this->signedMockWebhook(app(MockGateway::class)->refundEventBody($record, true))->assertOk()->assertJsonPath('data.outcome', 'processed');
        $this->assertSame(PaymentStatus::PartiallyRefunded, $payment->refresh()->status);
        $this->assertSame(SubscriptionStatus::Active, Subscription::query()->where('user_id', $advocate->id)->sole()->status);

        $this->getJson("/api/v1/admin/payments/{$payment->uuid}")->assertOk()->assertJsonPath('data.refundable_minor', 30000);
        $this->postJson($url, ['amount_minor' => 30001, 'reason' => 'Rest', 'confirm' => true])->assertStatus(422);
        $second = $this->postJson($url, ['reason' => 'Rest', 'confirm' => true])->assertCreated()
            ->assertJsonPath('data.refund.amount_minor', 30000)->json('data.refund.uuid');
        app(MockGateway::class)->setSandboxRefund(PaymentRefund::query()->where('uuid', $second)->value('gateway_refund_id'), GatewayRefund::SUCCEEDED);
        $this->postJson("/api/v1/admin/payments/refunds/{$second}/sync")->assertOk()->assertJsonPath('data.refund.status', 'succeeded');
        $this->assertSame(PaymentStatus::Refunded, $payment->refresh()->status);
        $this->assertSame(50000, $payment->refunded_minor);
        $this->assertSame(RefundStatus::Failed, PaymentRefund::query()->orderBy('id')->first()->status);
    }

    public function test_disputes_come_from_webhooks_or_an_admin(): void
    {
        $payment = $this->paidPayment($this->practiceOwner(), $this->billingPlan(['price_minor' => 50000]));
        $gateway = app(MockGateway::class);

        $this->signedMockWebhook($gateway->disputeEventBody($payment, 'dp_1', 'open'))->assertOk()->assertJsonPath('data.outcome', 'processed');
        $this->signedMockWebhook($gateway->disputeEventBody($payment, 'dp_1', 'won'))->assertOk();
        $dispute = PaymentDispute::query()->sole();
        $this->assertSame('won', $dispute->status->value);
        $this->assertSame('webhook', $dispute->source);

        $this->asAdmin($this->adminWith(['payments.view']));
        $this->postJson("/api/v1/admin/payments/{$payment->uuid}/disputes", ['reason' => 'Bank called'])->assertForbidden();

        $this->asAdmin($this->adminWith(['payments.view', 'payments.edit']));
        $uuid = $this->postJson("/api/v1/admin/payments/{$payment->uuid}/disputes", ['amount_minor' => 1000, 'reason_code' => 'fraud', 'reason' => 'Bank called'])
            ->assertCreated()->assertJsonPath('data.dispute.source', 'admin')->json('data.dispute.uuid');
        $this->patchJson("/api/v1/admin/payments/disputes/{$uuid}", ['status' => 'lost', 'reason' => 'Bank decided'])->assertOk()
            ->assertJsonPath('data.dispute.status', 'lost');
        $this->postJson("/api/v1/admin/payments/{$payment->uuid}/disputes", ['amount_minor' => 50001, 'reason' => 'Too much'])
            ->assertStatus(422)->assertJsonPath('code', 'dispute_amount_invalid');
        $this->getJson('/api/v1/admin/payments/disputes')->assertOk()->assertJsonCount(2, 'data.items');
    }
}
