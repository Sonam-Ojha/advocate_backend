<?php

namespace App\Http\Controllers\Api\V1\Admin\BusinessMetrics;

use App\Http\Controllers\Controller;
use App\Services\Admin\AdminAudit;
use App\Services\Analytics\AnalyticsRange;
use App\Services\Analytics\CsvExport;
use App\Services\BusinessMetrics\PaymentFacts;
use App\Services\BusinessMetrics\RevenueAnalytics;
use App\Services\BusinessMetrics\RevenuePayments;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Super Admin revenue dashboard (Phase 17 group D2, §17; docs/BUSINESS_ANALYTICS.md "Revenue and subscription metrics").
 * Figures need `analytics.view`, the drill-down list `payments.view`, the CSV export `analytics.export` + re-auth.
 */
class RevenueController extends Controller
{
    public function __construct(private readonly RevenueAnalytics $revenue) {}

    /** GET /api/v1/admin/analytics/revenue?from=&to=&plan=&interval=day|week|month|quarter|year */
    public function show(Request $request): JsonResponse
    {
        return ApiResponse::success($this->revenue->report(AnalyticsRange::fromRequest($request), $this->filters($request)));
    }

    /** GET /api/v1/admin/analytics/revenue/payments?from=&to=&plan=&gateway=&status=&test=exclude|only|include&page=&per_page= */
    public function payments(Request $request, RevenuePayments $payments): JsonResponse
    {
        $data = $request->validate([
            'plan' => ['nullable', 'string', 'max:60'],
            'gateway' => ['nullable', 'string', 'max:30'],
            'status' => ['nullable', 'string', 'max:30'],
            'test' => ['nullable', Rule::in(RevenuePayments::TEST_FILTERS)],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return ApiResponse::success($payments->list(AnalyticsRange::fromRequest($request), [
            'plan' => $data['plan'] ?? null,
            'gateway' => $data['gateway'] ?? null,
            'status' => $data['status'] ?? null,
            'test' => $data['test'] ?? 'exclude',
        ], (int) ($data['page'] ?? 1), (int) ($data['per_page'] ?? 25)));
    }

    /** GET /api/v1/admin/analytics/revenue/export?section=series|plans|providers&from=&to=&plan=&interval= (re-auth) */
    public function export(Request $request, AdminAudit $audit): StreamedResponse
    {
        $section = $request->validate(['section' => ['nullable', Rule::in(['series', 'plans', 'providers'])]])['section'] ?? 'series';
        $range = AnalyticsRange::fromRequest($request);
        $filters = $this->filters($request);
        $report = $this->revenue->report($range, $filters);
        $currency = PaymentFacts::currency();
        $audit->record('analytics.revenue_export', 'analytics', after: ['section' => $section, 'from' => $range->fromDate(), 'to' => $range->toDate(), 'plan' => $filters['plan']]);

        [$header, $rows] = match ($section) {
            'plans' => [['plan_code', 'plan_name', 'payments', 'collected_minor', 'refunds_minor', 'net_minor', 'share_percent', 'currency'], array_map(
                fn ($r) => [$r['plan_code'], $r['plan_name'], $r['payments'], $r['collected_minor'], $r['refunds_minor'], $r['net_minor'], $r['share_percent'], $currency],
                $report['by_plan'],
            )],
            'providers' => [['gateway', 'payments', 'collected_minor', 'refunds_minor', 'net_minor', 'share_percent', 'currency'], array_map(
                fn ($r) => [$r['gateway'], $r['payments'], $r['collected_minor'], $r['refunds_minor'], $r['net_minor'], $r['share_percent'], $currency],
                $report['by_provider'],
            )],
            default => [['period', 'start', 'end', 'gross_minor', 'discounts_minor', 'tax_minor', 'collected_minor', 'refunds_minor', 'net_minor', 'payments', 'currency'], array_map(
                fn ($r) => [$r['period'], $r['start'], $r['end'], $r['gross_minor'], $r['discounts_minor'], $r['tax_minor'], $r['collected_minor'], $r['refunds_minor'], $r['net_minor'], $r['payments'], $currency],
                $report['series'],
            )],
        };

        return CsvExport::download('revenue-'.$section, $header, $rows);
    }

    /** @return array{plan: ?string, interval: ?string} */
    private function filters(Request $request): array
    {
        $data = $request->validate([
            'plan' => ['nullable', 'string', 'max:60'],
            'interval' => ['nullable', Rule::in(RevenueAnalytics::INTERVALS)],
        ]);

        return ['plan' => $data['plan'] ?? null, 'interval' => $data['interval'] ?? null];
    }
}
