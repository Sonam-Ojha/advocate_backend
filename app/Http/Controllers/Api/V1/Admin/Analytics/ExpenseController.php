<?php

namespace App\Http\Controllers\Api\V1\Admin\Analytics;

use App\Enums\ExpenseCategory;
use App\Http\Controllers\Controller;
use App\Models\BusinessExpense;
use App\Services\Admin\AdminAudit;
use App\Services\Analytics\AnalyticsQueries;
use App\Services\Analytics\AnalyticsRange;
use App\Services\Analytics\BusinessExpenses;
use App\Services\Analytics\CsvExport;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Platform business expenses (Phase 17, D17, §22): list, monthly totals, record, void, replace (the correction) and CSV
 * export. Amounts are never edited and rows never deleted (there is no PATCH or DELETE route).
 */
class ExpenseController extends Controller
{
    public function __construct(private readonly BusinessExpenses $expenses) {}

    /** GET /api/v1/admin/expenses?from=&to=&category=&status=active|voided|all&search=&page= */
    public function index(Request $request): JsonResponse
    {
        $page = $this->expenses->query($this->filters($request))->with(['creator', 'voider', 'replaces'])
            ->orderByDesc('spent_on')->orderByDesc('id')->paginate(Paginated::perPage($request));

        return ApiResponse::success([
            ...Paginated::make($page, fn (BusinessExpense $e) => $this->expenses->payload($e)),
            'categories' => $this->categories(),
            'currency' => AnalyticsQueries::currency(),
        ]);
    }

    /** GET /api/v1/admin/expenses/summary?from=&to=&category= — monthly totals of non-voided expenses. */
    public function summary(Request $request): JsonResponse
    {
        $data = $request->validate(['category' => ['nullable', Rule::in(ExpenseCategory::values())]]);
        $range = AnalyticsRange::fromRequest($request, 365);

        return ApiResponse::success(['range' => $range->payload(), 'label' => 'recorded', ...$this->expenses->monthly($range, $data['category'] ?? null)]);
    }

    /** GET /api/v1/admin/expenses/{expense} */
    public function show(string $expense): JsonResponse
    {
        $row = BusinessExpense::query()->where('uuid', $expense)->with(['creator', 'voider', 'replaces'])->firstOrFail();
        $replacement = BusinessExpense::query()->where('replaces_id', $row->id)->value('uuid');

        return ApiResponse::success([...$this->expenses->payload($row), 'replaced_by' => $replacement]);
    }

    /** POST /api/v1/admin/expenses {category, amount_minor, currency?, spent_on, vendor?, reference?, notes?} */
    public function store(Request $request): JsonResponse
    {
        $expense = $this->expenses->record($this->validated($request), $request->user());

        return ApiResponse::success($this->expenses->payload($expense->load(['creator', 'voider', 'replaces'])), __('analytics.messages.expense_recorded'), 201);
    }

    /** POST /api/v1/admin/expenses/{expense}/void {reason} */
    public function void(Request $request, string $expense): JsonResponse
    {
        $row = BusinessExpense::query()->where('uuid', $expense)->firstOrFail();
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $voided = $this->expenses->void($row, $data['reason'], $request->user());

        return ApiResponse::success($this->expenses->payload($voided->load(['creator', 'voider', 'replaces'])), __('analytics.messages.expense_voided'));
    }

    /** POST /api/v1/admin/expenses/{expense}/replace {reason, category, amount_minor, currency?, spent_on, vendor?, reference?, notes?} */
    public function replace(Request $request, string $expense): JsonResponse
    {
        $row = BusinessExpense::query()->where('uuid', $expense)->firstOrFail();
        $data = $this->validated($request, true);
        $new = $this->expenses->replace($row, $data, $data['reason'], $request->user());

        return ApiResponse::success($this->expenses->payload($new->load(['creator', 'voider', 'replaces'])), __('analytics.messages.expense_replaced'), 201);
    }

    /** GET /api/v1/admin/expenses/export?from=&to=&category=&status= (re-auth) */
    public function export(Request $request, AdminAudit $audit): StreamedResponse
    {
        $filters = $this->filters($request);
        $audit->record('expenses.export', 'expenses', after: ['filters' => array_filter($filters)]);
        $rows = $this->expenses->query($filters)->with('replaces')->orderBy('spent_on')->orderBy('id')->lazy(500)
            ->map(fn (BusinessExpense $e) => [
                $e->uuid, substr((string) $e->spent_on, 0, 10), $e->category->value, $e->amount_minor, $e->currency, $e->vendor,
                $e->reference, $e->notes, $e->isVoided() ? 'voided' : 'active', $e->void_reason, $e->replaces?->uuid,
                $e->created_at?->toIso8601String(),
            ]);

        return CsvExport::download('business-expenses', [
            'uuid', 'spent_on', 'category', 'amount_minor', 'currency', 'vendor', 'reference', 'notes', 'status', 'void_reason',
            'replaces', 'created_at',
        ], $rows);
    }

    /** @return array{from: ?string, to: ?string, category: ?string, status: string, search: ?string} */
    private function filters(Request $request): array
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'category' => ['nullable', Rule::in(ExpenseCategory::values())],
            'status' => ['nullable', Rule::in(['active', 'voided', 'all'])],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        return [
            'from' => $data['from'] ?? null,
            'to' => $data['to'] ?? null,
            'category' => $data['category'] ?? null,
            'status' => $data['status'] ?? 'active',
            'search' => $data['search'] ?? null,
        ];
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $withReason = false): array
    {
        return $request->validate([
            'category' => ['required', Rule::in(ExpenseCategory::values())],
            'amount_minor' => ['required', 'integer', 'min:1', 'max:1000000000000'],
            'currency' => ['nullable', 'string', 'size:3', 'regex:/^[A-Za-z]{3}$/'],
            'spent_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now((string) config('legalworkspace.analytics.timezone', 'Asia/Kolkata'))->addDay()->toDateString()],
            'vendor' => ['nullable', 'string', 'max:160'],
            'reference' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:2000'],
            ...($withReason ? ['reason' => ['required', 'string', 'min:3', 'max:500']] : []),
        ]);
    }

    /** @return list<array{value: string, label: string}> */
    private function categories(): array
    {
        return array_map(fn (ExpenseCategory $c) => ['value' => $c->value, 'label' => $c->label()], ExpenseCategory::cases());
    }
}
