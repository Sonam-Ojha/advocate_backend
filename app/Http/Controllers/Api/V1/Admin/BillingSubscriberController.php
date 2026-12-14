<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\ComplimentaryType;
use App\Enums\SubscriptionSource;
use App\Http\Controllers\Controller;
use App\Models\BillingAudit;
use App\Models\ComplimentaryAccess;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\Admin\SelfBenefit;
use App\Services\Billing\BillingAuditLog;
use App\Services\Billing\BillingPresenter;
use App\Services\Billing\BillingSettings;
use App\Services\Billing\ComplimentaryAccessManager;
use App\Services\Billing\SubscriberDirectory;
use App\Services\Billing\SubscriptionAccess;
use App\Services\Billing\Subscriptions;
use App\Support\Api\ApiAbort;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use App\Support\Like;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Super Admin: advocates and their access (Phase 11) — search and filters,
 * manual subscription activation and extension, and complimentary access
 * (grant, extend, revoke) with a reason every time. The advocate is always
 * the account picked by uuid; account-level data only, never practice
 * data. Every change is in the billing audit log and takes effect on the
 * advocate's next request.
 */
class BillingSubscriberController extends Controller
{
    public function __construct(
        private readonly SubscriberDirectory $directory,
        private readonly SubscriptionAccess $access,
        private readonly BillingPresenter $present,
        private readonly BillingSettings $settings,
        private readonly Subscriptions $subscriptions,
        private readonly ComplimentaryAccessManager $complimentary,
    ) {}

