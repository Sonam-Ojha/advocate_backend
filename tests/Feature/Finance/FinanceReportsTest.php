<?php

namespace Tests\Feature\Finance;

use App\Models\FinanceAudit;
use App\Models\FinanceEntry;
use App\Models\FinanceEntryFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AuthTestHelpers;
use Tests\Support\BillingTestHelpers;
use Tests\Support\DocumentTestHelpers;
use Tests\Support\HearingTestHelpers;
use Tests\Support\NetworkFinanceTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;
use ZipArchive;

/**
 * Phase 13: income and expense entries, categories, attached bills, and the
 * figures built from them — dashboard, reports, client outstanding, exports.
 */
class FinanceReportsTest extends TestCase
{
    use AuthTestHelpers, BillingTestHelpers, DocumentTestHelpers, HearingTestHelpers, NetworkFinanceTestHelpers, PracticeTestHelpers, RefreshDatabase;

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

    public function test_entries_are_added_edited_filtered_and_deleted(): void
    {
        $advocate = $this->practiceOwner();
        $case = $this->caseOf($advocate, [], ['title' => 'Kumar v. State']);
        $headers = fn () => $this->bearer($advocate);

        $uuid = $this->entry($advocate, ['category' => 'travel', 'amount_minor' => 120000, 'description' => 'Taxi to Allahabad High Court',
            'party' => 'City Cabs', 'method' => 'upi', 'case' => $case->uuid, 'entry_date' => '2026-12-05'])->assertCreated()
            ->assertJsonPath('data.direction', 'expense')->assertJsonPath('data.category', 'travel')->assertJsonPath('data.case.title', 'Kumar v. State')->json('data.uuid');
        $this->entry($advocate, ['category' => 'clerk', 'amount_minor' => 30000, 'description' => 'Clerk charges', 'entry_date' => '2026-11-20'])->assertCreated();
        $this->entry($advocate, ['direction' => 'income', 'category' => 'consultation', 'amount_minor' => 500000, 'description' => 'Legal opinion'])->assertCreated();

        // The category must belong to the direction; dates cannot be in the future; amounts are positive.
        $this->entry($advocate, ['direction' => 'income', 'category' => 'travel'])->assertStatus(422)->assertJsonValidationErrors('category');
        $this->entry($advocate, ['category' => 'consultation'])->assertStatus(422)->assertJsonValidationErrors('category');
        $this->entry($advocate, ['entry_date' => '2026-12-11'])->assertStatus(422)->assertJsonValidationErrors('entry_date');
        $this->entry($advocate, ['amount_minor' => 0])->assertStatus(422);
        $this->entry($advocate, ['amount_minor' => 12.5])->assertStatus(422);

        $list = fn (string $query) => $this->withHeaders($headers())->getJson('/api/v1/finance/entries?'.$query)->assertOk();
        $list('direction=expense')->assertJsonCount(2, 'data.items')->assertJsonPath('data.total_minor', 150000);
        $list('direction=income')->assertJsonCount(1, 'data.items')->assertJsonPath('data.total_minor', 500000);
        $list('category=travel')->assertJsonCount(1, 'data.items');
        $list('from=2026-12-01&to=2026-12-31&direction=expense')->assertJsonCount(1, 'data.items')->assertJsonPath('data.total_minor', 120000);
        $list('q=clerk')->assertJsonCount(1, 'data.items');
        $list('case='.$case->uuid)->assertJsonCount(1, 'data.items');

        $this->withHeaders($headers())->patchJson("/api/v1/finance/entries/{$uuid}", ['amount_minor' => 150000, 'category' => 'court_fees'])->assertOk()
            ->assertJsonPath('data.amount_minor', 150000)->assertJsonPath('data.category', 'court_fees');
        $this->withHeaders($headers())->deleteJson("/api/v1/finance/entries/{$uuid}")->assertOk();
        $this->withHeaders($headers())->getJson("/api/v1/finance/entries/{$uuid}")->assertNotFound();
        $list('direction=expense')->assertJsonCount(1, 'data.items');
        // Deleted entries stay in the database and in the audit.
        $this->assertSame(1, FinanceEntry::onlyTrashed()->count());
        $this->assertSame(['entry_created', 'entry_created', 'entry_created', 'entry_updated', 'entry_deleted'],
            FinanceAudit::query()->orderBy('id')->pluck('type')->map(fn ($type) => $type->value)->all());
    }

