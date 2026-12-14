<?php

namespace App\Http\Controllers\Api\V1\Admin\Business;

use App\Enums\BillingCycle;
use App\Enums\DurationUnit;
use App\Enums\PlanFeature;
use App\Enums\PlanLimit;
use App\Enums\PlanStatus;
use App\Enums\PlanVisibility;
use App\Enums\PlatformRole;
use App\Http\Controllers\Controller;
use App\Models\PlanInvitation;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanVersion;
use App\Models\User;
use App\Services\Admin\AdminAudit;
use App\Services\Billing\BillingPresenter;
use App\Services\Billing\BillingSettings;
use App\Services\Billing\PlanCatalog;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Super Admin plan builder (Phase 17 D1, D2; docs/SUBSCRIPTION_MANAGEMENT.md): list, create, edit (new version when
 * subscribers hold the current one), duplicate, status, archive, version history and invitations for invitation-only
 * plans. `admin:plans.view|plans.edit` (archive also `admin.reauth`). Account-level data only; every change is in the
 * admin audit log (AdminAudit) and the billing audit log (PlanCatalog).
 */
class PlanAdminController extends Controller
{
    public function __construct(
        private readonly PlanCatalog $catalog,
        private readonly BillingPresenter $present,
        private readonly BillingSettings $settings,
        private readonly AdminAudit $adminAudit,
    ) {}

