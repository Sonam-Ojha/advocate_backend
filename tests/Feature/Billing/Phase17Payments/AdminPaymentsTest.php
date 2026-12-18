<?php

namespace Tests\Feature\Billing\Phase17Payments;

use App\Models\AdminAuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\BillingTestHelpers;
use Tests\Support\HearingTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 17 §15 / D10: admin transactions (filters, masked contacts, export). */
class AdminPaymentsTest extends TestCase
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
}
