<?php

namespace App\Http\Controllers\Api\V1\Admin\Analytics;

use App\Enums\AiProviderKey;
use App\Http\Controllers\Controller;
use App\Models\AiInfrastructureCost;
use App\Models\AiModelPrice;
use App\Services\Analytics\AiCostAnalytics;
use App\Services\Analytics\AiCostRates;
use App\Services\Analytics\AnalyticsQueries;
use App\Services\Analytics\AnalyticsRange;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * AI usage and estimated cost for Super Admins (Phase 17, D16, §21; docs/AI_COST_MANAGEMENT.md): the report, token prices,
 * infrastructure estimates and alert thresholds. Rates are numbers for the estimate only: nothing here buys credits or turns
 * a provider on.
 */
class AiCostController extends Controller
{
    public function __construct(private readonly AiCostRates $rates) {}

    /** GET /api/v1/admin/analytics/ai-cost?from=&to=&provider=&plan= */
    public function report(Request $request, AiCostAnalytics $cost): JsonResponse
    {
        $data = $request->validate([
            'provider' => ['nullable', Rule::in($this->providers())],
            'plan' => ['nullable', 'string', 'max:60'],
        ]);

        return ApiResponse::success($cost->report(AnalyticsRange::fromRequest($request), [
            'provider' => $data['provider'] ?? null, 'plan' => $data['plan'] ?? null,
        ]));
    }

    /** GET /api/v1/admin/analytics/ai-cost/rates — prices, infrastructure estimates and thresholds. */
    public function rates(): JsonResponse
    {
        return ApiResponse::success([
            'currency' => AnalyticsQueries::currency(),
            'providers' => $this->providers(),
            'prices' => $this->rates->prices()->map(fn (AiModelPrice $p) => $this->rates->pricePayload($p))->values()->all(),
            'infrastructure' => $this->rates->infrastructure()->map(fn (AiInfrastructureCost $c) => $this->rates->infrastructurePayload($c))->values()->all(),
            'settings' => $this->rates->settings(),
        ]);
    }

    /** POST /api/v1/admin/analytics/ai-cost/prices {provider, model?, input_minor_per_million, output_minor_per_million, effective_from, effective_until?, notes?} */
    public function storePrice(Request $request): JsonResponse
    {
        $data = $request->validate([
            'provider' => ['required', Rule::in($this->providers())],
            'model' => ['nullable', 'string', 'max:120'],
            'input_minor_per_million' => ['required', 'integer', 'min:0', 'max:1000000000000'],
            'output_minor_per_million' => ['required', 'integer', 'min:0', 'max:1000000000000'],
            'currency' => ['nullable', Rule::in([AnalyticsQueries::currency()])],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);
        $price = $this->rates->addPrice($data, $request->user());

        return ApiResponse::success($this->rates->pricePayload($price), __('analytics.messages.price_saved'), 201);
    }

    /** POST /api/v1/admin/analytics/ai-cost/prices/{price}/end {effective_until, reason?} */
    public function endPrice(Request $request, string $price): JsonResponse
    {
        $row = AiModelPrice::query()->where('uuid', $price)->firstOrFail();
        $data = $this->endData($request);
        $this->rates->end($row, $data['effective_until'], $data['reason'] ?? null);

        return ApiResponse::success($this->rates->pricePayload($row->refresh()), __('analytics.messages.rate_ended'));
    }

    /** POST /api/v1/admin/analytics/ai-cost/infrastructure {provider, label, monthly_amount_minor, effective_from, effective_until?, notes?} */
    public function storeInfrastructure(Request $request): JsonResponse
    {
        $data = $request->validate([
            'provider' => ['required', Rule::in($this->providers())],
            'label' => ['required', 'string', 'max:120'],
            'monthly_amount_minor' => ['required', 'integer', 'min:0', 'max:1000000000000'],
            'currency' => ['nullable', Rule::in([AnalyticsQueries::currency()])],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);
        $cost = $this->rates->addInfrastructure($data, $request->user());

        return ApiResponse::success($this->rates->infrastructurePayload($cost), __('analytics.messages.infrastructure_saved'), 201);
    }

    /** POST /api/v1/admin/analytics/ai-cost/infrastructure/{cost}/end {effective_until, reason?} */
    public function endInfrastructure(Request $request, string $cost): JsonResponse
    {
        $row = AiInfrastructureCost::query()->where('uuid', $cost)->firstOrFail();
        $data = $this->endData($request);
        $this->rates->end($row, $data['effective_until'], $data['reason'] ?? null);

        return ApiResponse::success($this->rates->infrastructurePayload($row->refresh()), __('analytics.messages.rate_ended'));
    }

    /** PUT /api/v1/admin/analytics/ai-cost/settings {daily_threshold_minor, monthly_threshold_minor, reason?} */
    public function updateSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'daily_threshold_minor' => ['present', 'nullable', 'integer', 'min:0', 'max:1000000000000'],
            'monthly_threshold_minor' => ['present', 'nullable', 'integer', 'min:0', 'max:1000000000000'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);
        $settings = $this->rates->saveSettings(
            array_intersect_key($data, array_flip(AiCostRates::SETTING_KEYS)), $request->user(), $data['reason'] ?? null,
        );

        return ApiResponse::success($settings, __('analytics.messages.settings_saved'));
    }

    /** @return array{effective_until: string, reason?: ?string} */
    private function endData(Request $request): array
    {
        return $request->validate([
            'effective_until' => ['required', 'date_format:Y-m-d'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);
    }

    /** @return list<string> */
    private function providers(): array
    {
        return array_values(array_filter(array_map(fn (AiProviderKey $k) => $k->value, AiProviderKey::cases()), fn ($k) => $k !== 'mock'));
    }
}
