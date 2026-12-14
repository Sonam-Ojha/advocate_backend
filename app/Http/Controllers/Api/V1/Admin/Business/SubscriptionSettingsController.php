<?php

namespace App\Http\Controllers\Api\V1\Admin\Business;

use App\Enums\BillingAuditType;
use App\Enums\PlanFeature;
use App\Enums\PlanLimit;
use App\Enums\ProrationPolicy;
use App\Http\Controllers\Controller;
use App\Models\BillingSetting;
use App\Services\Admin\AdminAudit;
use App\Services\Billing\BillingAuditLog;
use App\Services\Billing\BillingSettings;
use App\Support\Api\ApiAbort;
use App\Support\Api\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Super Admin free launch and subscription settings (Phase 17 D4, D7): free launch on / entitlements, plans visible,
 * purchases enabled, notice days, proration policy, and the scheduled paid-mode start (re-authentication). Free launch is
 * never switched off at once: it ends on a scheduled date after advance notices; nobody is charged and complimentary
 * access and paid periods are untouched. `admin:billing.view` / `admin:billing.edit`.
 */
class SubscriptionSettingsController extends Controller
{
    public function __construct(
        private readonly BillingSettings $settings,
        private readonly BillingAuditLog $audit,
        private readonly AdminAudit $adminAudit,
    ) {}

    /** GET /admin/subscription-settings */
    public function show(): JsonResponse
    {
        return ApiResponse::success($this->payload());
    }

    /** PUT /admin/subscription-settings */
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'free_launch_enabled' => ['sometimes', 'boolean'],
            'free_launch_entitlements' => ['sometimes', 'array'],
            'free_launch_entitlements.features' => ['sometimes', 'array'],
            'free_launch_entitlements.features.*' => ['distinct', Rule::in(PlanFeature::values())],
            'free_launch_entitlements.limits' => ['sometimes', 'array'],
            'free_launch_entitlements.limits.*' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'plans_visible' => ['sometimes', 'boolean'],
            'purchases_enabled' => ['sometimes', 'boolean'],
            'paid_mode_notice_days' => ['sometimes', 'array', 'max:6'],
            'paid_mode_notice_days.*' => ['integer', 'distinct', 'min:1', 'max:120'],
            'proration_policy' => ['sometimes', Rule::enum(ProrationPolicy::class)],
        ]);
        $unknown = array_diff(array_keys($data['free_launch_entitlements']['limits'] ?? []), PlanLimit::values());
        if ($unknown !== []) {
            throw ValidationException::withMessages(['free_launch_entitlements.limits' => [__('validation.in', ['attribute' => 'limits'])]]);
        }
        // Ending free launch is a scheduled transition with notices, never an immediate switch.
        if (array_key_exists('free_launch_enabled', $data) && ! $data['free_launch_enabled'] && $this->settings->freeLaunchEnabled()) {
            ApiAbort::with(__('subscriptions_admin.errors.use_paid_mode_schedule'), 'use_paid_mode_schedule', 422);
        }

        $values = $data;
        if (isset($data['free_launch_entitlements'])) {
            $values['free_launch_entitlements'] = [
                'features' => array_values($data['free_launch_entitlements']['features'] ?? []),
                'limits' => array_filter($data['free_launch_entitlements']['limits'] ?? [], fn ($v) => $v !== null),
            ];
        }
        if (isset($data['paid_mode_notice_days'])) {
            $values['paid_mode_notice_days'] = array_values(array_map('intval', $data['paid_mode_notice_days']));
            rsort($values['paid_mode_notice_days']);
        }
        if (($data['free_launch_enabled'] ?? false) && ! $this->settings->freeLaunchEnabled()) {
            // Turning free launch on starts a new period: an older schedule does not apply to it.
            $values['paid_mode_starts_at'] = null;
            $values['free_launch_ended_at'] = null;
        }

        $before = $this->payload();
        $this->save($request, $values);
        $after = $this->payload();
        $changes = array_filter(array_keys($values), fn ($key) => ($before[$key] ?? null) !== ($after[$key] ?? null));
        if ($changes !== []) {
            $this->audit->record(BillingAuditType::SubscriptionSettingsUpdated, null, $request->user(), [
                'changes' => array_combine($changes, array_map(fn ($k) => ['from' => $before[$k] ?? null, 'to' => $after[$k] ?? null], $changes)),
            ]);
            $this->adminAudit->record('subscription_settings.updated', 'billing', ['type' => 'settings'],
                array_intersect_key($before, array_flip($changes)), array_intersect_key($after, array_flip($changes)));
        }

        return ApiResponse::success($after, __('subscriptions_admin.settings_saved'));
    }

    /** POST /admin/subscription-settings/paid-mode {starts_at: Y-m-d, reason} — re-authentication required. */
    public function schedulePaidMode(Request $request): JsonResponse
    {
        $data = $request->validate([
            'starts_at' => ['required', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ], [], (array) __('subscriptions_admin.attributes'));
        if (! $this->settings->freeLaunchEnabled()) {
            ApiAbort::with(__('subscriptions_admin.errors.free_launch_off'), 'free_launch_off', 422);
        }
        $start = CarbonImmutable::createFromFormat('Y-m-d', $data['starts_at'], $this->settings->timezone())->startOfDay()->utc();
        if ($start->lte(now())) {
            throw ValidationException::withMessages(['starts_at' => [__('subscriptions_admin.errors.date_in_past')]]);
        }

        $before = $this->settings->paidModeStartsAt()?->toIso8601String();
        $this->save($request, ['paid_mode_starts_at' => $start]);
        $this->audit->record(BillingAuditType::PaidModeScheduled, null, $request->user(), [
            'paid_mode_starts_at' => $start->toIso8601String(), 'previous' => $before, 'reason' => $data['reason'],
        ]);
        $this->adminAudit->record('subscription_settings.paid_mode_scheduled', 'billing', ['type' => 'settings'],
            ['paid_mode_starts_at' => $before], ['paid_mode_starts_at' => $start->toIso8601String()], $data['reason']);

        return ApiResponse::success($this->payload(), __('subscriptions_admin.paid_mode_scheduled'));
    }

    /** DELETE /admin/subscription-settings/paid-mode {reason} — free launch continues. */
    public function cancelPaidMode(Request $request): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $before = $this->settings->paidModeStartsAt()?->toIso8601String();
        if ($before === null || ! $this->settings->freeLaunchEnabled()) {
            ApiAbort::with(__('subscriptions_admin.errors.free_launch_off'), 'free_launch_off', 422);
        }
        $this->save($request, ['paid_mode_starts_at' => null]);
        $this->audit->record(BillingAuditType::PaidModeCancelled, null, $request->user(), ['previous' => $before, 'reason' => $data['reason']]);
        $this->adminAudit->record('subscription_settings.paid_mode_cancelled', 'billing', ['type' => 'settings'],
            ['paid_mode_starts_at' => $before], ['paid_mode_starts_at' => null], $data['reason']);

        return ApiResponse::success($this->payload(), __('subscriptions_admin.paid_mode_cancelled'));
    }

    /** @param  array<string, mixed>  $values */
    private function save(Request $request, array $values): void
    {
        $row = BillingSetting::query()->first() ?? new BillingSetting;
        $row->forceFill([...$values, 'updated_by' => $request->user()->id])->save();
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        return [
            ...$this->settings->subscriptionPayload(),
            'options' => [
                'features' => PlanFeature::values(),
                'limits' => PlanLimit::values(),
                'proration_policies' => ProrationPolicy::values(),
            ],
        ];
    }
}
