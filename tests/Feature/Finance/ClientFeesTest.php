<?php

namespace Tests\Feature\Finance;

use App\Enums\CaseActivityType;
use App\Enums\FeeStatus;
use App\Enums\NotificationChannel;
use App\Models\CaseActivity;
use App\Models\ClientFee;
use App\Models\ClientPayment;
use App\Models\FinanceAudit;
use App\Models\NotificationDelivery;
use App\Services\Finance\FeeMath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\AuthTestHelpers;
use Tests\Support\BillingTestHelpers;
use Tests\Support\HearingTestHelpers;
use Tests\Support\NetworkFinanceTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/**
 * Phase 13: client fees — amounts, invoice numbers, partial and advance
 * payments, statuses, receipts, voiding, duplicates and reminders.
 */
class ClientFeesTest extends TestCase
{
    use AuthTestHelpers, BillingTestHelpers, HearingTestHelpers, NetworkFinanceTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        $this->freezeNow('2026-12-10 10:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_fee_math_is_exact_in_minor_units(): void
    {
        $math = new FeeMath;

        $this->assertSame(250000, $math->lineAmount(250, 100000));       // 2.5 × ₹1,000.00
        $this->assertSame(33333, $math->lineAmount(33, 101010));         // 0.33 × ₹1,010.10 = 333.333 → 333.33
        $this->assertSame(18, $math->tax(100, 1800));                     // 18% of ₹1.00
        $this->assertSame(1, $math->tax(5, 1000));                        // 0.5 paise rounds up
        $this->assertSame(250, $math->hundredths('2.5'));
        $this->assertSame(100, $math->hundredths(1));
        $this->assertNull($math->hundredths('1.234'));
        $this->assertNull($math->hundredths('abc'));

        $totals = $math->totals([['quantity_hundredths' => 300, 'rate_minor' => 500000], ['quantity_hundredths' => 100, 'rate_minor' => 99999]], 99999, 1800);
        $this->assertSame(1599999, $totals['subtotal_minor']);
        $this->assertSame(270000, $totals['tax_minor']);                  // 18% of ₹15,000.00
        $this->assertSame(1770000, $totals['total_minor']);
    }

    public function test_a_fee_is_created_as_a_draft_then_issued_with_the_next_number(): void
    {
        $advocate = $this->practiceOwner();
        $client = $this->clientOf($advocate, ['name' => 'Suresh Kumar']);
        $case = $this->caseOf($advocate, [$client], ['title' => 'Kumar v. State']);

        $response = $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/finance/fees', [
            'client' => $client->uuid,
            'case' => $case->uuid,
            'title' => 'Bail application',
            'fee_type' => 'per_hearing',
            'items' => [
                ['description' => 'Appearance', 'quantity' => 3, 'rate_minor' => 500000],
                ['description' => 'Drafting', 'rate_minor' => 250000],
            ],
            'discount_minor' => 50000,
            'tax_percent' => 18,
            'private_notes' => 'Agreed in chamber on 1 December',
        ])->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.number', null)
            ->assertJsonPath('data.payment_status', null)
            ->assertJsonPath('data.subtotal_minor', 1750000)
            ->assertJsonPath('data.tax_minor', 306000)
            ->assertJsonPath('data.total_minor', 2006000)
            ->assertJsonPath('data.balance_minor', 0)
            ->assertJsonPath('data.items.0.amount_minor', 1500000)
            ->assertJsonPath('data.can.issue', true)
            ->assertJsonPath('data.can.record_payment', false);
        $uuid = $response->json('data.uuid');

        // A draft takes no number and cannot be paid.
        $this->pay($advocate, ['fee' => $uuid, 'amount_minor' => 1000])->assertStatus(409)->assertJsonPath('code', 'fee_not_issued');

