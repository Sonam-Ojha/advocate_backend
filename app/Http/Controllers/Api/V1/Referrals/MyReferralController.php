<?php

namespace App\Http\Controllers\Api\V1\Referrals;

use App\Enums\PlatformReferralStatus;
use App\Enums\ReferralRewardStatus;
use App\Http\Controllers\Controller;
use App\Models\PlatformReferral;
use App\Models\ReferralReward;
use App\Services\Referrals\ReferralCodes;
use App\Services\Referrals\ReferralPayloads;
use App\Services\Referrals\ReferralSettings;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The signed-in advocate's or client's own platform referral code, invite history and rewards (Phase 17 D13). Advocates:
 * /billing/referral…, clients: /my/referral…. Only the caller's own rows; referees appear by masked name.
 */
class MyReferralController extends Controller
{
    public function __construct(
        private readonly ReferralSettings $settings,
        private readonly ReferralCodes $codes,
        private readonly ReferralPayloads $payloads,
    ) {}

    /** GET …/referral — the program summary and (while it is open) my code and share link. */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $settings = $this->settings->current();
        $open = $this->settings->open(settings: $settings);
        $code = $open ? $this->codes->for($user) : null;
        $mine = PlatformReferral::query()->where('referrer_id', $user->id);

        return ApiResponse::success([
            'enabled' => $open,
            'code' => $code?->code,
            'link' => $code === null ? null : $this->codes->link($code),
            'rewards' => $open ? [
                'referrer' => $settings->referrer_reward_type === null ? null : ['type' => $settings->referrer_reward_type->value, 'value' => (int) $settings->referrer_reward_value],
                'referee' => $settings->referee_reward_type === null ? null : ['type' => $settings->referee_reward_type->value, 'value' => (int) $settings->referee_reward_value],
            ] : null,
            'qualification' => $open ? [
                'rule' => $settings->qualification_rule?->value,
                'min_cases' => (int) $settings->qualification_min_cases,
            ] : null,
            'ends_at' => $open ? $settings->ends_at?->toIso8601String() : null,
            'counts' => [
                'invited' => (clone $mine)->count(),
                'qualified' => (clone $mine)->whereIn('status', [PlatformReferralStatus::Qualified->value, PlatformReferralStatus::Rewarded->value])->count(),
                'rewards_granted' => ReferralReward::query()->where('user_id', $user->id)->where('status', ReferralRewardStatus::Granted->value)->count(),
            ],
        ]);
    }

    /** GET …/referral/referrals?status= — people who registered with my code (masked names). */
    public function referrals(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => ['nullable', Rule::in(PlatformReferralStatus::values())]]);
        $page = PlatformReferral::query()->with('referee')->where('referrer_id', $request->user()->id)
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->orderByDesc('registered_at')->orderByDesc('id')->paginate(Paginated::perPage($request));

        return ApiResponse::success(Paginated::make($page, fn (PlatformReferral $r) => $this->payloads->forReferrer($r)));
    }

    /** GET …/referral/rewards — my rewards (as referrer or referee). */
    public function rewards(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => ['nullable', Rule::in(ReferralRewardStatus::values())]]);
        $page = ReferralReward::query()->with('referral')->where('user_id', $request->user()->id)
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->orderByDesc('id')->paginate(Paginated::perPage($request));

        return ApiResponse::success(Paginated::make($page, fn (ReferralReward $w) => $this->payloads->reward($w)));
    }
}
