<?php

namespace App\Services\Referrals;

use App\Enums\PlatformRole;
use App\Enums\ReferralRewardStatus;
use App\Enums\ReferralRewardType;
use App\Models\PlatformReferral;
use App\Models\ReferralCampaign;
use App\Models\ReferralReward;
use App\Models\User;

/**
 * API shapes of platform referrals (Phase 17 D13). People are shown by a masked name (first name + initial), never a
 * phone number or email; the user side never sees rejection reasons (they could reveal something about the referee).
 */
class ReferralPayloads
{
    /** "Asha Rao Kumar" → "Asha K." ; one word stays as it is. */
    public static function maskName(?string $name): string
    {
        $parts = preg_split('/\s+/u', trim((string) $name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($parts === []) {
            return '—';
        }
        $first = mb_substr($parts[0], 0, 40);
        if (count($parts) === 1) {
            return $first;
        }

        return $first.' '.mb_strtoupper(mb_substr((string) end($parts), 0, 1)).'.';
    }

    /** @return array<string, mixed> */
    public function forReferrer(PlatformReferral $r): array
    {
        return [
            'uuid' => $r->uuid,
            'referee' => self::maskName($r->referee?->name),
            'status' => $r->status->value,
            'registered_at' => $r->registered_at?->toIso8601String(),
            'qualified_at' => $r->qualified_at?->toIso8601String(),
            'rewarded_at' => $r->rewarded_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function reward(ReferralReward $reward, bool $admin = false): array
    {
        return array_filter([
            'uuid' => $reward->uuid,
            'referral' => $reward->relationLoaded('referral') ? $reward->referral?->uuid : null,
            'beneficiary' => $reward->beneficiary,
            'type' => $reward->type->value,
            'value' => $reward->value,
            'feature_key' => $reward->feature_key,
            'discount_type' => $reward->discount_type,
            'status' => $reward->status->value,
            'pending_reason' => $reward->pending_reason,
            'expires_at' => $reward->expires_at?->toIso8601String(),
            'granted_at' => $reward->granted_at?->toIso8601String(),
            'revoked_at' => $reward->revoked_at?->toIso8601String(),
            // The beneficiary needs the code to use a coupon reward at checkout (only while it is granted).
            'coupon_code' => ! $admin && $reward->type === ReferralRewardType::DiscountCoupon && $reward->status === ReferralRewardStatus::Granted
                ? ($reward->applied['code'] ?? null) : null,
            'user' => $admin && $reward->relationLoaded('user') ? $this->person($reward->user) : null,
            'revoke_reason' => $admin ? $reward->revoke_reason : null,
            'benefit_reversed' => $admin ? ($reward->applied['reversed'] ?? null) : null,
        ], fn ($v, $k) => $v !== null || in_array($k, ['feature_key', 'discount_type', 'pending_reason', 'expires_at', 'granted_at', 'revoked_at'], true), ARRAY_FILTER_USE_BOTH);
    }

    /** @return array<string, mixed> */
    public function forAdmin(PlatformReferral $r): array
    {
        return [
            'uuid' => $r->uuid,
            'referrer' => $this->person($r->referrer),
            'referee' => $this->person($r->referee),
            'code' => $r->code,
            'campaign' => $r->campaign === null ? null : ['uuid' => $r->campaign->uuid, 'name' => $r->campaign->name],
            'status' => $r->status->value,
            'rejection_reason' => $r->rejection_reason,
            'registered_at' => $r->registered_at?->toIso8601String(),
            'qualified_at' => $r->qualified_at?->toIso8601String(),
            'rewarded_at' => $r->rewarded_at?->toIso8601String(),
            'rejected_at' => $r->rejected_at?->toIso8601String(),
            'last_checked_at' => $r->last_checked_at?->toIso8601String(),
            'rewards' => $r->relationLoaded('rewards') ? $r->rewards->map(fn (ReferralReward $w) => $this->reward($w, admin: true))->values()->all() : null,
        ];
    }

    /** @return array<string, mixed> */
    public function campaign(ReferralCampaign $c, ?array $counts = null): array
    {
        return [
            'uuid' => $c->uuid,
            'name' => $c->name,
            'starts_at' => $c->starts_at->toIso8601String(),
            'ends_at' => $c->ends_at?->toIso8601String(),
            'max_rewarded_referrals' => $c->max_rewarded_referrals,
            'is_active' => $c->is_active,
            'running' => $c->runningAt(now()),
            'counts' => $counts,
        ];
    }

    /** @return array{uuid: string|null, name: string, role: string|null}|null */
    public function person(?User $user): ?array
    {
        if ($user === null) {
            return null;
        }

        return [
            'uuid' => $user->uuid,
            'name' => self::maskName($user->name),
            'role' => $user->hasRole(PlatformRole::Advocate->value) ? PlatformRole::Advocate->value
                : ($user->hasRole(PlatformRole::Client->value) ? PlatformRole::Client->value : null),
        ];
    }
}