        $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/finance/fees/{$uuid}/issue")->assertOk()
            ->assertJsonPath('data.status', 'issued')
            ->assertJsonPath('data.number', 'INV-2026-0001')
            ->assertJsonPath('data.issue_date', '2026-12-10')
            ->assertJsonPath('data.due_date', '2026-12-25')
            ->assertJsonPath('data.payment_status', 'unpaid')
            ->assertJsonPath('data.balance_minor', 2006000);
        $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/finance/fees/{$uuid}/issue")->assertStatus(409)->assertJsonPath('code', 'fee_not_draft');

        $this->assertSame('INV-2026-0002', ClientFee::query()->where('uuid', $this->fee($advocate, $client))->value('number'));
        // The case timeline records the invoice for the advocate, not for the client.
        $activity = CaseActivity::query()->where('case_id', $case->id)->where('type', CaseActivityType::FeeRecorded->value)->sole();
        $this->assertFalse((bool) $activity->client_visible);
        $this->assertSame(['fee_created', 'fee_issued', 'fee_created', 'fee_issued'],
            FinanceAudit::query()->orderBy('id')->pluck('type')->map(fn ($type) => $type->value)->all());
    }

    public function test_validation_of_amounts_clients_and_cases(): void
    {
        $advocate = $this->practiceOwner();
        $client = $this->clientOf($advocate);
        $otherClient = $this->clientOf($advocate);
        $case = $this->caseOf($advocate, [$otherClient]);
        $post = fn (array $data) => $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/finance/fees', [
            'client' => $client->uuid, 'title' => 'Fee', 'fee_type' => 'fixed', 'items' => [['description' => 'Work', 'rate_minor' => 100000]], ...$data,
        ]);

        $post(['items' => []])->assertStatus(422)->assertJsonValidationErrors('items');
        $post(['items' => [['description' => 'Work', 'rate_minor' => -5]]])->assertStatus(422);
        $post(['items' => [['description' => 'Work', 'rate_minor' => 100000, 'quantity' => 0]]])->assertStatus(422);
        $post(['items' => [['description' => 'Work', 'rate_minor' => 100000, 'quantity' => 1.234]]])->assertStatus(422);
        // A draft may still be empty; an invoice cannot be issued for nothing, and nothing is saved when it is refused.
        $post(['items' => [['description' => 'Work', 'rate_minor' => 0]], 'issue' => true])->assertStatus(422)->assertJsonValidationErrors('items');
        $post(['discount_minor' => 100001])->assertStatus(422)->assertJsonValidationErrors('discount_minor');
        $post(['tax_percent' => 101])->assertStatus(422);
        $post(['fee_type' => 'gift'])->assertStatus(422);
        $post(['case' => $case->uuid])->assertStatus(422)->assertJsonValidationErrors('case');
        $post(['client' => (string) Str::uuid()])->assertNotFound();
        $this->assertSame(0, ClientFee::query()->count());
    }

    public function test_custom_invoice_numbers_and_numbering_settings(): void
    {
        $advocate = $this->practiceOwner();
        $client = $this->clientOf($advocate);
        $headers = fn () => $this->bearer($advocate);

        $this->withHeaders($headers())->getJson('/api/v1/finance/settings')->assertOk()
            ->assertJsonPath('data.next_invoice_preview', 'INV-2026-0001')->assertJsonPath('data.default_due_days', 15);

        $this->withHeaders($headers())->putJson('/api/v1/finance/settings', [
            'invoice_prefix' => 'AV/FEE', 'invoice_next_number' => 41, 'number_padding' => 3, 'number_with_year' => false, 'default_due_days' => 7,
        ])->assertOk()->assertJsonPath('data.next_invoice_preview', 'AV/FEE-041');
        $this->withHeaders($headers())->putJson('/api/v1/finance/settings', ['invoice_prefix' => 'bad prefix!'])->assertStatus(422);

        $first = $this->fee($advocate, $client);
        $this->assertSame('AV/FEE-041', ClientFee::query()->where('uuid', $first)->value('number'));
        $this->withHeaders($headers())->getJson("/api/v1/finance/fees/{$first}")->assertJsonPath('data.due_date', '2026-12-17');

        // A number of the advocate's own choosing; the same number cannot be used twice in a practice.
        $custom = $this->fee($advocate, $client, ['number' => 'RETAINER-2026/A']);
        $this->assertSame('RETAINER-2026/A', ClientFee::query()->where('uuid', $custom)->value('number'));
        $this->withHeaders($headers())->postJson('/api/v1/finance/fees', [
            'client' => $client->uuid, 'title' => 'Fee', 'fee_type' => 'fixed', 'items' => [['description' => 'Work', 'rate_minor' => 100]],
            'issue' => true, 'number' => 'RETAINER-2026/A',
        ])->assertStatus(422)->assertJsonValidationErrors('number');
        $this->assertSame(2, ClientFee::query()->count());

        // The counter skips a number that was already used by hand.
        $this->fee($advocate, $client, ['number' => 'AV/FEE-042']);
        $this->assertSame('AV/FEE-043', ClientFee::query()->where('uuid', $this->fee($advocate, $client))->value('number'));
        // Another practice may use the same number.
        $other = $this->practiceOwner();
        $this->fee($other, $this->clientOf($other), ['number' => 'RETAINER-2026/A']);
    }

    public function test_partial_payments_statuses_receipts_and_payment_history(): void
    {
        $advocate = $this->practiceOwner();
        [$client, $clientUser] = $this->portalClient($advocate);
        $uuid = $this->fee($advocate, $client, ['items' => [['description' => 'Fee', 'rate_minor' => 1000000]], 'due_date' => '2026-12-20']);
        $show = fn () => $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/finance/fees/{$uuid}")->assertOk();

        $show()->assertJsonPath('data.payment_status', 'unpaid');
        $first = $this->pay($advocate, ['fee' => $uuid, 'amount_minor' => 400000, 'method' => 'cash'])->assertCreated()
            ->assertJsonPath('data.receipt_number', 'RCT-2026-0001')
            ->assertJsonPath('data.allocated_minor', 400000)
            ->assertJsonPath('data.unallocated_minor', 0)
            ->assertJsonPath('data.is_advance', false)
            ->assertJsonPath('data.allocations.0.number', 'INV-2026-0001')->json('data.uuid');
        $show()->assertJsonPath('data.payment_status', 'partially_paid')->assertJsonPath('data.paid_minor', 400000)
            ->assertJsonPath('data.balance_minor', 600000)->assertJsonPath('data.payments.0.receipt_number', 'RCT-2026-0001');

        $this->pay($advocate, ['fee' => $uuid, 'amount_minor' => 600000, 'reference' => 'UPI-778899'])->assertCreated()
            ->assertJsonPath('data.receipt_number', 'RCT-2026-0002');
        $show()->assertJsonPath('data.payment_status', 'paid')->assertJsonPath('data.balance_minor', 0)
            ->assertJsonCount(2, 'data.payments')->assertJsonPath('data.can.record_payment', false);

        // The client was told about the invoice and each payment (in-app).
        $kinds = NotificationDelivery::query()->where('user_id', $clientUser->id)->where('channel', NotificationChannel::InApp->value)->pluck('kind')->all();
        $this->assertSame(['fees.invoice_issued', 'fees.payment_received', 'fees.payment_received'], $kinds);

        $receipt = $this->withHeaders($this->bearer($advocate))->get("/api/v1/finance/payments/{$first}/receipt")->assertOk();
        $this->assertSame('application/pdf', $receipt->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', (string) $receipt->getContent());
        $this->assertStringContainsString('RCT-2026-0001', (string) $receipt->getContent());
        $invoice = $this->withHeaders($this->bearer($advocate))->get("/api/v1/finance/fees/{$uuid}/pdf")->assertOk();
        $this->assertStringContainsString('attachment; filename="invoice-INV-2026-0001.pdf"', (string) $invoice->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', (string) $invoice->headers->get('Cache-Control'));
        $this->assertStringContainsString('Balance due', (string) $invoice->getContent());

        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/finance/payments?method=cash')->assertOk()
            ->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.amount_minor', 400000);
    }

    public function test_overdue_status_and_the_list_filters(): void
    {
        $advocate = $this->practiceOwner();
        $client = $this->clientOf($advocate, ['name' => 'Suresh Kumar']);
        $overdue = $this->fee($advocate, $client, ['title' => 'Old matter', 'issue_date' => '2026-11-01', 'due_date' => '2026-11-15']);
        $dueToday = $this->fee($advocate, $client, ['title' => 'Due today', 'due_date' => '2026-12-10']);
        $paid = $this->fee($advocate, $client, ['title' => 'Paid matter']);
        $draft = $this->fee($advocate, $client, ['title' => 'Draft matter', 'issue' => false]);
        $this->pay($advocate, ['fee' => $paid, 'amount_minor' => 1000000])->assertCreated();
        $this->pay($advocate, ['fee' => $overdue, 'amount_minor' => 100000])->assertCreated();

        $titles = fn (string $query) => $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/finance/fees?'.$query)->assertOk()->json('data.items.*.title');

        $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/finance/fees/{$overdue}")->assertJsonPath('data.payment_status', 'overdue');
        // Due today is not overdue yet.
        $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/finance/fees/{$dueToday}")->assertJsonPath('data.payment_status', 'unpaid');
        $this->assertSame(['Old matter'], $titles('status=overdue'));
        $this->assertSame(['Due today'], $titles('status=unpaid'));
        $this->assertSame(['Paid matter'], $titles('status=paid'));
        $this->assertSame(['Draft matter'], $titles('status=draft'));
        $this->assertEqualsCanonicalizing(['Old matter', 'Due today'], $titles('status=owing'));
        $this->assertSame([], $titles('status=partially_paid'));
        $this->assertSame(['Old matter'], $titles('q=old'));
        $this->assertCount(4, $titles('q=suresh'));
        $this->assertSame(['Old matter'], $titles('from=2026-11-01&to=2026-11-30'));
        $this->assertCount(4, $titles('client='.$client->uuid));
        $this->assertNotNull($draft);
    }

    public function test_advance_payments_are_held_and_applied_to_a_later_invoice(): void
    {
        $advocate = $this->practiceOwner();
        $client = $this->clientOf($advocate);
        $other = $this->clientOf($advocate);

        // An advance: a payment with no invoice.
        $advance = $this->pay($advocate, ['client' => $client->uuid, 'amount_minor' => 700000])->assertCreated()
            ->assertJsonPath('data.is_advance', true)->assertJsonPath('data.unallocated_minor', 700000)->json('data.uuid');
        $this->pay($advocate, ['client' => $other->uuid, 'amount_minor' => 50000])->assertCreated();

        $uuid = $this->fee($advocate, $client, ['items' => [['description' => 'Fee', 'rate_minor' => 500000]]]);
        $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/finance/fees/{$uuid}")->assertOk()
            ->assertJsonPath('data.client_advance_minor', 700000)->assertJsonPath('data.can.apply_advance', true)->assertJsonPath('data.payment_status', 'unpaid');

        $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/finance/fees/{$uuid}/apply-advance", ['amount_minor' => 200000])->assertOk()
            ->assertJsonPath('data.paid_minor', 200000)->assertJsonPath('data.payment_status', 'partially_paid')->assertJsonPath('data.client_advance_minor', 500000);
        // Without an amount: as much as the invoice still needs, never more.
        $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/finance/fees/{$uuid}/apply-advance")->assertOk()
            ->assertJsonPath('data.paid_minor', 500000)->assertJsonPath('data.payment_status', 'paid')->assertJsonPath('data.client_advance_minor', 200000);
        $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/finance/payments/{$advance}")->assertOk()
            ->assertJsonPath('data.allocated_minor', 500000)->assertJsonPath('data.unallocated_minor', 200000)->assertJsonCount(2, 'data.allocations');

        // Another client's advance is never used; a client without one gets a clear answer.
        $second = $this->fee($advocate, $this->clientOf($advocate));
        $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/finance/fees/{$second}/apply-advance")->assertStatus(409)->assertJsonPath('code', 'no_advance');
        $this->assertSame(50000, ClientPayment::query()->where('client_id', $other->id)->sole()->unallocatedMinor());
    }

    public function test_an_overpayment_keeps_the_excess_as_an_advance(): void
    {
        $advocate = $this->practiceOwner();
        $client = $this->clientOf($advocate);
        $uuid = $this->fee($advocate, $client, ['items' => [['description' => 'Fee', 'rate_minor' => 300000]]]);

        $this->pay($advocate, ['fee' => $uuid, 'amount_minor' => 500000])->assertCreated()
            ->assertJsonPath('data.allocated_minor', 300000)->assertJsonPath('data.unallocated_minor', 200000);
        $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/finance/fees/{$uuid}")
            ->assertJsonPath('data.paid_minor', 300000)->assertJsonPath('data.payment_status', 'paid')->assertJsonPath('data.client_advance_minor', 200000);
    }

    public function test_the_same_payment_is_never_recorded_twice(): void
    {
        $advocate = $this->practiceOwner();
        $client = $this->clientOf($advocate);
        $uuid = $this->fee($advocate, $client);
        $requestId = (string) Str::uuid();
        $payload = ['request_id' => $requestId, 'fee' => $uuid, 'amount_minor' => 250000, 'method' => 'upi', 'paid_on' => '2026-12-10'];

        $first = $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/finance/payments', $payload)->assertCreated()->json('data.uuid');
        // A retry of the same request (double tap, lost response) returns the first payment.
        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/finance/payments', $payload)->assertOk()->assertJsonPath('data.uuid', $first);
        $this->assertSame(1, ClientPayment::query()->count());
        $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/finance/fees/{$uuid}")->assertJsonPath('data.paid_minor', 250000);

        // A new request that looks the same moments later must be confirmed.
        $this->pay($advocate, ['fee' => $uuid, 'amount_minor' => 250000, 'paid_on' => '2026-12-10'])->assertStatus(409)->assertJsonPath('code', 'payment_duplicate');
        $this->assertSame(1, ClientPayment::query()->count());
        $this->pay($advocate, ['fee' => $uuid, 'amount_minor' => 250000, 'paid_on' => '2026-12-10', 'confirm_duplicate' => true])->assertCreated();
        // Another amount, or the same one later, is an ordinary payment.
        $this->pay($advocate, ['fee' => $uuid, 'amount_minor' => 100000, 'paid_on' => '2026-12-10'])->assertCreated();
        $this->travel(5)->minutes();
        $this->pay($advocate, ['fee' => $uuid, 'amount_minor' => 250000, 'paid_on' => '2026-12-10'])->assertCreated();
        $this->assertSame(4, ClientPayment::query()->count());

        $this->pay($advocate, ['fee' => $uuid, 'amount_minor' => 0])->assertStatus(422);
        $this->pay($advocate, ['fee' => $uuid, 'amount_minor' => 100, 'paid_on' => '2026-12-11'])->assertStatus(422)->assertJsonValidationErrors('paid_on');
        $this->pay($advocate, ['fee' => $uuid, 'amount_minor' => 100, 'request_id' => 'not-a-uuid'])->assertStatus(422);
        $this->pay($advocate, ['amount_minor' => 100])->assertStatus(422)->assertJsonValidationErrors('client');
    }

    public function test_voiding_a_payment_restores_the_balance_and_keeps_the_record(): void
    {
        $advocate = $this->practiceOwner();
        $client = $this->clientOf($advocate);
        $uuid = $this->fee($advocate, $client, ['items' => [['description' => 'Fee', 'rate_minor' => 400000]]]);
        $payment = $this->pay($advocate, ['fee' => $uuid, 'amount_minor' => 400000])->assertCreated()->json('data.uuid');

        $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/finance/payments/{$payment}/void", [])->assertStatus(422);
        $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/finance/payments/{$payment}/void", ['reason' => 'Cheque returned unpaid'])->assertOk()
            ->assertJsonPath('data.voided.reason', 'Cheque returned unpaid')->assertJsonPath('data.allocated_minor', 0);
        $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/finance/payments/{$payment}/void", ['reason' => 'Again'])->assertStatus(409)->assertJsonPath('code', 'payment_voided');

        $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/finance/fees/{$uuid}")->assertOk()
            ->assertJsonPath('data.paid_minor', 0)->assertJsonPath('data.payment_status', 'unpaid')->assertJsonPath('data.payments', [])
            ->assertJsonPath('data.client_advance_minor', 0);
        // Nothing is deleted: the receipt stays, marked void, and the audit shows both steps.
        $this->assertSame(1, ClientPayment::query()->count());
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/finance/payments?kind=voided')->assertOk()->assertJsonCount(1, 'data.items');
        $this->assertStringContainsString('VOID', (string) $this->withHeaders($this->bearer($advocate))->get("/api/v1/finance/payments/{$payment}/receipt")->getContent());
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/finance/audit')->assertOk()
            ->assertJsonPath('data.items.0.type', 'payment_voided')->assertJsonPath('data.items.1.type', 'payment_recorded');
        // The receipt number is not given out again.
        $this->pay($advocate, ['fee' => $uuid, 'amount_minor' => 100000])->assertCreated()->assertJsonPath('data.receipt_number', 'RCT-2026-0002');
    }

    public function test_editing_cancelling_and_deleting_follow_the_state_of_the_fee(): void
    {
        $advocate = $this->practiceOwner();
        $client = $this->clientOf($advocate);
        $headers = fn () => $this->bearer($advocate);
        $draft = $this->fee($advocate, $client, ['issue' => false]);
        $issued = $this->fee($advocate, $client, ['items' => [['description' => 'Fee', 'rate_minor' => 500000]]]);

        // Only a draft can be deleted.
        $this->withHeaders($headers())->deleteJson("/api/v1/finance/fees/{$issued}")->assertStatus(409)->assertJsonPath('code', 'fee_not_draft');
        $this->withHeaders($headers())->deleteJson("/api/v1/finance/fees/{$draft}")->assertOk();
        $this->withHeaders($headers())->getJson("/api/v1/finance/fees/{$draft}")->assertNotFound();

        // An issued invoice can be corrected, but never below what was already received.
        $this->pay($advocate, ['fee' => $issued, 'amount_minor' => 300000])->assertCreated();
        $this->withHeaders($headers())->patchJson("/api/v1/finance/fees/{$issued}", ['items' => [['description' => 'Fee', 'rate_minor' => 200000]]])
            ->assertStatus(422)->assertJsonValidationErrors('items');
        $this->withHeaders($headers())->patchJson("/api/v1/finance/fees/{$issued}", ['items' => [['description' => 'Fee (revised)', 'rate_minor' => 350000]], 'due_date' => '2027-01-15'])
            ->assertOk()->assertJsonPath('data.total_minor', 350000)->assertJsonPath('data.balance_minor', 50000)->assertJsonPath('data.number', 'INV-2026-0001');

        // An invoice with payments cannot be cancelled until they are voided.
        $this->withHeaders($headers())->postJson("/api/v1/finance/fees/{$issued}/cancel", ['reason' => 'Raised by mistake'])
            ->assertStatus(409)->assertJsonPath('code', 'fee_has_payments');
        $unpaid = $this->fee($advocate, $client);
        $this->withHeaders($headers())->postJson("/api/v1/finance/fees/{$unpaid}/cancel", [])->assertStatus(422);
        $this->withHeaders($headers())->postJson("/api/v1/finance/fees/{$unpaid}/cancel", ['reason' => 'Raised by mistake'])->assertOk()
            ->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.balance_minor', 0)->assertJsonPath('data.payment_status', null);
        $this->withHeaders($headers())->patchJson("/api/v1/finance/fees/{$unpaid}", ['title' => 'Changed'])->assertStatus(409)->assertJsonPath('code', 'fee_cancelled');
        $this->pay($advocate, ['fee' => $unpaid, 'amount_minor' => 1000])->assertStatus(409)->assertJsonPath('code', 'fee_not_issued');
        $this->assertSame(FeeStatus::Cancelled, ClientFee::query()->where('uuid', $unpaid)->sole()->status);
    }

    public function test_manual_and_scheduled_fee_reminders_are_sent_once(): void
    {
        $advocate = $this->practiceOwner(['name' => 'Asha Verma']);
        [$client, $clientUser] = $this->portalClient($advocate);
        $noPortal = $this->clientOf($advocate);
        $due = $this->fee($advocate, $client, ['title' => 'Due in three days', 'due_date' => '2026-12-13']);
        $late = $this->fee($advocate, $client, ['title' => 'One day late', 'issue_date' => '2026-12-01', 'due_date' => '2026-12-09']);
        $far = $this->fee($advocate, $client, ['title' => 'Due later', 'due_date' => '2026-12-30']);
        $unreachable = $this->fee($advocate, $noPortal, ['due_date' => '2026-12-13']);
        $count = fn ($user, string $kind) => NotificationDelivery::query()->where('user_id', $user->id)
            ->where('channel', NotificationChannel::InApp->value)->where('kind', $kind)->count();

        $this->artisan('legalworkspace:send-fee-reminders')->assertSuccessful();
        $this->assertSame(1, $count($clientUser, 'fees.reminder_due'));
        $this->assertSame(1, $count($clientUser, 'fees.reminder_overdue'));
        $this->assertSame(1, $count($advocate, 'fees.overdue_advocate'));
        // Running again on the same day sends nothing more.
        $this->artisan('legalworkspace:send-fee-reminders')->assertSuccessful();
        $this->assertSame(1, $count($clientUser, 'fees.reminder_due'));
        $this->assertSame(1, $count($clientUser, 'fees.reminder_overdue'));
        $this->assertSame(1, $count($advocate, 'fees.overdue_advocate'));

        // The advocate's own reminder: once a day per invoice, only to a client with a portal account.
        $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/finance/fees/{$far}/remind")->assertOk();
        $this->assertSame(2, $count($clientUser, 'fees.reminder_due'));
        $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/finance/fees/{$far}/remind")->assertStatus(409)->assertJsonPath('code', 'reminder_already_sent');
        $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/finance/fees/{$unreachable}/remind")->assertStatus(409)->assertJsonPath('code', 'client_no_portal');
        $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/finance/fees/{$unreachable}")->assertJsonPath('data.client_reachable', false);
        $this->pay($advocate, ['fee' => $due, 'amount_minor' => 1000000])->assertCreated();
        $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/finance/fees/{$due}/remind")->assertStatus(409)->assertJsonPath('code', 'nothing_due');

        // A practice that switched reminders off: the client hears nothing, the advocate still learns of an overdue invoice.
        $this->withHeaders($this->bearer($advocate))->putJson('/api/v1/finance/settings', ['reminders_enabled' => false])->assertOk();
        $this->travel(7)->days();
        $this->artisan('legalworkspace:send-fee-reminders')->assertSuccessful();
        $this->assertSame(1, $count($clientUser, 'fees.reminder_overdue'));
        $this->assertNotNull($late);
    }
}
