<?php

namespace App\Http\Controllers\Api\V1\Admin\Business;

use App\Enums\CouponPurchaseType;
use App\Enums\CouponRedemptionStatus;
use App\Enums\CouponType;
use App\Enums\PlatformRole;
use App\Http\Controllers\Controller;
use App\Models\Coupon;
use App\Models\CouponRedemption;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\Admin\AdminAudit;
use App\Services\Admin\SelfBenefit;
use App\Services\Billing\BillingSettings;
use App\Services\Billing\Coupons;
use App\Services\Billing\PaymentPayloads;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use App\Support\Like;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Super Admin coupons (Phase 17 D10): list with usage, create, edit, activate / deactivate, redemption history and
 * totals. `admin:coupons.view|edit`. Coupons are never deleted. Validation of a code at checkout is CouponEngine's.
 */
class CouponAdminController extends Controller
{
    public function __construct(
        private readonly PaymentPayloads $payloads,
        private readonly BillingSettings $settings,
        private readonly AdminAudit $adminAudit,
    ) {}

    /** GET /admin/coupons?status=active|inactive|expired&search= */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(['active', 'inactive', 'expired'])],
            'search' => ['nullable', 'string', 'max:60'],
        ]);
        $now = now();
        $page = Coupon::query()->with('user')
            ->when(($data['status'] ?? null) === 'active', fn ($q) => $q->where('is_active', true)->where(fn ($w) => $w->whereNull('ends_at')->orWhere('ends_at', '>', $now)))
            ->when(($data['status'] ?? null) === 'inactive', fn ($q) => $q->where('is_active', false))
            ->when(($data['status'] ?? null) === 'expired', fn ($q) => $q->whereNotNull('ends_at')->where('ends_at', '<=', $now))
            ->when(trim((string) ($data['search'] ?? '')) !== '', fn ($q) => Like::any($q, ['coupons.code', 'coupons.name'], trim((string) $data['search'])))
            ->orderByDesc('id')->paginate(Paginated::perPage($request));

        $usage = $this->usage(array_map(fn (Coupon $c) => $c->id, $page->items()));
        $plans = PaymentPayloads::planCodes($page->items());

        return ApiResponse::success(Paginated::make($page, fn (Coupon $c) => $this->payloads->coupon($c, $plans, $usage[$c->id] ?? [])));
    }

    /** GET /admin/coupons/usage — totals over every coupon (uses, discount given). */
    public function totals(): JsonResponse
    {
        $rows = CouponRedemption::query()->selectRaw('status, currency, COUNT(*) as uses, COALESCE(SUM(discount_minor), 0) as discount')
            ->groupBy('status', 'currency')->get();

        return ApiResponse::success([
            'coupons' => ['total' => Coupon::query()->count(), 'active' => Coupon::query()->where('is_active', true)->count()],
            'redemptions' => $rows->map(fn ($r) => ['status' => $r->status->value, 'currency' => $r->currency, 'uses' => (int) $r->uses, 'discount_minor' => (int) $r->discount])->values()->all(),
        ]);
    }

    /** GET /admin/coupons/{coupon} */
    public function show(string $coupon): JsonResponse
    {
        $record = Coupon::query()->with('user')->where('uuid', $coupon)->firstOrFail();

        return ApiResponse::success($this->payloads->coupon($record, PaymentPayloads::planCodes([$record]), $this->usage([$record->id])[$record->id] ?? []));
    }

    /** GET /admin/coupons/{coupon}/redemptions?status= */
    public function redemptions(Request $request, string $coupon): JsonResponse
    {
        $record = Coupon::query()->where('uuid', $coupon)->firstOrFail();
        $status = $request->validate(['status' => ['nullable', Rule::in(CouponRedemptionStatus::values())]])['status'] ?? null;
        $page = CouponRedemption::query()->with(['user', 'payment'])->where('coupon_id', $record->id)
            ->when($status, fn ($q, $s) => $q->where('status', $s))
            ->orderByDesc('id')->paginate(Paginated::perPage($request));

        return ApiResponse::success(Paginated::make($page, fn (CouponRedemption $r) => $this->payloads->redemption($r)));
    }

    /** POST /admin/coupons */
    public function store(Request $request, Coupons $coupons): JsonResponse
    {
        $data = $this->validated($request, null);
        $coupon = $coupons->create($data, $request->user());
        $this->adminAudit->record('coupons.created', 'coupons', ['type' => 'coupon', 'uuid' => $coupon->uuid], null, $this->auditable($coupon));

        return $this->show($coupon->uuid)->setStatusCode(201);
    }

    /** PATCH /admin/coupons/{coupon} — the code cannot change. */
    public function update(Request $request, string $coupon, Coupons $coupons): JsonResponse
    {
        $record = Coupon::query()->where('uuid', $coupon)->firstOrFail();
        $before = $this->auditable($record);
        $data = $this->validated($request, $record);
        $changed = $coupons->update($record, $data, $request->user());
        if ($changed !== []) {
            $this->adminAudit->record('coupons.updated', 'coupons', ['type' => 'coupon', 'uuid' => $record->uuid],
                array_intersect_key($before, array_flip($changed)), array_intersect_key($this->auditable($record), array_flip($changed)));
        }

        return $this->show($record->uuid);
    }

    /** POST /admin/coupons/{coupon}/status {active: bool} */
    public function status(Request $request, string $coupon, Coupons $coupons): JsonResponse
    {
        $data = $request->validate(['active' => ['required', 'boolean']]);
        $record = Coupon::query()->where('uuid', $coupon)->firstOrFail();
        $before = $record->is_active;
        $coupons->update($record, ['is_active' => (bool) $data['active']], $request->user());
        $this->adminAudit->record('coupons.status_changed', 'coupons', ['type' => 'coupon', 'uuid' => $record->uuid],
            ['is_active' => $before], ['is_active' => $record->is_active]);

        return $this->show($record->uuid);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Coupon $existing): array
    {
        $creating = $existing === null;
        $req = $creating ? 'required' : 'sometimes';
        $data = $request->validate([
            'code' => $creating ? ['required', 'string', 'min:3', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/'] : ['prohibited'],
            'name' => [$req, 'string', 'max:120'],
            'type' => [$req, Rule::enum(CouponType::class)],
            'value' => [$req, 'integer', 'min:1'],
            'plans' => ['sometimes', 'nullable', 'array', 'max:50'],
            'plans.*' => ['uuid'],
            'user' => ['sometimes', 'nullable', 'uuid'],
            'purchase_type' => ['sometimes', Rule::enum(CouponPurchaseType::class)],
            'min_amount_minor' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'max_discount_minor' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date'],
            'max_redemptions' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'max_per_user' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'is_active' => ['sometimes', 'boolean'],
        ], [], (array) __('payments_admin.attributes'));

        if ($creating && Coupon::query()->where('code', Coupon::normalize($data['code']))->exists()) {
            throw ValidationException::withMessages(['code' => [__('payments_admin.errors.coupon_code_taken')]]);
        }
        $type = CouponType::tryFrom((string) ($data['type'] ?? $existing?->type?->value));
        $value = (int) ($data['value'] ?? $existing?->value);
        if ($type === CouponType::Percent && $value > 100) {
            throw ValidationException::withMessages(['value' => [__('payments_admin.errors.coupon_percent_range')]]);
        }

        $out = array_intersect_key($data, array_flip(['name', 'type', 'value', 'purchase_type', 'min_amount_minor', 'max_discount_minor', 'max_redemptions', 'max_per_user', 'is_active']));
        if ($creating) {
            $out['code'] = $data['code'];
            $out['purchase_type'] ??= CouponPurchaseType::Any->value;
        }
        if ($type === CouponType::Fixed) {
            $out['currency'] = $this->settings->currency();
        } elseif ($type === CouponType::Percent) {
            $out['currency'] = null;
        }
        if (array_key_exists('plans', $data)) {
            $uuids = array_values(array_unique((array) ($data['plans'] ?? [])));
            $ids = $uuids === [] ? [] : SubscriptionPlan::query()->whereIn('uuid', $uuids)->pluck('id')->all();
            if (count($ids) !== count($uuids)) {
                throw ValidationException::withMessages(['plans' => [__('payments_admin.errors.coupon_plan_unknown')]]);
            }
            $out['plan_ids'] = $ids === [] ? null : array_map('intval', $ids);
        }
        if (array_key_exists('user', $data)) {
            $user = $data['user'] === null ? null : User::query()->where('uuid', $data['user'])->first();
            if ($data['user'] !== null && ($user === null || ! $user->hasRole(PlatformRole::Advocate->value))) {
                throw ValidationException::withMessages(['user' => [__('payments_admin.errors.coupon_user_unknown')]]);
            }
            SelfBenefit::refuse($user, $request->user());
            $out['user_id'] = $user?->id;
        }
        $tz = $this->settings->timezone();
        foreach (['starts_at', 'ends_at'] as $field) {
            if (array_key_exists($field, $data)) {
                $out[$field] = $data[$field] === null ? null : CarbonImmutable::parse($data[$field], $tz)->utc();
            }
        }
        $starts = $out['starts_at'] ?? $existing?->starts_at;
        $ends = $out['ends_at'] ?? $existing?->ends_at;
        if ($starts !== null && $ends !== null && CarbonImmutable::instance($ends)->lte(CarbonImmutable::instance($starts))) {
            throw ValidationException::withMessages(['ends_at' => [__('payments_admin.errors.coupon_dates')]]);
        }

        return $out;
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, array{confirmed: int, reserved: int, discount_total_minor: int}>
     */
    private function usage(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $usage = [];
        $rows = CouponRedemption::query()->whereIn('coupon_id', $ids)
            ->selectRaw('coupon_id, status, COUNT(*) as uses, COALESCE(SUM(discount_minor), 0) as discount')
            ->groupBy('coupon_id', 'status')->toBase()->get();
        foreach ($rows as $row) {
            $id = (int) $row->coupon_id;
            $usage[$id] ??= ['confirmed' => 0, 'reserved' => 0, 'discount_total_minor' => 0];
            if ($row->status === CouponRedemptionStatus::Confirmed->value) {
                $usage[$id]['confirmed'] = (int) $row->uses;
                $usage[$id]['discount_total_minor'] = (int) $row->discount;
            } elseif ($row->status === CouponRedemptionStatus::Reserved->value) {
                $usage[$id]['reserved'] = (int) $row->uses;
            }
        }

        return $usage;
    }

    /** @return array<string, mixed> */
    private function auditable(Coupon $coupon): array
    {
        return [
            'coupon_code' => $coupon->code, 'name' => $coupon->name, 'type' => $coupon->type?->value, 'value' => $coupon->value,
            'plan_ids' => $coupon->plan_ids, 'user_id' => $coupon->user_id, 'purchase_type' => $coupon->purchase_type?->value,
            'min_amount_minor' => $coupon->min_amount_minor, 'max_discount_minor' => $coupon->max_discount_minor,
            'starts_at' => $coupon->starts_at?->toIso8601String(), 'ends_at' => $coupon->ends_at?->toIso8601String(),
            'max_redemptions' => $coupon->max_redemptions, 'max_per_user' => $coupon->max_per_user, 'is_active' => $coupon->is_active,
        ];
    }
}
