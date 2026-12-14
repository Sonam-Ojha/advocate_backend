<?php

namespace App\Http\Controllers\Api\V1\Admin\BusinessMetrics;

use App\Http\Controllers\Controller;
use App\Services\Admin\AdminAudit;
use App\Services\Analytics\AnalyticsRange;
use App\Services\Analytics\CsvExport;
use App\Services\BusinessMetrics\MetricRows;
use App\Services\BusinessMetrics\SubscriptionMetrics;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Super Admin subscription business metrics (Phase 17 group D2, §18, D15): MRR / ARR, movements, trials, conversion, churn,
 * ARPU / ARPPU / LTV, plan popularity, complimentary counts. `analytics.view`; the CSV export `analytics.export` + re-auth.
 */
class SubscriptionMetricsController extends Controller
{
    public function __construct(private readonly SubscriptionMetrics $metrics) {}

    /** GET /api/v1/admin/analytics/subscription-metrics?from=&to=&plan= */
    public function show(Request $request): JsonResponse
    {
        return ApiResponse::success($this->metrics->report(AnalyticsRange::fromRequest($request), $this->filters($request)));
    }

    /** GET /api/v1/admin/analytics/subscription-metrics/export?from=&to=&plan= (re-auth) */
    public function export(Request $request, AdminAudit $audit): StreamedResponse
    {
        $range = AnalyticsRange::fromRequest($request);
        $filters = $this->filters($request);
        $audit->record('analytics.subscription_metrics_export', 'analytics', after: ['from' => $range->fromDate(), 'to' => $range->toDate(), 'plan' => $filters['plan']]);

        return CsvExport::download('subscription-metrics', MetricRows::HEADER, MetricRows::from($this->metrics->report($range, $filters)));
    }

    /** @return array{plan: ?string} */
    private function filters(Request $request): array
    {
        return ['plan' => $request->validate(['plan' => ['nullable', 'string', 'max:60']])['plan'] ?? null];
    }
}