    public function test_custom_categories(): void
    {
        $advocate = $this->practiceOwner();
        $headers = fn () => $this->bearer($advocate);

        $this->withHeaders($headers())->getJson('/api/v1/finance/categories')->assertOk()
            ->assertJsonPath('data.built_in.expense', ['court_fees', 'documentation', 'travel', 'clerk', 'office', 'other_expense'])
            ->assertJsonPath('data.built_in.income', ['consultation', 'other_income'])->assertJsonPath('data.custom', []);

        $category = $this->withHeaders($headers())->postJson('/api/v1/finance/categories', ['direction' => 'expense', 'name' => 'Library  subscriptions'])
            ->assertCreated()->assertJsonPath('data.name', 'Library subscriptions')->json('data.uuid');
        // The same name again is the same category.
        $this->withHeaders($headers())->postJson('/api/v1/finance/categories', ['direction' => 'expense', 'name' => 'library subscriptions'])
            ->assertCreated()->assertJsonPath('data.uuid', $category);

        $entry = $this->entry($advocate, ['category' => null, 'custom_category' => $category, 'description' => 'SCC Online'])->assertCreated()
            ->assertJsonPath('data.category', 'custom')->assertJsonPath('data.custom_category.name', 'Library subscriptions')->json('data.uuid');
        // An expense category cannot be used for income; another practice's category is unknown.
        $this->entry($advocate, ['direction' => 'income', 'category' => null, 'custom_category' => $category])->assertStatus(422);
        $other = $this->practiceOwner();
        $this->entry($other, ['category' => null, 'custom_category' => $category])->assertStatus(422)->assertJsonValidationErrors('custom_category');

        // A category in use is switched off, not lost: the old entry keeps its name.
        $this->withHeaders($headers())->deleteJson("/api/v1/finance/categories/{$category}")->assertOk();
        $this->withHeaders($headers())->getJson('/api/v1/finance/categories')->assertJsonPath('data.custom.0.is_active', false);
        $this->withHeaders($headers())->getJson("/api/v1/finance/entries/{$entry}")->assertJsonPath('data.custom_category.name', 'Library subscriptions');
        $unused = $this->withHeaders($headers())->postJson('/api/v1/finance/categories', ['direction' => 'income', 'name' => 'Arbitration fees'])->json('data.uuid');
        $this->withHeaders($headers())->deleteJson("/api/v1/finance/categories/{$unused}")->assertOk();
        $this->withHeaders($headers())->getJson('/api/v1/finance/categories')->assertJsonCount(1, 'data.custom');
    }

