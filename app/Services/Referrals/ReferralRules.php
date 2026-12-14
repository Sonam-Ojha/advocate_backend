<?php

namespace App\Services\Referrals;

use App\Enums\PaymentStatus;
use App\Enums\PlatformRole;
use App\Enums\ReferralQualificationRule;
use App\Models\LegalCase;
use App\Models\Payment;
use App\Models\PlatformReferral;
use App\Models\ReferralSetting;
use App\Models\User;
use App\Services\Auth\AuthEvents;
use App\Services\Billing\Trials;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Abuse checks and the qualification rule of platform referrals (Phase 17 D13). Phone numbers and emails are compared
 * only as hashes (AuthEvents::identifierHash; emails canonicalised so "+tag" and Gmail dot variants match). A rejected
 * referral keeps one of the reason codes below.
 */
class ReferralRules
{
    public const SELF_REFERRAL = 'self_referral';

    public const SAME_PHONE = 'same_phone';

    public const SAME_EMAIL = 'same_email';

    public const PHONE_ALREADY_REFERRED = 'phone_already_referred';

    public const PHONE_USED_BEFORE = 'phone_used_before';

    public const ROLE_NOT_ELIGIBLE = 'role_not_eligible';

    public const REFERRER_LIMIT = 'referrer_limit';

    public const CAMPAIGN_LIMIT = 'campaign_limit';

    /** @return list<string> */
    public static function reasons(): array
    {
        return [self::SELF_REFERRAL, self::SAME_PHONE, self::SAME_EMAIL, self::PHONE_ALREADY_REFERRED, self::PHONE_USED_BEFORE,
            self::ROLE_NOT_ELIGIBLE, self::REFERRER_LIMIT, self::CAMPAIGN_LIMIT];
    }

    public static function phoneHash(?string $phone): ?string
    {
        return AuthEvents::identifierHash('phone', $phone);
    }

    public static function emailHash(?string $email): ?string
    {
        $email = mb_strtolower(trim((string) $email));
        if ($email === '' || ! str_contains($email, '@')) {
            return AuthEvents::identifierHash('email', $email);
        }
        [$local, $domain] = explode('@', $email, 2);
        $local = explode('+', $local, 2)[0];
        if (in_array($domain, ['gmail.com', 'googlemail.com'], true)) {
            $local = str_replace('.', '', $local);
            $domain = 'gmail.com';
        }

        return AuthEvents::identifierHash('email', $local.'@'.$domain);
    }

    /**
     * Self-referral and repeated-identity checks: the same account, the same phone or email (hashes), a phone number that
     * already brought an earlier referral, or a phone number an older account used for its trial. Null = none found.
     */
    public function abuse(User $referrer, User $referee, ?string $phoneHash, ?string $emailHash, ?int $exceptReferralId = null): ?string
    {
        if ($referrer->id === $referee->id) {
            return self::SELF_REFERRAL;
        }
        if ($phoneHash !== null && $phoneHash === self::phoneHash($referrer->phone)) {
            return self::SAME_PHONE;
        }
        if ($emailHash !== null && $emailHash === self::emailHash($referrer->email)) {
            return self::SAME_EMAIL;
        }
        if ($phoneHash !== null && PlatformReferral::query()->where('referee_phone_hash', $phoneHash)->where('referee_id', '!=', $referee->id)
            ->when($exceptReferralId !== null, fn ($q) => $q->where('id', '<', $exceptReferralId))->exists()) {
            return self::PHONE_ALREADY_REFERRED;
        }
        if ($referee->phone !== null && $referee->phone !== '' && Schema::hasTable('trial_claims')
            && DB::table('trial_claims')->where('phone_hash', Trials::phoneHash($referee->phone))
                ->where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', '!=', $referee->id))->exists()) {
            return self::PHONE_USED_BEFORE;
        }

        return null;
    }

    public function roleEligible(User $referee, ReferralSetting $settings, ReferralSettings $service): bool
    {
        return $referee->hasAnyRole($service->eligibleRoles($settings));
    }

    /**
     * The minimum activity: a verified phone number and N cases created (advocates; a client referee needs the verified
     * phone only), or a first paid payment.
     */
    public function qualifies(User $referee, ReferralSetting $settings): bool
    {
        $rule = $settings->qualification_rule ?? ReferralQualificationRule::VerifiedPhoneAndCases;

        if ($rule === ReferralQualificationRule::FirstPayment) {
            // Money must have been paid: a 100 % coupon (₹0) settlement does not qualify, as in CouponEngine's "paid before".
            return Payment::query()->where('user_id', $referee->id)->where('status', PaymentStatus::Paid->value)->where('amount_minor', '>', 0)->exists();
        }

        if ($referee->phone === null || $referee->phone === '' || $referee->phone_verified_at === null) {
            return false;
        }
        $min = max(0, (int) $settings->qualification_min_cases);
        if ($min === 0 || ! $referee->hasRole(PlatformRole::Advocate->value)) {
            return true;
        }

        // Counted only (no case data is read): cases this advocate is responsible for, in any practice.
        return LegalCase::query()->where('advocate_id', $referee->id)->limit($min)->count() >= $min;
    }
}
