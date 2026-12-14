<?php

namespace App\Actions\Auth;

use App\Enums\MembershipRole;
use App\Enums\OrganizationType;
use App\Enums\PlatformRole;
use App\Enums\UserStatus;
use App\Models\Organization;
use App\Models\User;
use App\Notifications\Account\WelcomeNotification;
use App\Services\Referrals\PlatformReferrals;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Creates an advocate or client account.
 *
 * Advocates register directly (professional verification is optional and
 * starts as "unverified") and get their own individual-practice organization
 * as the tenant for their future practice data. Clients get no organization;
 * advocates link them to cases in a later phase.
 */
class RegisterUser
{
    /**
     * @param  array{name: string, email?: string|null, phone?: string|null, password?: string|null, locale: string, phone_verified?: bool, enrollment_number?: string|null, bar_council?: string|null, referral_code?: string|null}  $data
     * @param  (\Closure(User): void)|null  $inTransaction  runs with the new account before the commit (Phase 18: claiming a client
     *                                                      invitation); an exception rolls the account back
     */
    public function handle(PlatformRole $role, array $data, ?\Closure $inTransaction = null): User
    {
        if ($role === PlatformRole::SuperAdmin) {
            throw new \InvalidArgumentException('Super Admin accounts cannot self-register.');
        }

        $user = DB::transaction(function () use ($role, $data, $inTransaction) {
            $user = new User;
            $user->forceFill([
                'name' => $data['name'],
                'email' => $data['email'] ?? null,
                'phone' => $data['phone'] ?? null,
                'phone_verified_at' => ($data['phone_verified'] ?? false) ? now() : null,
                'password' => $data['password'] ?? null,
                'preferred_locale' => $data['locale'],
                'status' => UserStatus::Active,
            ])->save();

            $user->assignRole($role->value);

            if ($role === PlatformRole::Advocate) {
                $user->advocateProfile()->create([
                    'enrollment_number' => $data['enrollment_number'] ?? null,
                    'bar_council' => $data['bar_council'] ?? null,
                ]);

                $organization = Organization::create([
                    'name' => $user->name,
                    'slug' => Str::slug(Str::limit($user->name, 40, '')).'-'.Str::lower(Str::random(6)),
                    'type' => OrganizationType::IndividualPractice,
                    'owner_id' => $user->id,
                    'default_locale' => $data['locale'],
                ]);
                $user->joinOrganization($organization, MembershipRole::Owner);
            }

            if ($inTransaction !== null) {
                $inTransaction($user);
            }

            return $user->load('advocateProfile');
        });

        $user->notify(new WelcomeNotification($role));

        // Phase 17 (D13): platform referral attribution. Silent and never blocking: an unknown code or a closed program is
        // ignored, and an unexpected failure is reported without failing the registration.
        if (is_string($data['referral_code'] ?? null) && $data['referral_code'] !== '') {
            try {
                app(PlatformReferrals::class)->attribute($user, $data['referral_code']);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $user;
    }
}
