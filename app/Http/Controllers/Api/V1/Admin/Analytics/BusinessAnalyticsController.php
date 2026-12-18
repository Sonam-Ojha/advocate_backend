<?php

namespace App\Http\Controllers\Api\V1\Admin\Analytics;

use App\Enums\AdvocateVerificationStatus;
use App\Http\Controllers\Controller;
use App\Services\Admin\AdminAudit;
use App\Services\Analytics\AnalyticsQueries;
use App\Services\Analytics\AnalyticsRange;
use App\Services\Analytics\CsvExport;
use App\Services\Analytics\GrowthAnalytics;
use App\Services\Analytics\UsageFlush;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Super Admin business analytics, group D1 (Phase 17, §19–§20; docs/BUSINESS_ANALYTICS.md): user growth, engagement and their
 * CSV export. Aggregates only, never practice data. The usage buffer is flushed first
 * so the console shows the last minutes too.
 */
class BusinessAnalyticsController extends Controller
{
    public function __construct(private readonly UsageFlush $flush) {}

    /** GET /api/v1/admin/analytics/growth?from=&to=&role=&state=&district=&plan=&verification= */
    public function growth(Request $request, GrowthAnalytics $growth): JsonResponse
    {
        return ApiResponse::success($growth->growth(AnalyticsRange::fromRequest($request), $this->userFilters($request)));
    }

    /** GET /api/v1/admin/analytics/engagement?from=&to=&role=&state=&plan=&verification= */
    public function engagement(Request $request, GrowthAnalytics $growth): JsonResponse
    {
        $this->flush->flush();

        return ApiResponse::success($growth->engagement(AnalyticsRange::fromRequest($request), $this->userFilters($request)));
    }

    /** GET /api/v1/admin/analytics/export?report=growth|engagement&from=&to= (re-auth) */
    public function export(Request $request, AdminAudit $audit, GrowthAnalytics $growth): StreamedResponse
    {
        $data = $request->validate(['report' => ['required', Rule::in(['growth', 'engagement'])]]);
        $range = AnalyticsRange::fromRequest($request);
        $report = $data['report'];
        if ($report === 'engagement') {
            $this->flush->flush();
        }
        $audit->record('analytics.export', 'analytics', after: ['report' => $report, 'from' => $range->fromDate(), 'to' => $range->toDate()]);

        [$header, $rows] = match ($report) {
            'growth' => [['date', 'advocates', 'clients', 'total'], array_map(
                fn ($d) => [$d['date'], $d['advocates'], $d['clients'], $d['total']],
                $growth->growth($range, $this->userFilters($request))['by_day'],
            )],
            'engagement' => [['date', 'active_users'], array_map(
                fn ($d) => [$d['date'], $d['active_users']],
                $growth->engagement($range, $this->userFilters($request))['by_day'],
            )],
        };

        return CsvExport::download('analytics-'.str_replace('_', '-', $report), $header, $rows);
    }

    /** @return array{role: ?string, state: ?string, plan: ?string, verification: ?string} */
    private function userFilters(Request $request): array
    {
        $data = $request->validate([
            'role' => ['nullable', Rule::in(AnalyticsQueries::productRoles())],
            'state' => ['nullable', 'string', 'max:100'],
            // District is not collected anywhere: accepted, never applied (the response says it is unavailable).
            'district' => ['nullable', 'string', 'max:100'],
            'plan' => ['nullable', 'string', 'max:60'],
            'verification' => ['nullable', Rule::in(array_map(fn ($c) => $c->value, AdvocateVerificationStatus::cases()))],
        ]);

        return [
            'role' => $data['role'] ?? null,
            'state' => $data['state'] ?? null,
            'plan' => $data['plan'] ?? null,
            'verification' => $data['verification'] ?? null,
        ];
    }
}
