<?php

namespace App\Http\Controllers\Api\V1\Admin\Control;

use App\Enums\FeatureOverrideScope;
use App\Enums\PlanFeature;
use App\Http\Controllers\Controller;
use App\Models\FeatureOverride;
use App\Models\SubscriptionPlan;
use App\Services\Features\FeatureGate;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;

/**
 * Feature availability by plan (Phase 18, D8), read-only: the plan entitlements (PlanFeature, edited in the plan builder) and the
 * plan overrides of the feature switches (edited in feature control). Nothing new is decided here; both mechanisms already apply.
 */
class FeatureMatrixController extends Controller
{
    /** GET /api/v1/admin/features-matrix */
    public function __invoke(FeatureGate $gate): JsonResponse
    {
        $plans = SubscriptionPlan::query()->whereNull('archived_at')->orderBy('sort_order')->orderBy('price_minor')->get();
        $overrides = FeatureOverride::query()->where('scope', FeatureOverrideScope::Plan->value)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->get()
            ->groupBy('target_plan_id');

        return ApiResponse::success([
            'entitlements' => array_map(fn (PlanFeature $f) => $f->value, PlanFeature::cases()),
            'switches' => array_values(FeatureGate::CONTROLLABLE),
            'plans' => $plans->map(fn (SubscriptionPlan $plan) => [
                'uuid' => $plan->uuid,
                'code' => $plan->code,
                'name' => $plan->localizedName(),
                'status' => $plan->status?->value,
                'entitlements' => array_values(array_map('strval', (array) $plan->features)),
                'switch_overrides' => ($overrides->get($plan->id) ?? collect())
                    ->mapWithKeys(fn (FeatureOverride $o) => [$o->feature_key => (bool) $o->enabled])->all(),
            ])->values()->all(),
            'global' => $gate->globalStates(),
        ]);
    }
}
