<?php

namespace App\Http\Controllers\Api\V1\Admin\Business;

use App\Enums\PlatformReferralStatus;
use App\Enums\PlatformRole;
use App\Enums\ReferralQualificationRule;
use App\Enums\ReferralRewardStatus;
use App\Enums\ReferralRewardType;
use App\Http\Controllers\Controller;
use App\Models\PlatformReferral;
use App\Models\ReferralCampaign;
use App\Models\ReferralReward;
use App\Services\Admin\AdminAudit;
use App\Services\Analytics\CsvExport;
use App\Services\Features\FeatureGate;
use App\Services\Referrals\ReferralAnalytics;
use App\Services\Referrals\ReferralCampaigns;
use App\Services\Referrals\ReferralPayloads;
use App\Services\Referrals\ReferralRewards;
use App\Services\Referrals\ReferralRules;
use App\Services\Referrals\ReferralSettings;
use App\Support\Api\ApiAbort;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Super Admin: the platform referral program (Phase 17 D13) — settings, campaigns, referrals, rewards (revoke only, values
 * are never edited), analytics and CSV export. Account-level data only; people appear by masked name and uuid.
 */
class ReferralAdminController extends Controller
{
    public function __construct(
        private readonly ReferralSettings $settings,
        private readonly ReferralPayloads $payloads,
    ) {}

    /** GET /api/v1/admin/referrals/settings */
    public function settings(): JsonResponse
    {
        return ApiResponse::success([
            ...$this->settings->payload($this->settings->current()),
            'options' => [
                'reward_types' => ReferralRewardType::values(),
                'qualification_rules' => ReferralQualificationRule::values(),
                'roles' => [PlatformRole::Advocate->value, PlatformRole::Client->value],
                'coupon_discount_types' => ['percent', 'fixed'],
            ],
        ]);
    }

