<?php

namespace Tests\Feature\Billing\Phase17Payments;

use App\Enums\BillingAuditType;
use App\Enums\ComplimentaryType;
use App\Models\AdminAuditLog;
use App\Models\BillingAudit;
use App\Models\Invoice;
use App\Models\NotificationDelivery;
use App\Models\User;
use App\Services\Billing\ComplimentaryAccessManager;
use App\Services\Billing\ExpiryReminders;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Billing\Phase17\Phase17BillingHelpers;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\BillingTestHelpers;
use Tests\Support\HearingTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 17 D11/D12: invoice / receipt wording, business and tax settings, renewal reminder settings and delivery. */
class InvoicesAndRemindersTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, BillingTestHelpers, HearingTestHelpers, Phase17BillingHelpers, Phase17PaymentsHelpers, PracticeTestHelpers, RefreshDatabase;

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

    /** @return list<string> renewal reminders only */
    private function kinds(User $user, string $channel = 'in_app'): array
    {
        return NotificationDelivery::query()->where('user_id', $user->id)->where('channel', $channel)
            ->where('category', 'subscription')
            ->whereIn('kind', ['subscription.expiring', 'subscription.trial_expiring', 'subscription.expires_today', 'subscription.expired_reminder'])
            ->orderBy('id')->pluck('kind')->all();
    }

    public function test_until_tax_invoices_are_ready_the_pdf_is_an_invoice_and_payment_receipt(): void
    {
        $advocate = $this->practiceOwner();
        $payment = $this->paidPayment($advocate, $this->billingPlan());
        $invoice = Invoice::query()->sole();
        $this->assertFalse($invoice->is_tax_invoice);
        $this->assertSame($payment->gateway_payment_id, $invoice->transaction_reference);

        $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/billing/invoices/{$invoice->uuid}")->assertOk()
            ->assertJsonPath('data.is_tax_invoice', false)->assertJsonPath('data.payment_status', 'paid')
            ->assertJsonPath('data.transaction_reference', $payment->gateway_payment_id);
        $pdf = $this->withHeaders($this->bearer($advocate))->get("/api/v1/billing/invoices/{$invoice->uuid}/download")->assertOk()->getContent();
        $this->assertStringContainsString('Invoice / payment receipt', $pdf);
        $this->assertStringContainsString('Not a GST tax invoice', $pdf);
        $this->assertStringContainsString((string) $payment->gateway_payment_id, $pdf);
        $this->assertStringNotContainsString('TAX INVOICE', $pdf);

        // Admin view of the same invoice; the export needs its own permission and a fresh re-authentication.
        $admin = $this->adminWith(['invoices.view', 'invoices.export']);
        $this->asAdmin($admin);
        $this->getJson('/api/v1/admin/invoices?search='.$invoice->number)->assertOk()->assertJsonPath('data.items.0.number', $invoice->number);
        $this->get("/api/v1/admin/invoices/{$invoice->uuid}/download")->assertOk();
        $csv = $this->get('/api/v1/admin/invoices/export')->assertOk()->streamedContent();
        $this->assertStringContainsString($invoice->number, $csv);
        $this->assertStringContainsString('invoice_receipt', $csv);
        $this->asAdmin($admin, reauth: false);
        $this->get('/api/v1/admin/invoices/export')->assertForbidden();
        $this->asAdmin($this->adminWith(['invoices.view']));
        $this->get('/api/v1/admin/invoices/export')->assertForbidden();
    }

    public function test_tax_settings_are_entered_by_the_owner_and_snapshotted_on_new_invoices(): void
    {
        $admin = $this->adminWith(['billing.view', 'billing.edit']);
        $this->asAdmin($admin);
        $this->getJson('/api/v1/admin/billing-settings/invoices')->assertOk()->assertJsonPath('data.tax_invoice_ready', false);

        $this->putJson('/api/v1/admin/billing-settings/invoices', ['tax_invoice_ready' => true, 'seller_name' => 'Test Seller'])
            ->assertStatus(422)->assertJsonPath('code', 'tax_details_missing');
        $this->putJson('/api/v1/admin/billing-settings/invoices', ['tax_invoice_ready' => false, 'seller_gstin' => 'NOT-A-GSTIN'])
            ->assertStatus(422)->assertJsonValidationErrors(['seller_gstin']);

        $this->asAdmin($admin, reauth: false);
        $this->putJson('/api/v1/admin/billing-settings/invoices', ['tax_invoice_ready' => false])->assertForbidden();
        $this->asAdmin($admin);
        $this->putJson('/api/v1/admin/billing-settings/invoices', [
            'tax_invoice_ready' => true, 'seller_name' => 'Test Seller Pvt Ltd', 'seller_address' => 'Somewhere', 'seller_state' => 'Delhi',
            'seller_gstin' => '07AAAAA0000A1Z5', 'tax_label' => 'GST', 'tax_percent' => 18, 'invoice_prefix' => 'LWX',
        ])->assertOk()->assertJsonPath('data.tax_invoice_ready', true)->assertJsonPath('data.invoice_prefix', 'LWX');
        $this->assertTrue(BillingAudit::query()->where('type', BillingAuditType::InvoiceSettingsUpdated)->exists());
        $this->assertTrue(AdminAuditLog::query()->where('action', 'billing.invoice_settings_updated')->exists());

        $advocate = $this->practiceOwner();
        $this->paidPayment($advocate, $this->billingPlan(['price_minor' => 100000]));
        $invoice = Invoice::query()->sole();
        $this->assertTrue($invoice->is_tax_invoice);
        $this->assertStringStartsWith('LWX-', $invoice->number);
        $this->assertSame('07AAAAA0000A1Z5', $invoice->seller_snapshot['gstin'] ?? $invoice->seller_snapshot['tax_id'] ?? null);
        $this->assertSame(18000, $invoice->tax_minor);
        $pdf = $this->withHeaders($this->bearer($advocate))->get("/api/v1/billing/invoices/{$invoice->uuid}/download")->getContent();
        $this->assertStringContainsString('TAX INVOICE', $pdf);
        $this->assertStringNotContainsString('Not a GST tax invoice', $pdf);
    }

    public function test_reminder_settings_keep_in_app_always_on_and_need_reauthentication(): void
    {
        $admin = $this->adminWith(['billing.view', 'billing.edit']);
        $this->asAdmin($admin);
        $this->getJson('/api/v1/admin/billing-settings/reminders')->assertOk()
            ->assertJsonPath('data.reminder_days', [7, 3, 1])->assertJsonPath('data.after_expiry_days', [1, 7]);

        $this->putJson('/api/v1/admin/billing-settings/reminders', ['reminder_days' => [1, 30, 0], 'after_expiry_days' => [7, 1], 'reminder_channels' => ['fax']])
            ->assertStatus(422)->assertJsonValidationErrors(['reminder_channels.0']);
        $this->putJson('/api/v1/admin/billing-settings/reminders', ['reminder_days' => [1, 30, 0], 'after_expiry_days' => [7, 1], 'reminder_channels' => ['email']])
            ->assertOk()->assertJsonPath('data.reminder_days', [30, 1, 0])->assertJsonPath('data.after_expiry_days', [1, 7])
            ->assertJsonPath('data.reminder_channels', ['in_app', 'email']);

        $this->asAdmin($this->adminWith(['billing.view']));
        $this->putJson('/api/v1/admin/billing-settings/reminders', ['reminder_days' => [1], 'after_expiry_days' => [], 'reminder_channels' => []])->assertForbidden();
    }

    public function test_reminders_are_sent_once_on_the_configured_days_including_the_expiry_day_and_after_expiry(): void
    {
        $this->billingSettings(['reminder_days' => [3, 0], 'after_expiry_days' => [1], 'reminder_channels' => ['email']]);
        $advocate = $this->practiceOwner();
        $this->activatePlan($advocate, $this->billingPlan(), now()->addDays(3));
        $reminders = app(ExpiryReminders::class);

        $reminders->run();
        $reminders->run();
        $this->assertSame(['subscription.expiring'], $this->kinds($advocate));
        // The admin's channel choice is used (still filtered by preferences and drivers).
        $this->assertSame(['subscription.expiring'], $this->kinds($advocate, 'email'));

        Carbon::setTestNow(now()->addDays(3)->subHour()); // 09:00 on the expiry day, practice time
        $reminders->run();
        $reminders->run();
        $this->assertSame(['subscription.expiring', 'subscription.expires_today'], $this->kinds($advocate));

        Carbon::setTestNow(now()->addDay()->addHours(2));
        $reminders->run();
        $reminders->run();
        $kinds = $this->kinds($advocate);
        $this->assertContains('subscription.expired_reminder', $kinds);
        $this->assertSame(1, count(array_filter($kinds, fn ($k) => $k === 'subscription.expired_reminder')));
    }

    public function test_no_reminders_for_lifetime_complimentary_access_or_during_free_launch(): void
    {
        $this->billingSettings(['reminder_days' => [3]]);
        $lifetime = $this->practiceOwner();
        $this->activatePlan($lifetime, $this->billingPlan(), now()->addDays(3));
        app(ComplimentaryAccessManager::class)->grant($lifetime, ComplimentaryType::Lifetime, null, 'Founding advocate', $this->superAdmin());
        $regular = $this->practiceOwner();
        $this->activatePlan($regular, $this->billingPlan(), now()->addDays(3));

        $this->billingSettings(['free_launch_enabled' => true]);
        app(ExpiryReminders::class)->run();
        $this->assertSame([], $this->kinds($regular));

        $this->billingSettings(['free_launch_enabled' => false]);
        app(ExpiryReminders::class)->run();
        $this->assertSame(['subscription.expiring'], $this->kinds($regular));
        $this->assertSame([], array_values(array_filter($this->kinds($lifetime), fn ($k) => in_array($k, ['subscription.expiring', 'subscription.expires_today'], true))));
    }
}
