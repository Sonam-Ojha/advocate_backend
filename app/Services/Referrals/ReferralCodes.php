<?php

namespace App\Services\Referrals;

use App\Enums\PlatformRole;
use App\Models\ReferralCode;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Platform referral codes (Phase 17 D13): one per advocate / client account, random, from an alphabet without look-alike
 * characters (no 0 / O, 1 / I / L), made on demand. The share link is built from configuration, never a hardcoded domain.
 */
class ReferralCodes
{
    public const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public function for(User $user): ReferralCode
    {
        if (! $user->hasAnyRole([PlatformRole::Advocate->value, PlatformRole::Client->value])) {
            throw new \InvalidArgumentException('Only advocate and client accounts have referral codes.');
        }
        $existing = ReferralCode::query()->where('user_id', $user->id)->first();
        if ($existing !== null) {
            return $existing;
        }

        for ($attempt = 0; $attempt < 8; $attempt++) {
            try {
                return ReferralCode::query()->create(['user_id' => $user->id, 'code' => $this->generate()]);
            } catch (UniqueConstraintViolationException) {
                // Another request made this user's code at the same time, or the random code was taken: look again.
                if ($row = ReferralCode::query()->where('user_id', $user->id)->first()) {
                    return $row;
                }
            }
        }

        throw new \RuntimeException('Could not generate a unique referral code.');
    }

    /** The active code row for a typed or linked code; null when unknown, malformed or disabled. */
    public function find(?string $code): ?ReferralCode
    {
        $code = self::normalize($code);

        return $code === null ? null : ReferralCode::query()->with('user')->where('code', $code)->whereNull('disabled_at')->first();
    }

    public function link(ReferralCode $code): string
    {
        return rtrim((string) config('legalworkspace.frontend.app_url'), '/')
            .config('legalworkspace.referrals.register_path', '/register').'?ref='.rawurlencode($code->code);
    }

    public static function normalize(?string $code): ?string
    {
        $code = strtoupper((string) preg_replace('/[\s-]+/', '', (string) $code));

        return preg_match('/^[A-Z0-9]{6,16}$/', $code) === 1 ? $code : null;
    }

    private function generate(): string
    {
        $length = (int) config('legalworkspace.referrals.code_length', 8);
        $max = strlen(self::ALPHABET) - 1;
        $code = '';
        for ($i = 0; $i < $length; $i++) {
            $code .= self::ALPHABET[random_int(0, $max)];
        }

        return $code;
    }
}