    /** PUT /api/v1/admin/referrals/settings (re-auth) */
    public function updateSettings(Request $request, FeatureGate $gate): JsonResponse
    {
        $types = ['nullable', Rule::in(ReferralRewardType::values())];
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'referrer_reward_type' => $types,
            'referrer_reward_value' => ['required_with:referrer_reward_type', 'nullable', 'integer', 'min:0', 'max:10000000'],
            'referee_reward_type' => $types,
            'referee_reward_value' => ['required_with:referee_reward_type', 'nullable', 'integer', 'min:0', 'max:10000000'],
            'reward_feature_key' => ['nullable', 'string', 'max:60'],
            'coupon_discount_type' => ['nullable', Rule::in(['percent', 'fixed'])],
            'qualification_rule' => ['required', Rule::in(ReferralQualificationRule::values())],
            'qualification_min_cases' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'eligible_referee_roles' => ['required', 'array', 'min:1'],
            'eligible_referee_roles.*' => [Rule::in([PlatformRole::Advocate->value, PlatformRole::Client->value])],
            'reward_expiry_days' => ['required', 'integer', 'min:1', 'max:3650'],
            'max_rewards_per_referrer' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after:starts_at'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $errors = [];
        $discount = $data['coupon_discount_type'] ?? 'percent';
        foreach (['referrer', 'referee'] as $side) {
            $type = $data["{$side}_reward_type"] ?? null;
            $value = (int) ($data["{$side}_reward_value"] ?? 0);
            if ($type !== null && $value < 1) {
                $errors["{$side}_reward_value"] = [__('referrals.errors.value_required')];
            }
            if ($type === ReferralRewardType::DiscountCoupon->value && $discount === 'percent' && $value > 100) {
                $errors["{$side}_reward_value"] = [__('referrals.errors.percent_range')];
            }
            if ($type === ReferralRewardType::FeatureAccess->value && ! $gate->controllable((string) ($data['reward_feature_key'] ?? ''))) {
                $errors['reward_feature_key'] = [__('referrals.errors.feature_key')];
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $reason = $data['reason'] ?? null;
        unset($data['reason']);
        $data['referrer_reward_value'] = (int) ($data['referrer_reward_value'] ?? 0);
        $data['referee_reward_value'] = (int) ($data['referee_reward_value'] ?? 0);
        $data['coupon_discount_type'] = $discount;
        $data['qualification_min_cases'] = (int) ($data['qualification_min_cases'] ?? 0);
        $data['eligible_referee_roles'] = array_values(array_unique($data['eligible_referee_roles']));
        $data['starts_at'] = isset($data['starts_at']) ? CarbonImmutable::parse($data['starts_at'])->utc() : null;
        $data['ends_at'] = isset($data['ends_at']) ? CarbonImmutable::parse($data['ends_at'])->utc() : null;

        $row = $this->settings->update($data, $reason, $request->user());

        return ApiResponse::success($this->settings->payload($row), __('referrals.messages.settings_saved'));
    }

    /** GET /api/v1/admin/referrals/campaigns */
    public function campaigns(): JsonResponse
    {
        $done = [PlatformReferralStatus::Qualified->value, PlatformReferralStatus::Rewarded->value];
        $counts = PlatformReferral::query()->whereNotNull('referral_campaign_id')
            ->selectRaw('referral_campaign_id, COUNT(*) as registrations, SUM(CASE WHEN status IN (?, ?) THEN 1 ELSE 0 END) as qualified', $done)
            ->groupBy('referral_campaign_id')->get()->keyBy('referral_campaign_id');
        $items = ReferralCampaign::query()->orderByDesc('starts_at')->orderByDesc('id')->limit(200)->get()
            ->map(fn (ReferralCampaign $c) => $this->payloads->campaign($c, [
                'registrations' => (int) ($counts[$c->id]->registrations ?? 0),
                'qualified' => (int) ($counts[$c->id]->qualified ?? 0),
            ]))->values();

        return ApiResponse::success(['items' => $items]);
    }

    /** POST /api/v1/admin/referrals/campaigns {name, starts_at, ends_at?, max_rewarded_referrals?, is_active?} */
    public function storeCampaign(Request $request, ReferralCampaigns $campaigns): JsonResponse
    {
        $data = $request->validate($this->campaignRules(true));
        $campaign = $campaigns->create($this->campaignData($data), $request->user());

        return ApiResponse::success($this->payloads->campaign($campaign), __('referrals.messages.campaign_saved'), 201);
    }

    /** PATCH /api/v1/admin/referrals/campaigns/{campaign} */
    public function updateCampaign(Request $request, string $campaign, ReferralCampaigns $campaigns): JsonResponse
    {
        $row = ReferralCampaign::query()->where('uuid', $campaign)->firstOrFail();
        $data = $request->validate($this->campaignRules(false));
        $starts = isset($data['starts_at']) ? CarbonImmutable::parse($data['starts_at']) : $row->starts_at;
        $ends = array_key_exists('ends_at', $data) ? ($data['ends_at'] === null ? null : CarbonImmutable::parse($data['ends_at'])) : $row->ends_at;
        if ($ends !== null && $ends->lte($starts)) {
            throw ValidationException::withMessages(['ends_at' => [__('referrals.errors.campaign_dates')]]);
        }
        $row = $campaigns->update($row, $this->campaignData($data), $request->user());

        return ApiResponse::success($this->payloads->campaign($row), __('referrals.messages.campaign_saved'));
    }

    /** GET /api/v1/admin/referrals?status=&from=&to=&campaign=&reason= */
    public function index(Request $request): JsonResponse
    {
        $page = $this->filtered($request)->with(['referrer.roles', 'referee.roles', 'campaign', 'rewards'])
            ->orderByDesc('registered_at')->orderByDesc('id')->paginate(Paginated::perPage($request));

        return ApiResponse::success([
            ...Paginated::make($page, fn (PlatformReferral $r) => $this->payloads->forAdmin($r)),
            'statuses' => PlatformReferralStatus::values(),
            'rejection_reasons' => ReferralRules::reasons(),
        ]);
    }

    /** GET /api/v1/admin/referrals/analytics?from=&to= (platform timezone days; default the last 30 days) */
    public function analytics(Request $request, ReferralAnalytics $analytics): JsonResponse
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $tz = (string) config('legalworkspace.analytics.timezone', 'UTC');
        $to = isset($data['to']) ? CarbonImmutable::parse($data['to'], $tz) : CarbonImmutable::now($tz)->startOfDay();
        $from = isset($data['from']) ? CarbonImmutable::parse($data['from'], $tz) : $to->subDays(29);
        if ($from->diffInDays($to) > (int) config('legalworkspace.analytics.max_range_days', 400)) {
            throw ValidationException::withMessages(['from' => [__('referrals.errors.range_too_long')]]);
        }

        return ApiResponse::success($analytics->report($from, $to));
    }

    /** GET /api/v1/admin/referrals/rewards?status=&type= */
    public function rewards(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(ReferralRewardStatus::values())],
            'type' => ['nullable', Rule::in(ReferralRewardType::values())],
        ]);
        $page = ReferralReward::query()->with(['user.roles', 'referral'])
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($data['type'] ?? null, fn ($q, $t) => $q->where('type', $t))
            ->orderByDesc('id')->paginate(Paginated::perPage($request));

        return ApiResponse::success(Paginated::make($page, fn (ReferralReward $w) => $this->payloads->reward($w, admin: true)));
    }

    /** POST /api/v1/admin/referrals/rewards/{reward}/revoke {reason} (re-auth) */
    public function revoke(Request $request, string $reward, ReferralRewards $rewards): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']]);
        $row = ReferralReward::query()->where('uuid', $reward)->firstOrFail();
        try {
            $row = $rewards->revoke($row, $request->user(), $data['reason']);
        } catch (\DomainException) {
            ApiAbort::with(__('referrals.errors.reward_not_revocable'), 'reward_not_revocable', 409);
        }

        return ApiResponse::success($this->payloads->reward($row->load(['user.roles', 'referral']), admin: true), __('referrals.messages.reward_revoked'));
    }

    /** GET /api/v1/admin/referrals/export (analytics.export + re-auth) — CSV of the filtered referrals. */
    public function export(Request $request, AdminAudit $audit): StreamedResponse
    {
        $query = $this->filtered($request)->with(['referrer', 'referee.roles', 'campaign'])->withCount(['rewards as rewards_granted' => fn ($q) => $q->where('status', ReferralRewardStatus::Granted->value)])
            ->orderByDesc('registered_at')->orderByDesc('id')->limit(max(1, (int) config('legalworkspace.admin.export_max_rows', 10000)));
        $audit->record('referrals.export', 'referrals', [], null, [
            'filters' => $request->only(['status', 'from', 'to', 'campaign', 'reason']), 'rows' => (clone $query)->count(),
        ]);

        $rows = (function () use ($query) {
            foreach ($query->lazy(500) as $r) {
                /** @var PlatformReferral $r */
                yield [
                    $r->registered_at?->toIso8601String(), $r->uuid, $r->referrer?->uuid, ReferralPayloads::maskName($r->referrer?->name),
                    $r->referee?->uuid, ReferralPayloads::maskName($r->referee?->name), $this->payloads->person($r->referee)['role'] ?? '',
                    $r->code, $r->campaign?->name, $r->status->value, $r->rejection_reason, $r->qualified_at?->toIso8601String(),
                    $r->rewarded_at?->toIso8601String(), (int) $r->rewards_granted,
                ];
            }
        })();

        return CsvExport::download('platform-referrals', ['registered_at', 'referral', 'referrer', 'referrer_name', 'referee', 'referee_name',
            'referee_role', 'code', 'campaign', 'status', 'rejection_reason', 'qualified_at', 'rewarded_at', 'rewards_granted'], $rows);
    }

    /** @return Builder<PlatformReferral> */
    private function filtered(Request $request): Builder
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(PlatformReferralStatus::values())],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'campaign' => ['nullable', 'uuid'],
            'reason' => ['nullable', Rule::in(ReferralRules::reasons())],
        ]);
        $tz = (string) config('legalworkspace.analytics.timezone', 'UTC');

        return PlatformReferral::query()
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($data['reason'] ?? null, fn ($q, $s) => $q->where('rejection_reason', $s))
            ->when($data['from'] ?? null, fn ($q, $d) => $q->where('registered_at', '>=', CarbonImmutable::parse($d, $tz)->startOfDay()->utc()))
            ->when($data['to'] ?? null, fn ($q, $d) => $q->where('registered_at', '<=', CarbonImmutable::parse($d, $tz)->endOfDay()->utc()))
            ->when($data['campaign'] ?? null, fn ($q, $uuid) => $q->whereIn('referral_campaign_id', ReferralCampaign::query()->where('uuid', $uuid)->select('id')));
    }

    /** @return array<string, mixed> */
    private function campaignRules(bool $create): array
    {
        $req = $create ? 'required' : 'sometimes';

        return [
            'name' => [$req, 'string', 'min:2', 'max:120'],
            'starts_at' => [$req, 'date'],
            'ends_at' => ['nullable', 'date', ...($create ? ['after:starts_at'] : [])],
            'max_rewarded_referrals' => ['nullable', 'integer', 'min:1', 'max:10000000'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function campaignData(array $data): array
    {
        foreach (['starts_at', 'ends_at'] as $key) {
            if (array_key_exists($key, $data)) {
                $data[$key] = $data[$key] === null ? null : CarbonImmutable::parse($data[$key])->utc();
            }
        }

        return $data;
    }
}
