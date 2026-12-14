<?php

namespace App\Services\Referrals;

use App\Enums\PlatformReferralStatus;
use App\Enums\PlatformRole;
use App\Enums\UserStatus;
use App\Models\PlatformReferral;
use App\Models\ReferralCampaign;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Attribution of a new account to a platform referral code (Phase 17 D13), called by the registration flow. Silent by
 * design: an unknown, malformed or disabled code, a closed program or an inactive referrer is ignored (null), never an
 * error and never a hint that a code exists. Self-referral and repeated-identity cases are kept as `rejected` with a
 * reason code so the Super Admin sees them. One attribution per referee (unique `referee_id`).
 */
class PlatformReferrals
{
    public function __construct(
        private readonly ReferralSettings $settings,
        private readonly ReferralCodes $codes,
        private readonly ReferralRules $rules,
    ) {}

    public function attribute(User $referee, ?string $code): ?PlatformReferral
    {
        $now = CarbonImmutable::now();
        $settings = $this->settings->current();
        if (! $this->settings->open($now, $settings) || $referee->hasRole(PlatformRole::SuperAdmin->value)) {
            return null;
        }
        $row = $this->codes->find($code);
        $referrer = $row?->user;
        if ($row === null || $referrer === null || $referrer->status !== UserStatus::Active
            || ! $referrer->hasAnyRole([PlatformRole::Advocate->value, PlatformRole::Client->value])) {
            return null;
        }
        if (PlatformReferral::query()->where('referee_id', $referee->id)->exists()) {
            return null;
        }

        $phoneHash = ReferralRules::phoneHash($referee->phone);
        $emailHash = ReferralRules::emailHash($referee->email);
        $rejection = $this->rules->abuse($referrer, $referee, $phoneHash, $emailHash);

        try {
            return PlatformReferral::query()->create([
                'referrer_id' => $referrer->id,
                'referee_id' => $referee->id,
                'referral_code_id' => $row->id,
                'referral_campaign_id' => $this->runningCampaign($now)?->id,
                'code' => $row->code,
                'status' => $rejection === null ? PlatformReferralStatus::Registered : PlatformReferralStatus::Rejected,
                'rejection_reason' => $rejection,
                'referee_phone_hash' => $phoneHash,
                'referee_email_hash' => $emailHash,
                'registered_at' => $now,
                'rejected_at' => $rejection === null ? null : $now,
            ]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    /** The campaign a new attribution belongs to: the running one that started last (null = no campaign). */
    public function runningCampaign(CarbonImmutable $at): ?ReferralCampaign
    {
        return ReferralCampaign::query()->where('is_active', true)->where('starts_at', '<=', $at)
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $at))
            ->orderByDesc('starts_at')->orderByDesc('id')->first();
    }
}
