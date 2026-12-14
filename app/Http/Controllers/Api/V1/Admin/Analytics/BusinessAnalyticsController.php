<?php

namespace App\Http\Controllers\Api\V1\Admin\Analytics;

use App\Enums\AdvocateVerificationStatus;
use App\Enums\UsageFeature;
use App\Http\Controllers\Controller;
use App\Services\Admin\AdminAudit;
use App\Services\Analytics\AiCostAnalytics;
use App\Services\Analytics\AnalyticsQueries;
use App\Services\Analytics\AnalyticsRange;
use App\Services\Analytics\CsvExport;
use App\Services\Analytics\FeatureAnalytics;
use App\Services\Analytics\GrowthAnalytics;
use App\Services\Analytics\Profitability;
use App\Services\Analytics\UsageFlush;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Super Admin business analytics, group D1 (Phase 17, §19–§22; docs/BUSINESS_ANALYTICS.md): user growth, engagement, feature
 * usage, estimated profitability and their CSV export. Aggregates only, never practice data. The usage buffer is flushed first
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

    /** GET /api/v1/admin/analytics/features?from=&to=&role=&plan=&feature= */
    public function features(Request $request, FeatureAnalytics $features): JsonResponse
    {
        $this->flush->flush();

        return ApiResponse::success($features->report(AnalyticsRange::fromRequest($request), $this->featureFilters($request)));
    }

    /** GET /api/v1/admin/analytics/profitability?from=&to= */
    public function profitability(Request $request, Profitability $profitability): JsonResponse
    {
        return ApiResponse::success($profitability->report(AnalyticsRange::fromRequest($request, 365)));
    }

    /** GET /api/v1/admin/analytics/export?report=growth|engagement|features|ai_cost|profitability&from=&to= (re-auth) */
    public function export(Request $request, AdminAudit $audit, GrowthAnalytics $growth, FeatureAnalytics $features,
        AiCostAnalytics $aiCost, Profitability $profitability): StreamedResponse
    {
        $data = $request->validate(['report' => ['required', Rule::in(['growth', 'engagement', 'features', 'ai_cost', 'profitability'])]]);
        $range = AnalyticsRange::fromRequest($request);
        $report = $data['report'];
        if (in_array($report, ['engagement', 'features'], true)) {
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
            'features' => [['feature', 'events', 'user_days', 'users', 'adoption_percent'], array_map(
                fn ($f) => [$f['feature'], $f['events'], $f['user_days'], $f['users'], $f['adoption_percent']],
                $features->report($range, $this->featureFilters($request))['features'],
            )],
            'ai_cost' => [['date', 'requests', 'input_tokens', 'output_tokens', 'token_cost_minor_estimated', 'infrastructure_minor_estimated', 'total_minor_estimated', 'currency'], array_map(
                fn ($d) => [$d['date'], $d['requests'], $d['input_tokens'], $d['output_tokens'], $d['token_cost_minor'], $d['infrastructure_minor'], $d['estimated_minor'], AnalyticsQueries::currency()],
                $aiCost->report($range, [])['by_day'],
            )],
            'profitability' => [['month', 'gross_revenue_minor', 'refunds_minor', 'net_revenue_minor', 'expenses_minor', 'operating_profit_minor_estimated', 'ai_estimated_minor', 'test_revenue_minor', 'currency'], array_map(
                fn ($m) => [$m['month'], $m['gross_revenue_minor'], $m['refunds_minor'], $m['net_revenue_minor'], $m['expenses_minor'], $m['operating_profit_minor'], $m['ai_estimated_minor'], $m['test_revenue_minor'], AnalyticsQueries::currency()],
                $profitability->report($range)['by_month'],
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

    /** @return array{role: ?string, plan: ?string, feature: ?string} */
    private function featureFilters(Request $request): array
    {
        $data = $request->validate([
            'role' => ['nullable', Rule::in(AnalyticsQueries::productRoles())],
            'plan' => ['nullable', 'string', 'max:60'],
            'feature' => ['nullable', Rule::in(UsageFeature::values())],
        ]);

        return ['role' => $data['role'] ?? null, 'plan' => $data['plan'] ?? null, 'feature' => $data['feature'] ?? null];
    }
}
