<?php

namespace Tests\Feature\Finance;

use App\Enums\MembershipRole;
use App\Enums\PlatformRole;
use App\Models\ClientFee;
use App\Models\ClientPayment;
use App\Models\FinanceEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\AuthTestHelpers;
use Tests\Support\BillingTestHelpers;
use Tests\Support\ChamberTestHelpers;
use Tests\Support\DocumentTestHelpers;
use Tests\Support\HearingTestHelpers;
use Tests\Support\NetworkFinanceTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/**
 * Phase 13: who may see and change money — isolation between advocates and
 * practices, chamber permissions, subscription rules, the feature switch,
 * the client portal and the dashboards.
 */
class FinanceAccessTest extends TestCase
{
    use AuthTestHelpers, BillingTestHelpers, ChamberTestHelpers, DocumentTestHelpers, HearingTestHelpers, NetworkFinanceTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        $this->setUpDocuments();
        $this->freezeNow('2026-12-10 10:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_an_advocate_never_reaches_another_advocates_financial_records(): void
    {
        $asha = $this->practiceOwner();
        $ravi = $this->practiceOwner();
        $client = $this->clientOf($asha, ['name' => 'Confidential Client']);
        $fee = $this->fee($asha, $client, ['title' => 'Confidential retainer']);
        $payment = $this->pay($asha, ['fee' => $fee, 'amount_minor' => 123400])->assertCreated()->json('data.uuid');
        $entry = $this->entry($asha, ['description' => 'Confidential expense'])->assertCreated()->json('data.uuid');
        $file = $this->withHeaders($this->bearer($asha))->post("/api/v1/finance/entries/{$entry}/files", ['file' => $this->pdfFile('bill.pdf')], ['Accept' => 'application/json'])
            ->assertCreated()->json('data.uuid');
        $category = $this->withHeaders($this->bearer($asha))->postJson('/api/v1/finance/categories', ['direction' => 'expense', 'name' => 'Private category'])->json('data.uuid');

        // Every list of the other advocate is empty and every figure is zero.
        foreach (['fees', 'payments', 'entries', 'audit'] as $list) {
            $this->withHeaders($this->bearer($ravi))->getJson("/api/v1/finance/{$list}")->assertOk()->assertJsonPath('data.items', []);
        }
        $this->withHeaders($this->bearer($ravi))->getJson('/api/v1/finance/categories')->assertOk()->assertJsonPath('data.custom', []);
        $body = $this->withHeaders($this->bearer($ravi))->getJson('/api/v1/finance/dashboard')->assertOk()
            ->assertJsonPath('data.summary.income_minor', 0)->assertJsonPath('data.summary.expense_minor', 0)
            ->assertJsonPath('data.outstanding.outstanding_minor', 0)->assertJsonPath('data.recent', [])->assertJsonPath('data.cases', [])->getContent();
        $this->assertStringNotContainsString('Confidential', $body);
        $this->withHeaders($this->bearer($ravi))->getJson('/api/v1/finance/outstanding')->assertOk()->assertJsonPath('data.clients', []);
        $xlsx = $this->withHeaders($this->bearer($ravi))->get('/api/v1/finance/export?format=xlsx')->assertOk()->getContent();
        $this->assertStringNotContainsString('Confidential', (string) $xlsx);

        // Every record addressed directly is "not found", for reading and for changing.
        $gets = ["fees/{$fee}", "fees/{$fee}/pdf", "payments/{$payment}", "payments/{$payment}/receipt", "entries/{$entry}", "entries/{$entry}/files/{$file}"];
        foreach ($gets as $path) {
            $this->withHeaders($this->bearer($ravi))->getJson("/api/v1/finance/{$path}")->assertNotFound();
        }
        $this->withHeaders($this->bearer($ravi))->patchJson("/api/v1/finance/fees/{$fee}", ['title' => 'Taken over'])->assertNotFound();
        $this->withHeaders($this->bearer($ravi))->postJson("/api/v1/finance/fees/{$fee}/cancel", ['reason' => 'Malicious'])->assertNotFound();
        $this->withHeaders($this->bearer($ravi))->postJson("/api/v1/finance/fees/{$fee}/remind")->assertNotFound();
        $this->withHeaders($this->bearer($ravi))->postJson("/api/v1/finance/payments/{$payment}/void", ['reason' => 'Malicious'])->assertNotFound();
        $this->withHeaders($this->bearer($ravi))->patchJson("/api/v1/finance/entries/{$entry}", ['amount_minor' => 1])->assertNotFound();
        $this->withHeaders($this->bearer($ravi))->deleteJson("/api/v1/finance/entries/{$entry}")->assertNotFound();
        $this->withHeaders($this->bearer($ravi))->deleteJson("/api/v1/finance/categories/{$category}")->assertNotFound();
        // Nor can another advocate's client, case or invoice be used in one's own records.
        $this->pay($ravi, ['fee' => $fee, 'amount_minor' => 100])->assertNotFound();
        $this->pay($ravi, ['client' => $client->uuid, 'amount_minor' => 100])->assertNotFound();
        $this->withHeaders($this->bearer($ravi))->postJson('/api/v1/finance/fees', [
            'client' => $client->uuid, 'title' => 'Fee', 'fee_type' => 'fixed', 'items' => [['description' => 'Work', 'rate_minor' => 100]],
        ])->assertNotFound();
        $this->entry($ravi, ['client' => $client->uuid])->assertNotFound();
        // Naming the other practice in X-Practice does not help either.
        $this->withHeaders($this->bearer($ravi) + ['X-Practice' => $this->practiceOf($asha)->uuid])->getJson('/api/v1/finance/fees')
            ->assertForbidden()->assertJsonPath('code', 'practice_unavailable');

        $this->assertSame('Confidential retainer', ClientFee::query()->sole()->title);
        $this->assertFalse(ClientPayment::query()->sole()->isVoided());
        $this->assertSame(1, FinanceEntry::query()->count());
    }

    public function test_members_of_a_practice_need_the_finance_permissions(): void
    {
        $owner = $this->practiceOwner();
        $chamber = $this->chamberOf($owner);
        $admin = $this->joinChamber($chamber, MembershipRole::Admin);
        $member = $this->joinChamber($chamber, MembershipRole::Advocate);
        $client = $this->chamberClient($chamber, $owner);
        $fee = (string) $this->withHeaders($this->inPractice($owner, $chamber))->postJson('/api/v1/finance/fees', [
            'client' => $client->uuid, 'title' => 'Chamber fee', 'fee_type' => 'fixed', 'items' => [['description' => 'Work', 'rate_minor' => 800000]], 'issue' => true,
        ])->assertCreated()->json('data.uuid');

        // The chamber's money is the chamber's: it is not in the owner's own practice.
        $this->withHeaders($this->bearer($owner))->getJson('/api/v1/finance/fees')->assertOk()->assertJsonPath('data.items', []);
        // Owners and admins have every permission.
        $this->withHeaders($this->inPractice($admin, $chamber))->getJson('/api/v1/finance/fees')->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.can_manage', true);

        // An ordinary member has neither permission by default: no figures at all.
        foreach (['dashboard', 'fees', "fees/{$fee}", 'payments', 'entries', 'report', 'outstanding', 'settings', 'audit', 'categories'] as $path) {
            $this->withHeaders($this->inPractice($member, $chamber))->getJson("/api/v1/finance/{$path}")
                ->assertForbidden()->assertJsonPath('code', 'permission_denied')->assertJsonPath('meta.permission', 'finances.view');
        }
        $this->withHeaders($this->inPractice($member, $chamber))->get('/api/v1/finance/export?format=pdf', ['Accept' => 'application/json'])->assertForbidden();
        $this->withHeaders($this->inPractice($member, $chamber))->get("/api/v1/finance/fees/{$fee}/pdf", ['Accept' => 'application/json'])->assertForbidden();

        // With "view" the member reads; changing still needs "manage".
        $this->withHeaders($this->inPractice($owner, $chamber))->patchJson("/api/v1/chambers/{$chamber->uuid}/members/{$member->uuid}", [
            'permissions' => ['cases.manage', 'finances.view'],
        ])->assertOk();
        $this->withHeaders($this->inPractice($member, $chamber))->getJson("/api/v1/finance/fees/{$fee}")->assertOk()
            ->assertJsonPath('data.can.record_payment', false)->assertJsonPath('data.can.edit', false);
        $this->withHeaders($this->inPractice($member, $chamber))->getJson('/api/v1/finance/dashboard')->assertOk()->assertJsonPath('data.can_manage', false);
        $payment = ['request_id' => (string) Str::uuid(), 'fee' => $fee, 'amount_minor' => 1000, 'method' => 'cash', 'paid_on' => '2026-12-10'];
        $this->withHeaders($this->inPractice($member, $chamber))->postJson('/api/v1/finance/payments', $payment)
            ->assertForbidden()->assertJsonPath('meta.permission', 'finances.manage');
        $this->withHeaders($this->inPractice($member, $chamber))->postJson('/api/v1/finance/entries', [
            'direction' => 'expense', 'category' => 'travel', 'entry_date' => '2026-12-10', 'amount_minor' => 100, 'description' => 'Taxi',
        ])->assertForbidden();
        $this->withHeaders($this->inPractice($member, $chamber))->putJson('/api/v1/finance/settings', ['default_due_days' => 1])->assertForbidden();
        $this->withHeaders($this->inPractice($member, $chamber))->deleteJson("/api/v1/finance/fees/{$fee}")->assertForbidden();

        // "Manage" without "view" is not enough; both together are.
        $this->withHeaders($this->inPractice($owner, $chamber))->patchJson("/api/v1/chambers/{$chamber->uuid}/members/{$member->uuid}", [
            'permissions' => ['finances.manage'],
        ])->assertOk();
        $this->withHeaders($this->inPractice($member, $chamber))->postJson('/api/v1/finance/payments', $payment)->assertForbidden();
        $this->withHeaders($this->inPractice($owner, $chamber))->patchJson("/api/v1/chambers/{$chamber->uuid}/members/{$member->uuid}", [
            'permissions' => ['finances.view', 'finances.manage'],
        ])->assertOk();
        $this->withHeaders($this->inPractice($member, $chamber))->postJson('/api/v1/finance/payments', $payment)->assertCreated();

        // Someone who is not in the chamber at all.
        $stranger = $this->practiceOwner();
        $this->withHeaders($this->bearer($stranger) + ['X-Practice' => $chamber->uuid])->getJson('/api/v1/finance/fees')->assertForbidden();
    }

    public function test_finance_is_for_advocates_only_and_can_be_switched_off(): void
    {
        $advocate = $this->practiceOwner();
        $client = $this->makeUser(PlatformRole::Client);
        $admin = $this->superAdmin();

        $this->getJson('/api/v1/finance/dashboard')->assertUnauthorized();
        $this->withHeaders($this->bearer($client))->getJson('/api/v1/finance/dashboard')->assertForbidden();
        $this->withHeaders($this->bearer($client))->getJson('/api/v1/finance/fees')->assertForbidden();
        // The Super Admin has no practice data: client fees are not an admin API.
        $this->withHeaders($this->bearer($admin))->getJson('/api/v1/finance/fees')->assertForbidden();
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/my/fees')->assertForbidden();

        config(['legalworkspace.features.billing' => false]);
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/finance/dashboard')->assertNotFound()->assertJsonPath('code', 'feature_disabled');
        $this->withHeaders($this->bearer($client))->getJson('/api/v1/my/fees')->assertNotFound();
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/dashboard/advocate')->assertOk()
            ->assertJsonPath('data.widgets.fees.status', 'unavailable');
        $this->withHeaders($this->bearer($client))->getJson('/api/v1/dashboard/client')->assertOk()
            ->assertJsonPath('data.widgets.payments.status', 'unavailable');
        $this->artisan('legalworkspace:send-fee-reminders')->expectsOutputToContain('switched off')->assertSuccessful();
    }

    public function test_subscription_rules_apply_to_finance(): void
    {
        $this->enforceSubscriptions();
        $full = $this->practiceOwner();
        $basic = $this->practiceOwner();
        $this->subscribe($full);
        $this->subscribe($basic, $this->billingPlan(['features' => []]));

        // A plan without the finance feature: nothing can be written, reading stays possible.
        $this->withHeaders($this->bearer($basic))->getJson('/api/v1/finance/dashboard')->assertOk();
        $this->entry($basic)->assertStatus(402)->assertJsonPath('code', 'feature_not_in_plan')->assertJsonPath('meta.feature', 'finance');
        $this->withHeaders($this->bearer($basic))->putJson('/api/v1/finance/settings', ['default_due_days' => 5])->assertStatus(402);

        $client = $this->clientOf($full);
        $fee = $this->fee($full, $client);
        $this->pay($full, ['fee' => $fee, 'amount_minor' => 100000])->assertCreated();
        $this->entry($full)->assertCreated();

        // After the subscription and its grace period end: read-only. Records, PDFs and exports stay available.
        $this->travel(60)->days();
        $this->withHeaders($this->bearer($full))->getJson('/api/v1/finance/fees')->assertOk()->assertJsonCount(1, 'data.items');
        $this->withHeaders($this->bearer($full))->get("/api/v1/finance/fees/{$fee}/pdf")->assertOk();
        $this->withHeaders($this->bearer($full))->get('/api/v1/finance/export?format=xlsx&period=last_12_months')->assertOk();
        $this->pay($full, ['fee' => $fee, 'amount_minor' => 100000])->assertStatus(402)->assertJsonPath('code', 'subscription_read_only');
        $this->entry($full)->assertStatus(402)->assertJsonPath('code', 'subscription_read_only');
        $this->withHeaders($this->bearer($full))->deleteJson("/api/v1/finance/fees/{$fee}")->assertStatus(402);
        $this->assertSame(1, ClientPayment::query()->count());
    }

    public function test_complimentary_access_includes_finance_and_the_trial_does_too(): void
    {
        $this->enforceSubscriptions();
        $lifetime = $this->practiceOwner();
        $trial = $this->practiceOwner();
        $this->withHeaders($this->bearer($this->superAdmin()))->postJson("/api/v1/admin/billing/subscribers/{$lifetime->uuid}/complimentary", [
            'type' => 'lifetime', 'reason' => 'Founding member',
        ])->assertSuccessful();
        $this->trial($trial, now()->addDays(10));

        foreach ([$lifetime, $trial] as $advocate) {
            $fee = $this->fee($advocate, $this->clientOf($advocate));
            $this->pay($advocate, ['fee' => $fee, 'amount_minor' => 100000])->assertCreated();
            $this->entry($advocate)->assertCreated();
        }
        // Years later the lifetime advocate still has full access.
        $this->travel(800)->days();
        $this->entry($lifetime, ['entry_date' => now('Asia/Kolkata')->toDateString()])->assertCreated();
        $this->entry($trial, ['entry_date' => now('Asia/Kolkata')->toDateString()])->assertStatus(402)->assertJsonPath('code', 'subscription_read_only');
    }

    public function test_a_client_sees_only_their_own_issued_invoices_and_receipts(): void
    {
        $advocate = $this->practiceOwner(['name' => 'Asha Verma']);
        [$client, $clientUser] = $this->portalClient($advocate);
        [$otherClient, $otherUser] = $this->portalClient($advocate);
        $case = $this->caseOf($advocate, [$client], ['title' => 'Kumar v. State']);

        $fee = $this->fee($advocate, $client, [
            'title' => 'Bail application', 'items' => [['description' => 'Appearance', 'quantity' => 2, 'rate_minor' => 500000]],
            'due_date' => '2026-12-05', 'issue_date' => '2026-11-25', 'notes' => 'Payable by UPI', 'private_notes' => 'Client is slow to pay',
        ], $case);
        $payment = $this->pay($advocate, ['fee' => $fee, 'amount_minor' => 300000])->assertCreated()->json('data.uuid');
        $draft = $this->fee($advocate, $client, ['title' => 'Draft only', 'issue' => false]);
        $cancelled = $this->fee($advocate, $client, ['title' => 'Cancelled one']);
        $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/finance/fees/{$cancelled}/cancel", ['reason' => 'Mistake'])->assertOk();
        $voided = $this->pay($advocate, ['client' => $client->uuid, 'amount_minor' => 77700])->assertCreated()->json('data.uuid');
        $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/finance/payments/{$voided}/void", ['reason' => 'Mistake'])->assertOk();
        $others = $this->fee($advocate, $otherClient, ['title' => 'Someone else']);
        $othersPayment = $this->pay($advocate, ['fee' => $others, 'amount_minor' => 5000])->assertCreated()->json('data.uuid');

        $list = $this->withHeaders($this->bearer($clientUser))->getJson('/api/v1/my/fees')->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.title', 'Bail application')
            ->assertJsonPath('data.items.0.payment_status', 'overdue')
            ->assertJsonPath('data.items.0.balance_minor', 700000)
            ->assertJsonPath('data.items.0.advocate', 'Asha Verma')
            ->assertJsonPath('data.summary.billed_minor', 1000000)
            ->assertJsonPath('data.summary.paid_minor', 300000)
            ->assertJsonPath('data.summary.balance_minor', 700000)
            ->assertJsonPath('data.summary.overdue_minor', 700000);
        $this->assertStringNotContainsString('Draft only', (string) $list->getContent());

        $detail = $this->withHeaders($this->bearer($clientUser))->getJson("/api/v1/my/fees/{$fee}")->assertOk()
            ->assertJsonPath('data.notes', 'Payable by UPI')->assertJsonPath('data.items.0.quantity', 2)
            ->assertJsonPath('data.payments.0.amount_minor', 300000)->getContent();
        // Never the advocate's private note, nor internal ids.
        $this->assertStringNotContainsString('slow to pay', (string) $detail);
        $this->assertStringNotContainsString('private_notes', (string) $detail);
        $this->assertStringNotContainsString('"id":', (string) $detail);

        $pdf = $this->withHeaders($this->bearer($clientUser))->get("/api/v1/my/fees/{$fee}/pdf")->assertOk();
        $this->assertStringStartsWith('%PDF', (string) $pdf->getContent());
        $this->assertStringNotContainsString('slow to pay', (string) $pdf->getContent());
        $this->withHeaders($this->bearer($clientUser))->getJson('/api/v1/my/payments')->assertOk()
            ->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.invoices', ['INV-2026-0001']);
        $this->withHeaders($this->bearer($clientUser))->get("/api/v1/my/payments/{$payment}/receipt")->assertOk();

        // Drafts, cancelled invoices, voided receipts and other clients' records do not exist for this client.
        foreach ([$draft, $cancelled, $others] as $uuid) {
            $this->withHeaders($this->bearer($clientUser))->getJson("/api/v1/my/fees/{$uuid}")->assertNotFound();
            $this->withHeaders($this->bearer($clientUser))->get("/api/v1/my/fees/{$uuid}/pdf")->assertNotFound();
        }
        foreach ([$voided, $othersPayment] as $uuid) {
            $this->withHeaders($this->bearer($clientUser))->get("/api/v1/my/payments/{$uuid}/receipt")->assertNotFound();
        }
        $this->withHeaders($this->bearer($otherUser))->getJson("/api/v1/my/fees/{$fee}")->assertNotFound();
        // The client portal is read-only: a client cannot record or change anything.
        $this->withHeaders($this->bearer($clientUser))->postJson('/api/v1/finance/payments', [])->assertForbidden();
        $this->withHeaders($this->bearer($clientUser))->postJson("/api/v1/my/fees/{$fee}")->assertStatus(405);

        // An archived client record no longer shows anything.
        $client->forceFill(['archived_at' => now()])->save();
        $this->withHeaders($this->bearer($clientUser))->getJson('/api/v1/my/fees')->assertOk()->assertJsonPath('data.items', []);
    }

    public function test_dashboards_show_real_fee_figures(): void
    {
        $advocate = $this->practiceOwner();
        [$client, $clientUser] = $this->portalClient($advocate);
        $member = $this->practiceMember($advocate, MembershipRole::JuniorAdvocate);

        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/dashboard/advocate')->assertOk()
            ->assertJsonPath('data.widgets.fees.status', 'ready')
            ->assertJsonPath('data.widgets.fees.data.can_view', true)
            ->assertJsonPath('data.widgets.fees.data.outstanding_minor', 0);
        $this->withHeaders($this->bearer($clientUser))->getJson('/api/v1/dashboard/client')->assertOk()
            ->assertJsonPath('data.widgets.payments.status', 'ready')
            ->assertJsonPath('data.widgets.payments.data.balance_minor', 0);

        $fee = $this->fee($advocate, $client, ['items' => [['description' => 'Fee', 'rate_minor' => 900000]], 'due_date' => '2026-12-20']);
        $this->pay($advocate, ['fee' => $fee, 'amount_minor' => 400000])->assertCreated();
        $this->fee($advocate, $client, ['items' => [['description' => 'Fee', 'rate_minor' => 100000]], 'issue_date' => '2026-11-01', 'due_date' => '2026-11-10']);
        $this->entry($advocate, ['amount_minor' => 25000])->assertCreated();

        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/dashboard/advocate')->assertOk()
            ->assertJsonPath('data.widgets.fees.data.outstanding_minor', 600000)
            ->assertJsonPath('data.widgets.fees.data.unpaid_count', 2)
            ->assertJsonPath('data.widgets.fees.data.overdue_minor', 100000)
            ->assertJsonPath('data.widgets.fees.data.overdue_count', 1)
            ->assertJsonPath('data.widgets.fees.data.received_this_month_minor', 400000)
            ->assertJsonPath('data.widgets.fees.data.expense_this_month_minor', 25000)
            ->assertJsonPath('data.widgets.fees.data.currency', 'INR');
        $this->withHeaders($this->bearer($clientUser))->getJson('/api/v1/dashboard/client')->assertOk()
            ->assertJsonPath('data.widgets.payments.data.balance_minor', 600000)
            ->assertJsonPath('data.widgets.payments.data.overdue_minor', 100000)
            ->assertJsonPath('data.widgets.payments.data.owing_count', 2)
            ->assertJsonPath('data.widgets.payments.data.next_due_date', '2026-12-20');

        // A member without the finance permission gets the widget without any figure.
        $widget = $this->withHeaders($this->bearer($member))->getJson('/api/v1/dashboard/advocate')->assertOk()->json('data.widgets.fees');
        $this->assertSame(['status' => 'ready', 'module' => null, 'data' => ['can_view' => false]], $widget);
    }
}