    /** GET /api/v1/admin/billing/subscribers — search (name, email, phone), status, plan, page. */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(SubscriberDirectory::STATUSES)],
            'plan' => ['nullable', 'uuid'],
        ]);
        $search = trim((string) ($data['search'] ?? ''));
        $digits = (string) preg_replace('/\D/', '', $search);

        $page = $this->directory->withStatus((string) ($data['status'] ?? ''))
            ->when($search !== '', fn (Builder $q) => $q->where(function (Builder $w) use ($search, $digits) {
                Like::any($w, ['users.name', 'users.email'], $search);
                if (strlen($digits) >= 3) {
                    $w->orWhere('users.phone', 'like', '%'.$digits.'%');
                }
            }))
            ->when($data['plan'] ?? null, fn (Builder $q, $plan) => $q->whereHas('subscription.plan', fn (Builder $p) => $p->where('uuid', $plan)))
            ->orderBy('users.name')->orderBy('users.id')
            ->paginate(Paginated::perPage($request));

        return ApiResponse::success(Paginated::make($page, fn (User $user) => [
            ...$this->present->maskedPerson($user),
            'access' => $this->access->for($user, false)?->toArray(),
        ]));
    }

    /** GET /api/v1/admin/billing/subscribers/{user} — access, complimentary history, payments and audit entries. */
    public function show(string $user): JsonResponse
    {
        return ApiResponse::success($this->detail($this->advocate($user)));
    }

    /** POST /api/v1/admin/billing/subscribers/{user}/subscription {plan, ends_at?, reason} — manual activation or renewal. */
    public function activate(Request $request, string $user): JsonResponse
    {
        $target = $this->advocate($user);
        SelfBenefit::refuse($target, $request->user());
        $data = $request->validate([
            'plan' => ['required', 'uuid'],
            'ends_at' => ['nullable', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        $plan = SubscriptionPlan::query()->where('uuid', $data['plan'])->firstOrFail();
        $endsAt = isset($data['ends_at']) ? $this->endOfDay($data['ends_at'], 'ends_at') : null;

        DB::transaction(fn () => $this->subscriptions->activate(
            $target, $plan, SubscriptionSource::Manual, $request->user(), $endsAt, $data['reason'],
        ));

        return ApiResponse::success($this->detail($target), __('billing.subscription_activated'));
    }

    /** POST /api/v1/admin/billing/subscribers/{user}/subscription/extend {ends_at, reason} */
    public function extend(Request $request, string $user): JsonResponse
    {
        $target = $this->advocate($user);
        SelfBenefit::refuse($target, $request->user());
        $data = $request->validate([
            'ends_at' => ['required', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        $subscription = Subscription::query()->with('user')->where('user_id', $target->id)->first();
        if ($subscription === null) {
            ApiAbort::with(__('billing.errors.no_subscription'), 'no_subscription', 422);
        }

        $endsAt = $this->endOfDay($data['ends_at'], 'ends_at');
        if ($subscription->ends_at !== null && $endsAt->lte($subscription->ends_at)) {
            throw ValidationException::withMessages(['ends_at' => [__('billing.errors.date_not_later')]]);
        }

        $this->subscriptions->extend($subscription, $endsAt, $request->user(), $data['reason']);

        return ApiResponse::success($this->detail($target), __('billing.subscription_extended'));
    }

    /** POST /api/v1/admin/billing/subscribers/{user}/complimentary {type, expires_at?, reason} */
    public function grantComplimentary(Request $request, string $user): JsonResponse
    {
        $target = $this->advocate($user);
        SelfBenefit::refuse($target, $request->user());
        [$type, $expiresAt, $reason] = $this->complimentaryInput($request);

        if ($this->complimentary->current($target) !== null) {
            ApiAbort::with(__('billing.errors.complimentary_exists'), 'complimentary_exists', 422);
        }

        $this->complimentary->grant($target, $type, $expiresAt, $reason, $request->user(), $this->complimentaryPlan($request) ?: null);

        return ApiResponse::success($this->detail($target), __('billing.complimentary_granted'), 201);
    }

    /**
     * PATCH /api/v1/admin/billing/subscribers/{user}/complimentary {type, expires_at?, reason}
     * Sets the expiry of current access: any date after today (later or earlier than now), or lifetime.
     */
    public function changeComplimentary(Request $request, string $user): JsonResponse
    {
        $target = $this->advocate($user);
        SelfBenefit::refuse($target, $request->user());
        [$type, $expiresAt, $reason] = $this->complimentaryInput($request);

        $current = $this->complimentary->current($target);
        if ($current === null) {
            ApiAbort::with(__('billing.errors.no_complimentary'), 'no_complimentary', 422);
        }
        $this->refuseSystem($current);
        $plan = $this->complimentaryPlan($request);
        $same = $type === ComplimentaryType::Lifetime
            ? $current->expires_at === null
            : $current->expires_at !== null && $expiresAt->isSameDay($current->expires_at);
        // Phase 17 D5: changing only the plan entitlements is a change too.
        $samePlan = $plan === false || $plan?->id === $current->subscription_plan_id;
        if ($same && $samePlan) {
            throw ValidationException::withMessages([
                $type === ComplimentaryType::Lifetime ? 'type' : 'expires_at' => [__('billing.errors.nothing_to_change')],
            ]);
        }
        $longer = $expiresAt === null || ($current->expires_at !== null && $expiresAt->gt($current->expires_at));

        $this->complimentary->change($current->load(['user', 'plan']), $type, $expiresAt, $reason, $request->user(), $plan);

        return ApiResponse::success($this->detail($target), __($longer ? 'billing.complimentary_extended' : 'billing.complimentary_changed'));
    }

    /**
     * POST /api/v1/admin/billing/subscribers/{user}/complimentary/{access}/reactivate {reason, type?, expires_at?}
     * Gives revoked access back. Without type the revoked access's own type is used; temporary access
     * keeps the revoked access's date while that date is ahead, otherwise it needs a new expires_at.
     */
    public function reactivateComplimentary(Request $request, string $user, string $access): JsonResponse
    {
        $target = $this->advocate($user);
        SelfBenefit::refuse($target, $request->user());
        $revoked = ComplimentaryAccess::query()->with('user')->where('user_id', $target->id)->where('uuid', $access)->firstOrFail();
        $data = $request->validate([
            'type' => ['nullable', Rule::enum(ComplimentaryType::class)],
            'expires_at' => ['nullable', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        $this->refuseSystem($revoked);
        if ($revoked->revoked_at === null) {
            ApiAbort::with(__('billing.errors.not_revoked'), 'not_revoked', 422);
        }
        if ($this->complimentary->current($target) !== null) {
            ApiAbort::with(__('billing.errors.complimentary_exists'), 'complimentary_exists', 422);
        }

        $type = isset($data['type']) ? ComplimentaryType::from($data['type']) : $revoked->type;
        $expiresAt = null;
        if ($type === ComplimentaryType::Temporary) {
            if (isset($data['expires_at'])) {
                $expiresAt = $this->endOfDay((string) $data['expires_at'], 'expires_at');
            } elseif ($revoked->type === ComplimentaryType::Temporary && $revoked->expires_at?->isFuture()) {
                $expiresAt = CarbonImmutable::instance($revoked->expires_at);
            } else {
                throw ValidationException::withMessages(['expires_at' => [__('billing.errors.date_in_past')]]);
            }
        }

        $this->complimentary->reactivate($revoked, $type, $expiresAt, $data['reason'], $request->user(), $this->complimentaryPlan($request));

        return ApiResponse::success($this->detail($target), __('billing.complimentary_reactivated'), 201);
    }

    /** DELETE /api/v1/admin/billing/subscribers/{user}/complimentary {reason} — takes effect immediately. */
    public function revokeComplimentary(Request $request, string $user): JsonResponse
    {
        $target = $this->advocate($user);
        SelfBenefit::refuse($target, $request->user());
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);

        $current = ComplimentaryAccess::query()->with('user')->where('user_id', $target->id)->current()->get();
        if ($current->isEmpty()) {
            ApiAbort::with(__('billing.errors.no_complimentary'), 'no_complimentary', 422);
        }
        $current->each(fn (ComplimentaryAccess $access) => $this->refuseSystem($access));
        foreach ($current as $access) {
            $this->complimentary->revoke($access, $data['reason'], $request->user());
        }

        return ApiResponse::success($this->detail($target), __('billing.complimentary_revoked'));
    }

    /** A system entitlement is made and changed only on the server (`legalworkspace:owner-entitlement`). */
    private function refuseSystem(ComplimentaryAccess $access): void
    {
        if ($access->system) {
            ApiAbort::with(__('billing.errors.system_entitlement'), 'system_entitlement', 422);
        }
    }

    /**
     * Phase 17 D5: `plan` (uuid) = that plan's entitlements, `plan: null` = every feature without limits, no `plan` key =
     * keep (false). Archived plans cannot be chosen.
     */
    private function complimentaryPlan(Request $request): SubscriptionPlan|false|null
    {
        if (! $request->has('plan')) {
            return false;
        }
        $uuid = $request->validate(['plan' => ['nullable', 'uuid']])['plan'] ?? null;
        if ($uuid === null) {
            return null;
        }
        $plan = SubscriptionPlan::query()->where('uuid', $uuid)->first();
        if ($plan === null || $plan->isArchived()) {
            throw ValidationException::withMessages(['plan' => [__('subscriptions_admin.errors.plan_unavailable')]]);
        }

        return $plan;
    }

    private function advocate(string $uuid): User
    {
        return $this->directory->advocates()->where('users.uuid', $uuid)->firstOrFail();
    }

    /** @return array{0: ComplimentaryType, 1: ?CarbonImmutable, 2: string} */
    private function complimentaryInput(Request $request): array
    {
        $data = $request->validate([
            'type' => ['required', Rule::enum(ComplimentaryType::class)],
            'expires_at' => ['nullable', 'required_if:type,'.ComplimentaryType::Temporary->value, 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        $type = ComplimentaryType::from($data['type']);

        return [
            $type,
            $type === ComplimentaryType::Temporary ? $this->endOfDay((string) $data['expires_at'], 'expires_at') : null,
            $data['reason'],
        ];
    }

    /** A calendar date means "until the end of that day" in the billing timezone; it must be in the future. */
    private function endOfDay(string $date, string $field): CarbonImmutable
    {
        $moment = CarbonImmutable::createFromFormat('Y-m-d', $date, $this->settings->timezone())->endOfDay()->utc();
        if ($moment->lte(now())) {
            throw ValidationException::withMessages([$field => [__('billing.errors.date_in_past')]]);
        }

        return $moment;
    }

    /** @return array<string, mixed> */
    private function detail(User $user): array
    {
        $state = $this->access->for($user, false);

        return [
            'user' => $this->present->person($user),
            'access' => $state?->toArray(),
            'subscription' => $this->present->subscription($state?->subscription),
            'complimentary' => ComplimentaryAccess::query()->with(['grantedBy', 'revokedBy', 'plan'])->where('user_id', $user->id)
                ->orderByDesc('id')->limit(50)->get()
                ->map(fn (ComplimentaryAccess $access) => ComplimentaryAccessManager::present($access))->all(),
            'payments' => Payment::query()->with('invoice')->where('user_id', $user->id)->orderByDesc('id')->limit(20)->get()
                ->map(fn (Payment $payment) => $this->present->payment($payment))->all(),
            'audit' => BillingAudit::query()->with(['user', 'actor'])->where('user_id', $user->id)->orderByDesc('id')->limit(50)->get()
                ->map(fn (BillingAudit $entry) => BillingAuditLog::present($entry))->all(),
        ];
    }
}
