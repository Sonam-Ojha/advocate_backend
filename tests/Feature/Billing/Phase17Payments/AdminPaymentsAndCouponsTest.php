<?php

namespace Tests\Feature\Billing\Phase17Payments;

use App\Models\AdminAuditLog;
use App\Models\Coupon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\BillingTestHelpers;
use Tests\Support\HearingTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 17 §15 / D10: admin transactions (filters, masked contacts, export) and coupon management. */
class AdminPaymentsAndCouponsTest extends TestCase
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

    public function test_transactions_are_filtered_masked_and_exported_with_reauthentication(): void
    {
        $plan = $this->billingPlan(['price_minor' => 50000]);
        $paidBy = $this->practiceOwner(['name' => 'Asha Verma', 'email' => 'asha.verma@example.test', 'phone' => '+919811112222']);
        $paid = $this->paidPayment($paidBy, $plan);
        $failedBy = $this->practiceOwner(['name' => 'Ravi Kumar']);
        $failed = $this->checkout($failedBy, $plan);
        $this->mockWebhook($failed, false)->assertOk();

        $this->asAdmin($this->adminWith(['payments.view']));
        $list = $this->getJson('/api/v1/admin/payments')->assertOk()->assertJsonPath('data.totals.count', 2)
            ->assertJsonPath('data.totals.paid_minor', 50000);
        $this->assertStringNotContainsString('asha.verma@example.test', $list->getContent());
        $this->assertStringNotContainsString('9811112222', $list->getContent());
        $this->assertStringNotContainsString((string) $paid->gateway_order_id, $list->getContent());
        $this->assertStringContainsString('a•', $list->getContent()); // masked e-mail

        $this->getJson('/api/v1/admin/payments?status=paid')->assertOk()->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.uuid', $paid->uuid);
        $this->getJson('/api/v1/admin/payments/failed')->assertOk()->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.uuid', $failed->uuid);
        $this->getJson('/api/v1/admin/payments?search=Ravi')->assertOk()->assertJsonCount(1, 'data.items');
        $this->getJson('/api/v1/admin/payments?search=%25')->assertOk()->assertJsonCount(0, 'data.items');
        $this->getJson('/api/v1/admin/payments?plan='.$plan->code.'&gateway=mock&from=2026-12-12&to=2026-12-12')->assertOk()->assertJsonCount(2, 'data.items');
        $this->getJson('/api/v1/admin/payments?status=bogus')->assertStatus(422);
        $this->getJson("/api/v1/admin/payments/{$paid->uuid}")->assertOk()
            ->assertJsonPath('data.payment.status', 'paid')->assertJsonPath('data.refundable_minor', 50000)
            ->assertJsonPath('data.events.0.outcome', 'processed');
        $this->get('/api/v1/admin/payments/export')->assertForbidden();

        $admin = $this->adminWith(['payments.view', 'payments.export']);
        $this->asAdmin($admin, reauth: false);
        $this->get('/api/v1/admin/payments/export')->assertForbidden();
        $this->asAdmin($admin);
        $csv = $this->get('/api/v1/admin/payments/export?status=paid')->assertOk()->streamedContent();
        $this->assertStringContainsString($paid->uuid, $csv);
        $this->assertStringNotContainsString($failed->uuid, $csv);
        $this->assertStringNotContainsString('asha.verma@example.test', $csv);
        $this->assertTrue(AdminAuditLog::query()->where('action', 'payments.exported')->exists());

        // An advocate never reaches the admin API.
        $this->withHeaders($this->bearer($paidBy))->getJson('/api/v1/admin/payments')->assertForbidden();
    }

    public function test_coupons_are_created_edited_switched_and_their_usage_is_reported(): void
    {
        $plan = $this->billingPlan(['price_minor' => 50000]);
        $this->asAdmin($this->adminWith(['coupons.view']));
        $this->postJson('/api/v1/admin/coupons', ['code' => 'LAUNCH10', 'name' => 'Launch', 'type' => 'percent', 'value' => 10])->assertForbidden();

        $this->asAdmin($this->adminWith(['coupons.view', 'coupons.edit']));
        $this->postJson('/api/v1/admin/coupons', ['code' => 'BAD', 'name' => 'Bad', 'type' => 'percent', 'value' => 150])
            ->assertStatus(422)->assertJsonValidationErrors(['value']);
        $this->postJson('/api/v1/admin/coupons', ['code' => 'DATES', 'name' => 'Dates', 'type' => 'fixed', 'value' => 100,
            'starts_at' => '2026-12-20', 'ends_at' => '2026-12-10'])->assertStatus(422)->assertJsonValidationErrors(['ends_at']);
        $uuid = $this->postJson('/api/v1/admin/coupons', [
            'code' => 'launch10', 'name' => 'Launch', 'type' => 'percent', 'value' => 10, 'plans' => [$plan->uuid],
            'purchase_type' => 'first_purchase', 'max_redemptions' => 5, 'max_per_user' => 1,
        ])->assertCreated()->assertJsonPath('data.code', 'LAUNCH10')->assertJsonPath('data.plans', [$plan->code])->json('data.uuid');
        $this->postJson('/api/v1/admin/coupons', ['code' => 'LAUNCH10', 'name' => 'Again', 'type' => 'percent', 'value' => 5])
            ->assertStatus(422)->assertJsonValidationErrors(['code']);

        $this->patchJson("/api/v1/admin/coupons/{$uuid}", ['code' => 'OTHER'])->assertStatus(422)->assertJsonValidationErrors(['code']);
        $this->patchJson("/api/v1/admin/coupons/{$uuid}", ['value' => 20])->assertOk()->assertJsonPath('data.value', 20);
        $this->assertTrue(AdminAuditLog::query()->where('action', 'coupons.updated')->exists());

        // An advocate uses it; the admin sees the use and the totals.
        $advocate = $this->practiceOwner();
        $this->startCheckout($advocate, $plan, ['coupon' => 'LAUNCH10'])->assertCreated();
        $this->asAdmin($this->adminWith(['coupons.view', 'coupons.edit']));
        $this->getJson("/api/v1/admin/coupons/{$uuid}")->assertOk()->assertJsonPath('data.usage.reserved', 1);
        $this->getJson("/api/v1/admin/coupons/{$uuid}/redemptions")->assertOk()->assertJsonPath('data.items.0.status', 'reserved')
            ->assertJsonPath('data.items.0.discount_minor', 10000);
        $this->getJson('/api/v1/admin/coupons/usage')->assertOk()->assertJsonPath('data.coupons.total', 1);
        $this->getJson('/api/v1/admin/coupons?search=LAUNCH')->assertOk()->assertJsonCount(1, 'data.items');

        // Switched off: refused at checkout. Coupons are never deleted.
        $this->postJson("/api/v1/admin/coupons/{$uuid}/status", ['active' => false])->assertOk()->assertJsonPath('data.is_active', false);
        $this->deleteJson("/api/v1/admin/coupons/{$uuid}")->assertStatus(405);
        $this->startCheckout($this->practiceOwner(), $plan, ['coupon' => 'LAUNCH10'])->assertStatus(422)->assertJsonPath('code', 'coupon_invalid');
        $this->assertSame(1, Coupon::query()->count());
    }
}
