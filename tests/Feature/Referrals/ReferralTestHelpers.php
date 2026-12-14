<?php

namespace Tests\Feature\Referrals;

use App\Enums\MembershipRole;
use App\Enums\PlatformRole;
use App\Enums\ReferralQualificationRule;
use App\Models\Organization;
use App\Models\PlatformReferral;
use App\Models\ReferralSetting;
use App\Models\User;
use App\Services\Referrals\ReferralCodes;
use App\Services\Referrals\ReferralSettings;
use Illuminate\Testing\TestResponse;

/** Phase 17 group C fixtures (with AuthTestHelpers + PracticeTestHelpers). */
trait ReferralTestHelpers
{
    /** Turns the program on (stored row) with $overrides; default: referrer gets 30 extra days, verified phone + 1 case. */
    protected function enableProgram(array $overrides = []): ReferralSetting
    {
        $row = ReferralSetting::query()->first() ?? new ReferralSetting(ReferralSettings::defaults());
        $row->fill([
            'enabled' => true,
            'referrer_reward_type' => 'extra_days',
            'referrer_reward_value' => 30,
            'referee_reward_type' => null,
            'referee_reward_value' => 0,
            'qualification_rule' => ReferralQualificationRule::VerifiedPhoneAndCases,
            'qualification_min_cases' => 1,
            'eligible_referee_roles' => ['advocate'],
            'reward_expiry_days' => 30,
            ...$overrides,
        ])->save();

        return $row;
    }

    protected function codeOf(User $user): string
    {
        return app(ReferralCodes::class)->for($user)->code;
    }

    /** Registers a new account by email with the code; returns the new user. */
    protected function registerWith(?string $code, array $attributes = []): User
    {
        $password = $this->strongPassword();
        $email = $attributes['email'] ?? 'new'.bin2hex(random_bytes(4)).'@example.test';
        $this->registerResponse($code, [...$attributes, 'email' => $email, 'password' => $password])->assertCreated();
        $this->app['auth']->forgetGuards();

        return User::query()->where('email', strtolower($email))->sole();
    }

    protected function registerResponse(?string $code, array $attributes = []): TestResponse
    {
        $password = $attributes['password'] ?? $this->strongPassword();

        return $this->postJson('/api/v1/auth/register/email', array_filter([
            'name' => 'Neha Verma Sharma',
            'role' => 'advocate',
            'password_confirmation' => $password,
            'referral_code' => $code,
            ...$attributes,
            'password' => $password,
        ], fn ($v) => $v !== null));
    }

    /** A referee who meets the default rule: verified phone and one case. */
    protected function makeActive(User $referee, int $cases = 1): User
    {
        $referee->forceFill(['phone' => '+9197'.str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT), 'phone_verified_at' => now()])->save();
        if ($referee->organizations()->doesntExist()) {
            $referee->joinOrganization(Organization::factory()->create(['owner_id' => $referee->id]), MembershipRole::Owner);
        }
        for ($i = 0; $i < $cases; $i++) {
            $this->caseOf($referee);
        }

        return $referee->fresh();
    }

    protected function referralOf(User $referee): ?PlatformReferral
    {
        return PlatformReferral::query()->where('referee_id', $referee->id)->first();
    }

    protected function qualify(): void
    {
        $this->artisan('legalworkspace:qualify-referrals')->assertSuccessful();
    }

    protected function advocate(array $attributes = []): User
    {
        return $this->practiceOwner(['name' => 'Arjun Mehta', ...$attributes]);
    }

    protected function client(array $attributes = []): User
    {
        return $this->makeUser(PlatformRole::Client, ['name' => 'Kavya Nair', ...$attributes]);
    }
}