    public function test_bills_and_receipts_are_validated_stored_privately_and_streamed(): void
    {
        config(['legalworkspace.finance.entry_max_files' => 2]);
        $advocate = $this->practiceOwner();
        $outsider = $this->practiceOwner();
        $uuid = $this->entry($advocate)->assertCreated()->json('data.uuid');
        $upload = fn ($user, $file) => $this->withHeaders($this->bearer($user))
            ->post("/api/v1/finance/entries/{$uuid}/files", ['file' => $file], ['Accept' => 'application/json']);

        $upload($advocate, $this->rawFile('bill.exe', 'MZ'))->assertStatus(422);
        $upload($advocate, $this->rawFile('bill.pdf', '<script>alert(1)</script>'))->assertStatus(422);
        $upload($outsider, $this->pdfFile('bill.pdf'))->assertNotFound();

        $file = $upload($advocate, $this->pdfFile('stamp-vendor bill.pdf'))->assertCreated()->assertJsonPath('data.name', 'stamp-vendor bill.pdf')->json('data.uuid');
        $upload($advocate, $this->jpegFile('receipt.jpg'))->assertCreated();
        $upload($advocate, $this->pdfFile('third.pdf'))->assertStatus(422)->assertJsonValidationErrors('file');

        $stored = FinanceEntryFile::query()->where('uuid', $file)->sole();
        $this->assertStringStartsWith('finance/', $stored->path);
        $this->assertStringNotContainsString('stamp', $stored->path);
        Storage::disk('documents')->assertExists($stored->path);
        $body = $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/finance/entries/{$uuid}")->assertOk()->assertJsonCount(2, 'data.files')->getContent();
        $this->assertStringNotContainsString($stored->path, $body);

        $response = $this->withHeaders($this->bearer($advocate))->get("/api/v1/finance/entries/{$uuid}/files/{$file}")->assertOk();
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->withHeaders($this->bearer($outsider))->get("/api/v1/finance/entries/{$uuid}/files/{$file}")->assertNotFound();

        $this->withHeaders($this->bearer($advocate))->deleteJson("/api/v1/finance/entries/{$uuid}/files/{$file}")->assertOk();
        Storage::disk('documents')->assertMissing($stored->path);

        // Bills can also be attached while the entry is created.
        $this->withHeaders($this->bearer($advocate))->post('/api/v1/finance/entries', [
            'direction' => 'expense', 'category' => 'office', 'entry_date' => '2026-12-10', 'amount_minor' => 9900, 'description' => 'Printer paper',
            'files' => [$this->pdfFile('paper.pdf')],
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonCount(1, 'data.files');
    }

    public function test_the_dashboard_adds_up_income_expenses_net_and_pending_payments(): void
    {
        $advocate = $this->practiceOwner();
        $client = $this->clientOf($advocate, ['name' => 'Suresh Kumar']);
        $other = $this->clientOf($advocate, ['name' => 'Anita Rao']);
        $case = $this->caseOf($advocate, [$client], ['title' => 'Kumar v. State']);

        // Billed ₹50,000 on the case; ₹20,000 received this month. A second invoice is overdue.
        $fee = $this->fee($advocate, $client, ['items' => [['description' => 'Fee', 'rate_minor' => 5000000]], 'due_date' => '2026-12-31'], $case);
        $this->pay($advocate, ['fee' => $fee, 'amount_minor' => 2000000, 'paid_on' => '2026-12-08'])->assertCreated();
        $late = $this->fee($advocate, $other, ['items' => [['description' => 'Fee', 'rate_minor' => 1500000]], 'issue_date' => '2026-10-01', 'due_date' => '2026-10-15']);
        $this->pay($advocate, ['fee' => $late, 'amount_minor' => 500000, 'paid_on' => '2026-10-20'])->assertCreated();
        // An advance, a voided payment, other income and expenses.
        $this->pay($advocate, ['client' => $other->uuid, 'amount_minor' => 300000, 'paid_on' => '2026-12-09'])->assertCreated();
        $voided = $this->pay($advocate, ['client' => $client->uuid, 'amount_minor' => 999900, 'paid_on' => '2026-12-09'])->assertCreated()->json('data.uuid');
        $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/finance/payments/{$voided}/void", ['reason' => 'Entered twice'])->assertOk();
        $this->entry($advocate, ['direction' => 'income', 'category' => 'consultation', 'amount_minor' => 250000, 'description' => 'Opinion', 'entry_date' => '2026-12-02'])->assertCreated();
        $this->entry($advocate, ['category' => 'court_fees', 'amount_minor' => 400000, 'description' => 'Court fee', 'case' => $case->uuid, 'entry_date' => '2026-12-03'])->assertCreated();
        $this->entry($advocate, ['category' => 'travel', 'amount_minor' => 100000, 'description' => 'Travel', 'entry_date' => '2026-12-04'])->assertCreated();
        $this->entry($advocate, ['category' => 'office', 'amount_minor' => 700000, 'description' => 'Rent', 'entry_date' => '2026-11-05'])->assertCreated();
        $deleted = $this->entry($advocate, ['category' => 'office', 'amount_minor' => 5555500, 'description' => 'Wrong entry', 'entry_date' => '2026-12-04'])->json('data.uuid');
        $this->withHeaders($this->bearer($advocate))->deleteJson("/api/v1/finance/entries/{$deleted}")->assertOk();

        $response = $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/finance/dashboard')->assertOk()
            ->assertJsonPath('data.period', ['period' => 'month', 'from' => '2026-12-01', 'to' => '2026-12-31'])
            // December: fees 20,000 + advance 3,000 = 23,000; other income 2,500; expenses 5,000.
            ->assertJsonPath('data.summary.fee_income_minor', 2300000)
            ->assertJsonPath('data.summary.advance_received_minor', 300000)
            ->assertJsonPath('data.summary.other_income_minor', 250000)
            ->assertJsonPath('data.summary.income_minor', 2550000)
            ->assertJsonPath('data.summary.expense_minor', 500000)
            ->assertJsonPath('data.summary.net_minor', 2050000)
            ->assertJsonPath('data.summary.expense_by_category.0', ['category' => 'court_fees', 'custom_category' => null, 'amount_minor' => 400000])
            // Pending today: 30,000 + 10,000; the second is overdue. The advance is held, not netted off.
            ->assertJsonPath('data.outstanding.outstanding_minor', 4000000)
            ->assertJsonPath('data.outstanding.unpaid_count', 2)
            ->assertJsonPath('data.outstanding.overdue_minor', 1000000)
            ->assertJsonPath('data.outstanding.overdue_count', 1)
            ->assertJsonPath('data.outstanding.advance_minor', 300000)
            ->assertJsonCount(12, 'data.monthly')
            ->assertJsonPath('data.monthly.11', ['month' => '2026-12', 'income_minor' => 2550000, 'expense_minor' => 500000, 'net_minor' => 2050000])
            ->assertJsonPath('data.monthly.10', ['month' => '2026-11', 'income_minor' => 0, 'expense_minor' => 700000, 'net_minor' => -700000])
            ->assertJsonPath('data.monthly.9.income_minor', 500000)
            ->assertJsonPath('data.cases.0.case.title', 'Kumar v. State')
            ->assertJsonPath('data.cases.0.billed_minor', 5000000)
            ->assertJsonPath('data.cases.0.received_minor', 2000000)
            ->assertJsonPath('data.cases.0.expense_minor', 400000)
            ->assertJsonPath('data.cases.0.net_minor', 1600000)
            ->assertJsonPath('data.cases.0.pending_minor', 3000000);

        $recent = $response->json('data.recent');
        $this->assertSame(['payment', 'payment', 'entry', 'entry', 'entry', 'entry', 'payment'], array_column($recent, 'kind'));
        $this->assertSame('advance', $recent[0]['category']);
        $this->assertNotContains('Wrong entry', array_column($recent, 'label'));
        $this->assertNotContains(999900, array_column($recent, 'amount_minor'));
    }

    public function test_period_reports_monthly_and_yearly(): void
    {
        $advocate = $this->practiceOwner();
        $client = $this->clientOf($advocate);
        $this->pay($advocate, ['client' => $client->uuid, 'amount_minor' => 100000, 'paid_on' => '2026-04-01'])->assertCreated();
        $this->pay($advocate, ['client' => $client->uuid, 'amount_minor' => 200000, 'paid_on' => '2026-03-31'])->assertCreated();
        $this->entry($advocate, ['amount_minor' => 40000, 'entry_date' => '2026-10-10'])->assertCreated();
        $this->entry($advocate, ['amount_minor' => 10000, 'entry_date' => '2026-12-01'])->assertCreated();
        $report = fn (string $query) => $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/finance/report?'.$query);

        // The financial year runs from 1 April to 31 March.
        $report('period=year')->assertOk()->assertJsonPath('data.period.from', '2026-04-01')->assertJsonPath('data.period.to', '2027-03-31')
            ->assertJsonPath('data.summary.income_minor', 100000)->assertJsonPath('data.summary.expense_minor', 50000)
            ->assertJsonPath('data.summary.net_minor', 50000)->assertJsonCount(12, 'data.monthly')
            ->assertJsonPath('data.monthly.0', ['month' => '2026-04', 'income_minor' => 100000, 'expense_minor' => 0, 'net_minor' => 100000]);
        $report('period=quarter')->assertOk()->assertJsonPath('data.period.from', '2026-10-01')->assertJsonPath('data.summary.expense_minor', 50000);
        $report('period=month')->assertOk()->assertJsonPath('data.summary.expense_minor', 10000)->assertJsonPath('data.summary.income_minor', 0)
            ->assertJsonPath('data.summary.net_minor', -10000);
        $report('period=custom&from=2026-03-01&to=2026-03-31')->assertOk()->assertJsonPath('data.summary.income_minor', 200000);
        $report('period=custom&from=2026-03-31&to=2026-03-01')->assertStatus(422)->assertJsonValidationErrors('to');
        $report('period=custom&from=2015-01-01&to=2026-03-01')->assertStatus(422);
        $report('period=custom')->assertStatus(422);
        $report('period=decade')->assertStatus(422);
    }

    public function test_client_wise_outstanding_report(): void
    {
        $advocate = $this->practiceOwner();
        $kumar = $this->clientOf($advocate, ['name' => 'Suresh Kumar']);
        $rao = $this->clientOf($advocate, ['name' => 'Anita Rao']);
        $settled = $this->clientOf($advocate, ['name' => 'Paid Up']);
        $first = $this->fee($advocate, $kumar, ['items' => [['description' => 'Fee', 'rate_minor' => 1000000]], 'issue_date' => '2026-11-01', 'due_date' => '2026-11-15']);
        $this->fee($advocate, $kumar, ['items' => [['description' => 'Fee', 'rate_minor' => 500000]], 'due_date' => '2026-12-20']);
        $this->pay($advocate, ['fee' => $first, 'amount_minor' => 400000])->assertCreated();
        $this->fee($advocate, $rao, ['items' => [['description' => 'Fee', 'rate_minor' => 200000]], 'due_date' => '2026-12-28']);
        $this->pay($advocate, ['client' => $rao->uuid, 'amount_minor' => 50000])->assertCreated();
        $done = $this->fee($advocate, $settled, ['items' => [['description' => 'Fee', 'rate_minor' => 100000]]]);
        $this->pay($advocate, ['fee' => $done, 'amount_minor' => 100000, 'reference' => 'A1'])->assertCreated();
        $this->fee($advocate, $settled, ['issue' => false]);

        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/finance/outstanding')->assertOk()
            ->assertJsonPath('data.today', '2026-12-10')
            ->assertJsonPath('data.totals.outstanding_minor', 1300000)
            ->assertJsonPath('data.totals.overdue_minor', 600000)
            ->assertJsonCount(3, 'data.clients')
            ->assertJsonPath('data.clients.0.client.name', 'Suresh Kumar')
            ->assertJsonPath('data.clients.0.billed_minor', 1500000)
            ->assertJsonPath('data.clients.0.paid_minor', 400000)
            ->assertJsonPath('data.clients.0.balance_minor', 1100000)
            ->assertJsonPath('data.clients.0.overdue_minor', 600000)
            ->assertJsonPath('data.clients.0.oldest_due_date', '2026-11-15')
            ->assertJsonPath('data.clients.0.fees_count', 2)
            ->assertJsonPath('data.clients.1.client.name', 'Anita Rao')
            ->assertJsonPath('data.clients.1.balance_minor', 200000)
            ->assertJsonPath('data.clients.1.advance_minor', 50000)
            ->assertJsonPath('data.clients.2.balance_minor', 0);
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/finance/outstanding?owing=1')->assertOk()->assertJsonCount(2, 'data.clients');
    }

    public function test_reports_export_to_pdf_and_excel(): void
    {
        $advocate = $this->practiceOwner();
        $client = $this->clientOf($advocate, ['name' => 'Suresh Kumar']);
        $case = $this->caseOf($advocate, [$client], ['title' => 'Kumar v. State']);
        $fee = $this->fee($advocate, $client, [], $case);
        $this->pay($advocate, ['fee' => $fee, 'amount_minor' => 250050, 'reference' => 'UTR123'])->assertCreated();
        $this->entry($advocate, ['description' => '=HYPERLINK("http://example.test","bill")', 'amount_minor' => 12345, 'case' => $case->uuid])->assertCreated();
        $this->entry($advocate, ['description' => 'अदालत शुल्क', 'amount_minor' => 5000])->assertCreated();
        $export = fn (string $query) => $this->withHeaders($this->bearer($advocate))->get('/api/v1/finance/export?'.$query, ['Accept' => 'application/json']);

        $pdf = $export('format=pdf&period=month')->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
        $this->assertStringContainsString('finance-report-2026-12-01-to-2026-12-31.pdf', (string) $pdf->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF', (string) $pdf->getContent());
        $this->assertStringContainsString('Net earnings', (string) $pdf->getContent());
        $this->assertStringContainsString('Kumar v. State', (string) $pdf->getContent());

        $xlsx = $export('format=xlsx&period=month')->assertOk();
        $this->assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $xlsx->headers->get('Content-Type'));
        $this->assertStringContainsString('no-store', (string) $xlsx->headers->get('Cache-Control'));
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($path, $xlsx->getContent());
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $workbook = (string) $zip->getFromName('xl/workbook.xml');
        foreach (['Summary', 'Monthly', 'Payments received', 'Expenses', 'Case-wise', 'Client outstanding'] as $sheet) {
            $this->assertStringContainsString('name="'.$sheet.'"', $workbook);
        }
        $summary = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $this->assertStringContainsString('<v>2500.5</v>', $summary);       // fees received, as a number
        $this->assertStringContainsString('<v>173.45</v>', $summary);       // expenses
        $expenses = (string) $zip->getFromName('xl/worksheets/sheet5.xml');
        // Text is always written as text: a description that looks like a formula stays harmless. Hindi is kept.
        $this->assertStringContainsString('t="inlineStr"><is><t xml:space="preserve">=HYPERLINK(&quot;http://example.test&quot;,&quot;bill&quot;)</t>', $expenses);
        $this->assertStringNotContainsString('<f>', $expenses);
        $this->assertStringContainsString('अदालत शुल्क', $expenses);
        $this->assertStringContainsString('UTR123', (string) $zip->getFromName('xl/worksheets/sheet3.xml'));
        $zip->close();
        @unlink($path);

        $export('format=csv')->assertStatus(422);
        $this->assertSame(2, FinanceAudit::query()->where('type', 'report_exported')->count());
    }
}