    /** GET /admin/plans?status=&visibility= */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::enum(PlanStatus::class)],
            'visibility' => ['nullable', Rule::enum(PlanVisibility::class)],
        ]);
        $plans = SubscriptionPlan::query()->withCount('subscribers')
            ->when($data['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($data['visibility'] ?? null, fn ($q, $visibility) => $q->where('visibility', $visibility))
            ->orderBy('sort_order')->orderBy('price_minor')->get();

        return ApiResponse::success([
            'plans' => $plans->map(fn (SubscriptionPlan $plan) => $this->present->plan($plan, true))->all(),
            'options' => [
                'billing_cycles' => array_map(fn (BillingCycle $c) => ['key' => $c->value, 'months' => $c->months()], BillingCycle::cases()),
                'duration_units' => DurationUnit::values(),
                'statuses' => PlanStatus::values(),
                'visibilities' => PlanVisibility::values(),
                'features' => PlanFeature::values(),
                'limits' => PlanLimit::values(),
                'renewal_modes' => ['manual'],
                'currency' => $this->settings->currency(),
            ],
        ]);
    }

    /** GET /admin/plans/{plan} — the plan, its versions with subscriber counts, and its invitations. */
    public function show(string $plan): JsonResponse
    {
        return ApiResponse::success($this->detail($this->find($plan)));
    }

    /** POST /admin/plans — a new plan starts as a draft. */
    public function store(Request $request): JsonResponse
    {
        $plan = $this->catalog->create($this->validated($request, null), $request->user());
        $this->adminAudit->record('plan.created', 'plans', ['type' => 'plan', 'uuid' => $plan->uuid], null, $this->snapshot($plan));

        return ApiResponse::success($this->detail($plan), __('subscriptions_admin.plan_saved'), 201);
    }

    /** PATCH /admin/plans/{plan} — the code cannot be changed; an archived plan cannot be edited. */
    public function update(Request $request, string $plan): JsonResponse
    {
        $record = $this->find($plan);
        $this->refuseArchived($record);
        $before = $this->snapshot($record);
        $result = $this->catalog->update($record, $this->validated($request, $record), $request->user());
        if ($result['changed'] !== []) {
            $this->adminAudit->record('plan.updated', 'plans', ['type' => 'plan', 'uuid' => $record->uuid], $before, $this->snapshot($record));
        }

        return ApiResponse::success(
            $this->detail($record),
            $result['new_version'] ? __('subscriptions_admin.plan_version_created', ['version' => $result['version']->version]) : __('subscriptions_admin.plan_saved'),
        );
    }

    /** POST /admin/plans/{plan}/duplicate {code} */
    public function duplicate(Request $request, string $plan): JsonResponse
    {
        $record = $this->find($plan);
        $data = $request->validate([
            'code' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9][a-z0-9_-]*$/', Rule::unique('subscription_plans', 'code')],
        ], ['code.unique' => __('subscriptions_admin.errors.code_taken')], (array) __('subscriptions_admin.attributes'));
        $copy = $this->catalog->duplicate($record, $data['code'], $request->user());
        $this->adminAudit->record('plan.duplicated', 'plans', ['type' => 'plan', 'uuid' => $copy->uuid], null, ['from' => $record->code, 'code' => $copy->code]);

        return ApiResponse::success($this->detail($copy), __('subscriptions_admin.plan_duplicated'), 201);
    }

    /** POST /admin/plans/{plan}/status {status: active|inactive|draft} */
    public function status(Request $request, string $plan): JsonResponse
    {
        $record = $this->find($plan);
        $data = $request->validate(['status' => ['required', Rule::in([PlanStatus::Active->value, PlanStatus::Inactive->value, PlanStatus::Draft->value])]]);
        $before = $record->status->value;
        $this->catalog->setStatus($record, PlanStatus::from($data['status']), $request->user());
        $this->adminAudit->record('plan.status', 'plans', ['type' => 'plan', 'uuid' => $record->uuid], ['status' => $before], ['status' => $record->status->value]);

        return ApiResponse::success($this->detail($record), __('subscriptions_admin.plan_status_changed'));
    }

    /** POST /admin/plans/{plan}/archive {reason} — re-authentication required. */
    public function archive(Request $request, string $plan): JsonResponse
    {
        $record = $this->find($plan);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $before = $record->status->value;
        $this->catalog->archive($record, $request->user(), $data['reason']);
        $this->adminAudit->record('plan.archived', 'plans', ['type' => 'plan', 'uuid' => $record->uuid], ['status' => $before], ['status' => $record->status->value], $data['reason']);

        return ApiResponse::success($this->detail($record), __('subscriptions_admin.plan_archived'));
    }

    /** GET /admin/plans/{plan}/versions */
    public function versions(string $plan): JsonResponse
    {
        return ApiResponse::success(['items' => $this->versionList($this->find($plan))]);
    }

    /** GET /admin/plans/{plan}/invitations */
    public function invitations(Request $request, string $plan): JsonResponse
    {
        $record = $this->find($plan);
        $page = PlanInvitation::query()->with(['user', 'plan'])->where('subscription_plan_id', $record->id)->orderByDesc('id')
            ->paginate(Paginated::perPage($request));

        return ApiResponse::success(Paginated::make($page, fn (PlanInvitation $i) => $this->presentInvitation($i)));
    }

    /** POST /admin/plans/{plan}/invitations {user, expires_at?} — offers an invitation-only plan to one advocate. */
    public function invite(Request $request, string $plan): JsonResponse
    {
        $record = $this->find($plan);
        $this->refuseArchived($record);
        $data = $request->validate([
            'user' => ['required', 'uuid'],
            'expires_at' => ['nullable', 'date_format:Y-m-d'],
        ], [], (array) __('subscriptions_admin.attributes'));
        $advocate = User::query()->role(PlatformRole::Advocate->value)->where('uuid', $data['user'])->firstOrFail();
        $expiresAt = isset($data['expires_at']) ? $this->endOfDay($data['expires_at'], 'expires_at') : null;

        $invitation = $this->catalog->invite($record, $advocate, $expiresAt, $request->user());
        $this->adminAudit->record('plan.invitation_created', 'plans', ['type' => 'user', 'uuid' => $advocate->uuid], null, [
            'plan' => $record->code, 'expires_at' => $invitation->expires_at?->toIso8601String(),
        ]);

        return ApiResponse::success($this->presentInvitation($invitation->load(['user', 'plan'])), __('subscriptions_admin.invitation_created'), 201);
    }

    /** DELETE /admin/plans/{plan}/invitations/{invitation} */
    public function revokeInvitation(Request $request, string $plan, string $invitation): JsonResponse
    {
        $record = $this->find($plan);
        $row = PlanInvitation::query()->with(['user', 'plan'])->where('subscription_plan_id', $record->id)->where('uuid', $invitation)->firstOrFail();
        $this->catalog->revokeInvitation($row, $request->user());
        $this->adminAudit->record('plan.invitation_revoked', 'plans', ['type' => 'user', 'uuid' => $row->user?->uuid], null, ['plan' => $record->code]);

        return ApiResponse::success($this->presentInvitation($row), __('subscriptions_admin.invitation_revoked'));
    }

    private function find(string $uuid): SubscriptionPlan
    {
        return SubscriptionPlan::query()->withCount('subscribers')->where('uuid', $uuid)->firstOrFail();
    }

    private function refuseArchived(SubscriptionPlan $plan): void
    {
        if ($plan->isArchived()) {
            throw ValidationException::withMessages(['plan' => [__('subscriptions_admin.errors.plan_archived')]]);
        }
    }

    /** @return array<string, mixed> */
    private function detail(SubscriptionPlan $plan): array
    {
        $plan->loadCount('subscribers');
        $current = SubscriptionPlanVersion::query()->where('subscription_plan_id', $plan->id)->orderByDesc('version')->first();

        return [
            'plan' => $this->present->plan($plan, true),
            'current_version' => $current === null ? null : PlanCatalog::presentVersion($current),
            'quote' => $current === null ? null : $this->catalog->quote($current),
            'versions' => $this->versionList($plan),
            'invitations' => PlanInvitation::query()->where('subscription_plan_id', $plan->id)->valid()->count(),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function versionList(SubscriptionPlan $plan): array
    {
        $versions = SubscriptionPlanVersion::query()->where('subscription_plan_id', $plan->id)->orderByDesc('version')->get();
        $counts = Subscription::query()->whereIn('plan_version_id', $versions->pluck('id'))
            ->selectRaw('plan_version_id, COUNT(*) as total')->groupBy('plan_version_id')->pluck('total', 'plan_version_id');

        return $versions->map(fn (SubscriptionPlanVersion $v) => [
            ...PlanCatalog::presentVersion($v),
            'subscribers' => (int) ($counts[$v->id] ?? 0),
        ])->values()->all();
    }

    /** @return array<string, mixed> */
    private function presentInvitation(PlanInvitation $invitation): array
    {
        return [
            'uuid' => $invitation->uuid,
            'user' => $this->present->maskedPerson($invitation->user),
            'plan' => $invitation->plan === null ? null : ['uuid' => $invitation->plan->uuid, 'code' => $invitation->plan->code],
            'valid' => $invitation->isValid(),
            'expires_at' => $invitation->expires_at?->toIso8601String(),
            'revoked_at' => $invitation->revoked_at?->toIso8601String(),
            'created_at' => $invitation->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> non-confidential plan fields for the admin audit */
    private function snapshot(SubscriptionPlan $plan): array
    {
        return [
            'code' => $plan->code, 'name' => $plan->name, 'status' => $plan->status?->value, 'visibility' => $plan->visibility?->value,
            'price_minor' => $plan->price_minor, 'discount_percent' => $plan->discount_percent, 'discount_minor' => $plan->discount_minor,
            'duration_unit' => $plan->duration_unit?->value, 'duration_months' => $plan->duration_months, 'duration_days' => $plan->duration_days,
            'features' => $plan->features, 'limits' => $plan->limits, 'trial_eligible' => $plan->trial_eligible, 'trial_days' => $plan->trial_days,
            'grace_days' => $plan->grace_days, 'is_recommended' => $plan->is_recommended,
        ];
    }

    private function endOfDay(string $date, string $field): CarbonImmutable
    {
        $moment = CarbonImmutable::createFromFormat('Y-m-d', $date, $this->settings->timezone())->endOfDay()->utc();
        if ($moment->lte(now())) {
            throw ValidationException::withMessages([$field => [__('subscriptions_admin.errors.date_in_past')]]);
        }

        return $moment;
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?SubscriptionPlan $plan): array
    {
        $create = $plan === null;
        $req = $create ? 'required' : 'sometimes';
        $data = $request->validate([
            ...($create ? [
                'code' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9][a-z0-9_-]*$/', Rule::unique('subscription_plans', 'code')],
            ] : []),
            'name' => [$req, 'string', 'max:120'],
            'name_hi' => ['sometimes', 'nullable', 'string', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'description_hi' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'billing_cycle' => ['sometimes', Rule::enum(BillingCycle::class)],
            'duration_unit' => ['sometimes', Rule::enum(DurationUnit::class)],
            'duration_months' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:60'],
            'duration_days' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:3650'],
            'price_minor' => [$req, 'integer', 'min:0', 'max:1000000000'],
            'discount_percent' => ['sometimes', 'integer', 'min:0', 'max:100'],
            'discount_minor' => ['sometimes', 'integer', 'min:0', 'max:1000000000'],
            'features' => [$create ? 'present' : 'sometimes', 'array'],
            'features.*' => ['distinct', Rule::in(PlanFeature::values())],
            'limits' => ['sometimes', 'nullable', 'array'],
            'limits.*' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'visibility' => ['sometimes', Rule::enum(PlanVisibility::class)],
            'is_recommended' => ['sometimes', 'boolean'],
            'promo_label' => ['sometimes', 'nullable', 'string', 'max:60'],
            'available_from' => ['sometimes', 'nullable', 'date'],
            'available_until' => ['sometimes', 'nullable', 'date', 'after:available_from'],
            'trial_eligible' => ['sometimes', 'boolean'],
            'trial_days' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:365'],
            'grace_days' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:90'],
            'renewal_mode' => ['sometimes', Rule::in(['manual'])],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:1000'],
        ], [], (array) __('subscriptions_admin.attributes'));

        if (isset($data['limits'])) {
            $unknown = array_diff(array_keys($data['limits']), PlanLimit::values());
            if ($unknown !== []) {
                throw ValidationException::withMessages(['limits' => [__('validation.in', ['attribute' => 'limits'])]]);
            }
            $data['limits'] = array_filter($data['limits'], fn ($value) => $value !== null) ?: null;
        }
        if (isset($data['features'])) {
            $data['features'] = array_values($data['features']);
        }

        // Period: months (a cycle's months by default) or a number of days (a custom cycle).
        $unit = DurationUnit::from($data['duration_unit'] ?? $plan?->duration_unit?->value ?? DurationUnit::Months->value);
        if ($unit === DurationUnit::Days) {
            $days = $data['duration_days'] ?? $plan?->duration_days;
            if ($days === null) {
                throw ValidationException::withMessages(['duration_days' => [__('validation.required', ['attribute' => __('subscriptions_admin.attributes.duration_days')])]]);
            }
            $data['duration_days'] = (int) $days;
            $data['billing_cycle'] = BillingCycle::Custom->value;
            $data['duration_months'] = 0;
        } elseif ($create || isset($data['billing_cycle']) || isset($data['duration_months']) || isset($data['duration_unit'])) {
            $cycle = BillingCycle::from($data['billing_cycle'] ?? $plan?->billing_cycle?->value ?? BillingCycle::Monthly->value);
            $data['billing_cycle'] = $cycle->value;
            $data['duration_months'] = (int) ($data['duration_months'] ?? ($cycle === BillingCycle::Custom ? null : $cycle->months()) ?? $plan?->duration_months ?? 1);
            $data['duration_days'] = null;
        }
        if (isset($data['duration_unit'])) {
            $data['duration_unit'] = $unit->value;
        }
        $price = (int) ($data['price_minor'] ?? $plan?->price_minor ?? 0);
        if ((int) ($data['discount_minor'] ?? 0) > $price) {
            throw ValidationException::withMessages(['discount_minor' => [__('validation.lte.numeric', ['attribute' => __('subscriptions_admin.attributes.discount_minor'), 'value' => $price])]]);
        }
        foreach (['available_from', 'available_until'] as $field) {
            if (array_key_exists($field, $data) && $data[$field] !== null) {
                $data[$field] = CarbonImmutable::parse($data[$field], $this->settings->timezone())->utc();
            }
        }

        return $data;
    }
}
