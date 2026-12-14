<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\BillingAuditType;
use App\Enums\BillingCycle;
use App\Enums\PlanFeature;
use App\Enums\PlanLimit;
use App\Http\Controllers\Controller;
use App\Models\SubscriptionPlan;
use App\Services\Billing\BillingAuditLog;
use App\Services\Billing\BillingPresenter;
use App\Services\Billing\BillingSettings;
use App\Services\Billing\PlanCatalog;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Super Admin: subscription plans (Phase 11) — create, edit, activate and
 * deactivate. Plans are never deleted (subscribers and invoices keep
 * pointing at them) and never seeded. A price change applies to payments
 * started afterwards; existing periods and invoices are not touched.
 */
class BillingPlanController extends Controller
{
    public function __construct(
        private readonly BillingPresenter $present,
        private readonly BillingSettings $settings,
        private readonly BillingAuditLog $audit,
    ) {}

    /** GET /api/v1/admin/billing/plans */
    public function index(): JsonResponse
    {
        $plans = SubscriptionPlan::query()->withCount('subscribers')->orderBy('sort_order')->orderBy('price_minor')->get();

        return ApiResponse::success([
            'plans' => $plans->map(fn (SubscriptionPlan $plan) => $this->present->plan($plan, true))->all(),
            'options' => [
                // Phase 17: `custom` belongs to the plan builder (admin/plans), not to this Phase 11 form.
                'billing_cycles' => array_map(fn (BillingCycle $c) => ['key' => $c->value, 'months' => $c->months()],
                    array_values(array_filter(BillingCycle::cases(), fn (BillingCycle $c) => $c !== BillingCycle::Custom))),
                'features' => PlanFeature::values(),
                'limits' => PlanLimit::values(),
                'currency' => $this->settings->currency(),
            ],
        ]);
    }

    /** POST /api/v1/admin/billing/plans */
    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request, null);
        $plan = new SubscriptionPlan(['is_active' => false, 'sort_order' => 0, ...$data]);
        $plan->currency = $this->settings->currency();
        $plan->created_by = $request->user()->id;
        $plan->updated_by = $request->user()->id;
        $plan->save();

        $this->audit->record(BillingAuditType::PlanCreated, null, $request->user(), [
            'plan' => $plan->code, 'price_minor' => $plan->price_minor, 'billing_cycle' => $plan->billing_cycle->value,
        ]);

        return ApiResponse::success($this->present->plan($plan, true), __('billing.plan_saved'), 201);
    }

    /** PATCH /api/v1/admin/billing/plans/{plan} — the code cannot be changed. */
    public function update(Request $request, string $plan): JsonResponse
    {
        $record = SubscriptionPlan::query()->where('uuid', $plan)->firstOrFail();
        // Phase 17 D1: through the plan builder, so subscribers keep the version they bought.
        app(PlanCatalog::class)->update($record, $this->validated($request, $record), $request->user());

        return ApiResponse::success($this->present->plan($record->loadCount('subscribers'), true), __('billing.plan_saved'));
    }

    /** POST /api/v1/admin/billing/plans/{plan}/activate */
    public function activate(Request $request, string $plan): JsonResponse
    {
        return $this->setActive($request, $plan, true);
    }

    /** POST /api/v1/admin/billing/plans/{plan}/deactivate — hidden from advocates; current subscribers keep it. */
    public function deactivate(Request $request, string $plan): JsonResponse
    {
        return $this->setActive($request, $plan, false);
    }

    private function setActive(Request $request, string $plan, bool $active): JsonResponse
    {
        $record = SubscriptionPlan::query()->where('uuid', $plan)->firstOrFail();
        if ($record->is_active !== $active) {
            $record->forceFill(['is_active' => $active, 'updated_by' => $request->user()->id])->save();
            $this->audit->record($active ? BillingAuditType::PlanActivated : BillingAuditType::PlanDeactivated, null, $request->user(), ['plan' => $record->code]);
        }

        return ApiResponse::success(
            $this->present->plan($record->loadCount('subscribers'), true),
            __($active ? 'billing.plan_activated' : 'billing.plan_deactivated'),
        );
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?SubscriptionPlan $plan): array
    {
        $data = $request->validate([
            ...($plan === null ? [
                'code' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9][a-z0-9_-]*$/', Rule::unique('subscription_plans', 'code')],
            ] : []),
            'name' => ['required', 'string', 'max:120'],
            'name_hi' => ['nullable', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            'description_hi' => ['nullable', 'string', 'max:2000'],
            'billing_cycle' => ['required', Rule::enum(BillingCycle::class)->except([BillingCycle::Custom])],
            'duration_months' => ['nullable', 'integer', 'min:1', 'max:60'],
            'price_minor' => ['required', 'integer', 'min:100', 'max:1000000000'],
            'discount_percent' => ['required', 'integer', 'min:0', 'max:99'],
            'features' => ['present', 'array'],
            'features.*' => ['distinct', Rule::in(PlanFeature::values())],
            'limits' => ['nullable', 'array'],
            'limits.*' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:1000'],
        ], [], (array) __('billing.attributes'));

        $unknown = array_diff(array_keys($data['limits'] ?? []), PlanLimit::values());
        if ($unknown !== []) {
            throw ValidationException::withMessages(['limits' => [__('validation.in', ['attribute' => 'limits'])]]);
        }

        $data['duration_months'] = (int) ($data['duration_months'] ?? BillingCycle::from($data['billing_cycle'])->months());
        $data['features'] = array_values($data['features']);
        $data['limits'] = array_filter($data['limits'] ?? [], fn ($value) => $value !== null) ?: null;

        return $data;
    }
}
